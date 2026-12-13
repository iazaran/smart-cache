<?php

namespace SmartCache\Tests\Unit;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Encryption\EncryptException;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use SmartCache\Contracts\SmartCache as SmartCacheContract;
use SmartCache\Events\KeyWritten;
use SmartCache\Jobs\BackgroundCacheRefreshJob;
use SmartCache\Services\OrphanChunkCleanupService;
use SmartCache\SmartCache;
use SmartCache\Strategies\ChunkingStrategy;
use SmartCache\Strategies\CompressionStrategy;
use SmartCache\Strategies\EncryptionStrategy;
use SmartCache\Tests\TestCase;

/** Reject writes or deletes for one key while continuing to accept metadata. */
class V1172RejectingStore extends ArrayStore
{
    public ?string $rejectKey = null;
    public ?string $rejectDelete = null;
    public bool $throwOnChunkDelete = false;

    public function put($key, $value, $seconds)
    {
        return $key !== $this->rejectKey && parent::put($key, $value, $seconds);
    }

    public function forget($key)
    {
        if ($this->throwOnChunkDelete && \str_starts_with($key, '_sc_chunk_') && $key !== OrphanChunkCleanupService::REGISTRY_KEY) {
            throw new \RuntimeException('Cache temporarily unavailable');
        }

        return $key !== $this->rejectDelete && parent::forget($key);
    }
}

class V1172StaticRefresh
{
    private function __construct()
    {
    }

    public static function build(): string
    {
        return 'fresh';
    }
}

/** Regression coverage for 1.17.2. */
class V1172FixesTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_a_failed_encrypted_write_cannot_fall_back_to_compression_or_plain_storage(): void
    {
        $encrypter = \Mockery::mock(Encrypter::class);
        $encrypter->shouldReceive('encrypt')->andThrow(new EncryptException('Encryption failed'));
        $cache = new SmartCache($this->getCacheStore(), $this->getCacheManager(), $this->app['config'], [
            new EncryptionStrategy($encrypter, ['keys' => ['private']]),
            new CompressionStrategy(1024),
        ]);

        $this->expectException(EncryptException::class);
        try {
            $cache->namespace('tenant')->put('private', $this->createCompressibleData(), 60);
        } finally {
            $this->assertFalse($this->getCacheStore()->has('tenant:private'));
        }
    }

    private function deduplicatingCache(): SmartCache
    {
        $this->app['config']->set('smart-cache.deduplication.enabled', true);

        return new SmartCache($this->getCacheStore(), $this->getCacheManager(), $this->app['config']);
    }

    public function test_a_stale_hash_cannot_skip_a_write_after_another_writer_replaced_the_value(): void
    {
        $cache = $this->deduplicatingCache();
        $cache->put('report', ['rows' => 10], 600);
        $this->getCacheStore()->put('report', ['rows' => 20], 600);

        $this->assertTrue($cache->put('report', ['rows' => 10], 60));
        $this->assertSame(['rows' => 10], $cache->get('report'));
    }

    public function test_a_duplicate_candidate_can_replace_an_unserializable_value_in_the_array_store(): void
    {
        $cache = $this->deduplicatingCache();
        $cache->put('report', 'ready', 600);
        $this->getCacheStore()->put('report', ['handler' => fn () => 'other'], 600);

        $this->assertTrue($cache->put('report', 'ready', 60));
        $this->assertSame('ready', $cache->get('report'));
    }

    public function test_a_deduplicated_put_replaces_a_hit_and_a_miss_in_nested_memo_layers(): void
    {
        $cache = $this->deduplicatingCache()->namespace('tenant');
        $memo = $cache->memo()->memo();
        $cache->put('hit', 'old', 600);
        $this->assertSame('old', $memo->get('hit'));
        $this->assertNull($memo->get('miss'));

        foreach (['hit', 'miss'] as $key) {
            $cache->put($key, 'new', 600);
            $this->assertTrue($memo->put($key, 'new', 60));
            $this->assertSame('new', $memo->get($key));
        }
    }

    public function test_a_deduplicated_put_is_visible_across_smartcache_instances_using_native_memo(): void
    {
        if (!\method_exists($this->getCacheManager(), 'memo')) {
            $this->markTestSkipped('Cache::memo() needs Laravel 12.9+.');
        }

        $this->app['config']->set('smart-cache.memo.native', true);
        $cache = $this->deduplicatingCache();
        $memo = $cache->memo();
        $this->assertNull($memo->get('report'));
        $cache->put('report', 'ready', 600);

        $this->assertTrue($memo->put('report', 'ready', 60));
        $this->assertTrue($memo->has('report'));
        $this->assertSame('ready', $cache->memo()->get('report'));
    }

    public function test_pattern_invalidation_includes_other_workers_keys_and_keeps_pending_changes(): void
    {
        $cache = $this->app->make(SmartCacheContract::class);
        $other = $cache->store('array');
        $cache->put('removed', 1, 600);
        $cache->persistManagedKeys();
        $cache->forget('removed');
        $cache->put('local', 1, 600);
        $cache->put('report_local', 1, 600);
        $other->put('report_remote', 2, 600);
        $other->put('remote', 2, 600);
        $other->persistManagedKeys();

        $this->assertSame(2, $cache->flushPatterns(['report_*']));
        $this->assertNull($other->get('report_remote'));
        $cache->persistManagedKeys();
        $this->assertEqualsCanonicalizing(['local', 'remote'], $this->getCacheStore()->get('_sc_managed_keys'));
    }

    public function test_model_invalidation_sees_keys_added_since_loading_the_index(): void
    {
        $cache = $this->app->make(SmartCacheContract::class)->namespace('tenant');
        $cache->getManagedKeys();
        $other = $cache->store('array');
        $other->put('user_7_profile', 'outdated', 600);
        $other->persistManagedKeys();

        $this->assertSame(1, $cache->invalidateModel('User', 7));
        $this->assertNull($other->get('user_7_profile'));
    }

    public function test_clear_managed_still_reaches_entries_tracked_before_lowering_the_cap(): void
    {
        $cache = $this->app->make(SmartCacheContract::class);
        $cache->putMany(['first' => 1, 'second' => 2], 600);
        $cache->persistManagedKeys();
        $this->app['config']->set('smart-cache.managed_keys.max_tracked', 1);

        $this->assertTrue($cache->clearManaged());
        $this->assertFalse($cache->has('first'));
        $this->assertFalse($cache->has('second'));
    }

    private function cacheOn(V1172RejectingStore $store): SmartCache
    {
        return new SmartCache(new Repository($store), $this->getCacheManager(), $this->app['config']);
    }

    public function test_put_does_not_report_a_rejected_write_as_successful(): void
    {
        Event::fake([KeyWritten::class]);
        $this->app['config']->set('smart-cache.events.enabled', true);
        $store = new V1172RejectingStore();
        $store->rejectKey = 'report';
        $cache = $this->cacheOn($store);

        $this->assertFalse($cache->put('report', 'rejected', 600));
        Event::assertNotDispatched(KeyWritten::class);
        $this->assertArrayNotHasKey('cache_write', $cache->getPerformanceMetrics()['metrics']);
    }

    public function test_rejected_swr_refresh_leaves_the_entry_stale_for_the_next_request(): void
    {
        Carbon::setTestNow('2026-01-01 00:00:00');
        $store = new V1172RejectingStore();
        $cache = $this->cacheOn($store);
        $cache->swr('report', fn () => 'old', 30, 600);

        Carbon::setTestNow('2026-01-01 00:01:00');
        $store->rejectKey = 'report';
        $this->assertSame('old', $cache->swr('report', fn () => 'rejected', 30, 600));
        $store->rejectKey = null;
        $this->assertSame('old', $cache->swr('report', fn () => 'new', 30, 600));
        $this->assertSame('new', $cache->get('report'));
    }

    public function test_rejected_async_swr_fill_does_not_create_a_freshness_record(): void
    {
        $store = new V1172RejectingStore();
        $store->rejectKey = 'report';
        $cache = $this->cacheOn($store);

        $this->assertSame('computed', $cache->asyncSwr('report', fn () => 'computed', 30, 600));
        $this->assertNull($store->get('_sc_meta:report'));
    }

    public function test_rejected_stampede_protected_fill_does_not_create_a_freshness_record(): void
    {
        $store = new V1172RejectingStore();
        $store->rejectKey = 'report';
        $cache = $this->cacheOn($store);

        $this->assertSame('computed', $cache->rememberWithStampedeProtection('report', 60, fn () => 'computed'));
        $this->assertNull($store->get('_sc_meta:report'));
    }

    public function test_a_queued_static_callback_needs_no_constructor(): void
    {
        $job = new BackgroundCacheRefreshJob('summary', [V1172StaticRefresh::class, 'build'], 60);
        \unserialize(\serialize($job))->handle();

        $this->assertSame('fresh', $this->getCacheStore()->get('summary'));
    }

    public function test_a_rejected_delete_keeps_the_chunked_entry_readable_and_tracked(): void
    {
        $store = new V1172RejectingStore();
        $cache = $this->cacheOn($store)->addStrategy(new ChunkingStrategy(10, 5));
        $cache->forever('rows', \range(1, 12));
        $store->rejectDelete = 'rows';

        $this->assertFalse($cache->forget('rows'));
        $this->assertSame(\range(1, 12), $cache->get('rows'));
        $this->assertContains('rows', $cache->getManagedKeys());

        $store->rejectDelete = null;
        $this->assertTrue($cache->forget('rows'));
        $this->assertNull($store->get(OrphanChunkCleanupService::REGISTRY_KEY));
    }

    public function test_failed_chunk_deletes_remain_registered_until_cleanup_can_remove_them(): void
    {
        $store = new V1172RejectingStore();
        $cache = $this->cacheOn($store)->addStrategy(new ChunkingStrategy(10, 5));
        $cache->forever('rows', \range(1, 12));
        $chunk = $store->get('rows')['chunk_keys'][1];
        $store->rejectDelete = $chunk;

        $this->assertTrue($cache->forget('rows'));
        $this->assertSame(1, $cache->cleanupOrphanChunks()['remaining_tracked_keys']);
        $this->assertNotNull($store->get($chunk));

        $store->rejectDelete = null;
        $this->assertSame(1, $cache->cleanupOrphanChunks()['cleaned_chunks']);
        $this->assertNull($store->get($chunk));
        $this->assertNull($store->get(OrphanChunkCleanupService::REGISTRY_KEY));
    }

    public function test_a_rejected_forever_write_registers_chunks_that_could_not_be_rolled_back(): void
    {
        $store = new V1172RejectingStore();
        $cache = $this->cacheOn($store)->addStrategy(new ChunkingStrategy(10, 5));
        $store->rejectKey = 'rows';
        $store->throwOnChunkDelete = true;

        $this->assertFalse($cache->forever('rows', \range(1, 12)));
        $store->throwOnChunkDelete = false;
        $this->assertSame(3, $cache->cleanupOrphanChunks()['cleaned_chunks']);
        $this->assertNull($store->get(OrphanChunkCleanupService::REGISTRY_KEY));
    }
}
