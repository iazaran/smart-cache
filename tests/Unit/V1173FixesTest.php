<?php

namespace SmartCache\Tests\Unit;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use SmartCache\Contracts\SmartCache as SmartCacheContract;
use SmartCache\SmartCache;
use SmartCache\Tests\TestCase;

/** Fail a number of chunk reads, or run something right before a value is stored. */
class V1173FlakyStore extends ArrayStore
{
    public int $failingChunkReads = 0;
    public ?\Closure $beforePut = null;

    public function get($key)
    {
        if ($this->failingChunkReads > 0 && \str_starts_with($key, '_sc_chunk_rows')) {
            $this->failingChunkReads--;

            throw new \RuntimeException('read error on connection');
        }

        return parent::get($key);
    }

    public function put($key, $value, $seconds)
    {
        if ($this->beforePut !== null) {
            ($this->beforePut)($key);
        }

        return parent::put($key, $value, $seconds);
    }
}

class V1173FixesTest extends TestCase
{
    private V1173FlakyStore $flakyStore;

    private function flakyCache(bool $selfHealing = true): SmartCache
    {
        $this->app['config']->set('smart-cache.self_healing.enabled', $selfHealing);
        $store = $this->flakyStore = new V1173FlakyStore();
        $this->app['cache']->extend('v1173-flaky', fn () => new Repository($store));
        $this->app['config']->set('cache.stores.v1173-flaky', ['driver' => 'v1173-flaky']);
        $this->app['config']->set('cache.default', 'v1173-flaky');
        $this->app->forgetInstance(SmartCacheContract::class);

        return $this->app->make(SmartCacheContract::class);
    }

    public function test_a_failed_chunk_read_does_not_evict_a_healthy_entry(): void
    {
        $cache = $this->flakyCache();
        $rows = \range(1, 3000);
        $cache->forever('rows', $rows);
        $this->assertNotEmpty($cache->getRaw('rows')['chunk_keys']);

        // One failed read: the entry is restored on the second attempt.
        $this->flakyStore->failingChunkReads = 1;
        $this->assertSame($rows, $cache->get('rows', 'miss'));

        // Still failing on the second look: a miss, but the entry survives.
        $this->flakyStore->failingChunkReads = 2;
        $this->assertSame('miss', $cache->get('rows', 'miss'));
        $this->assertSame($rows, $cache->get('rows', 'miss'));
    }

    public function test_an_entry_with_a_missing_or_invalid_chunk_is_still_evicted(): void
    {
        $cache = $this->flakyCache();

        foreach ([null, 'junk'] as $broken) {
            $cache->forever('rows', \range(1, 3000));
            $chunkKey = $cache->getRaw('rows')['chunk_keys'][0];
            $broken === null
                ? $this->flakyStore->forget($chunkKey)
                : $this->flakyStore->forever($chunkKey, $broken);

            $this->assertSame('miss', $cache->get('rows', 'miss'));
            $this->assertNull($cache->getRaw('rows'));
        }
    }

    public function test_a_failed_chunk_read_is_still_thrown_without_self_healing(): void
    {
        $this->app['config']->set('smart-cache.fallback.enabled', false);
        $cache = $this->flakyCache(selfHealing: false);
        $cache->forever('rows', \range(1, 3000));
        $this->flakyStore->failingChunkReads = 1;

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('read error on connection');
        $cache->get('rows');
    }

    public function test_counters_do_not_overwrite_an_encrypted_value(): void
    {
        $this->app['config']->set('smart-cache.strategies.encryption', [
            'enabled' => true,
            'keys' => ['balance'],
            'patterns' => [],
            'encrypt_all' => false,
        ]);

        foreach (['array', 'file'] as $store) {
            $this->app['config']->set('cache.default', $store);
            $this->app->forgetInstance(SmartCacheContract::class);
            $cache = $this->app->make(SmartCacheContract::class);
            $cache->put('balance', 500, 60);
            $cache->put('visits', 5, 60);

            $this->assertFalse($cache->increment('balance'), $store);
            $this->assertFalse($cache->decrement('balance'), $store);
            $this->assertSame(500, $cache->get('balance'), $store);
            $this->assertTrue($cache->getRaw('balance')['_sc_encrypted'], $store);

            // Values that are not encrypted keep counting.
            $this->assertSame(6, $cache->increment('visits'), $store);
            $this->assertSame(4, $cache->decrement('visits', 2), $store);

            $cache->forget('balance');
            $cache->forget('visits');
        }
    }

    /** A separate instance on the same store, like another request or worker. */
    private function otherProcess(): SmartCache
    {
        $this->app->forgetInstance(SmartCacheContract::class);

        return $this->app->make(SmartCacheContract::class);
    }

    private function assertFlushable(string $key): void
    {
        $this->assertNotNull($this->getCacheStore()->get($key));
        $this->assertSame(1, $this->otherProcess()->flushPatterns([$key]));
        $this->assertNull($this->getCacheStore()->get($key));
    }

    public function test_a_key_stored_again_before_its_removal_is_persisted_stays_listed(): void
    {
        $seed = $this->otherProcess();
        $seed->put('user_1', 'v1', 600);
        $seed->reset();

        $remover = $this->otherProcess();
        $writer = $this->otherProcess();
        $remover->forget('user_1');
        $writer->put('user_1', 'v2', 600);
        $writer->reset();
        $remover->reset();

        $this->assertFlushable('user_1');
    }

    public function test_a_key_rewritten_after_another_process_removed_it_is_listed_again(): void
    {
        $seed = $this->otherProcess();
        $seed->forever('settings', 'old');
        $seed->reset();

        $writer = $this->otherProcess();
        $writer->getManagedKeys();
        $remover = $this->otherProcess();
        $remover->forget('settings');
        $remover->reset();
        $writer->forever('settings', 'new');
        $writer->reset();

        $this->assertFlushable('settings');
    }

    public function test_a_key_whose_write_persists_the_index_is_still_checked_afterwards(): void
    {
        $seed = $this->flakyCache();
        $seed->put('user_1', 'v1', 600);
        $seed->reset();

        $remover = $this->otherProcess();
        $remover->forget('user_1');

        // user_1 is new to this writer, so it is its tenth change and persists
        // the index. The pending removal lands before the value is stored.
        $this->flakyStore->forget('_sc_managed_keys');
        $writer = $this->otherProcess();
        for ($i = 0; $i < 9; $i++) {
            $writer->put("other_{$i}", $i, 600);
        }
        $this->flakyStore->beforePut = function (string $key) use ($remover): void {
            if ($key === 'user_1') {
                $remover->persistManagedKeys();
            }
        };
        $writer->put('user_1', 'v2', 600);
        $writer->reset();

        $this->assertFlushable('user_1');
    }

    public function test_pattern_flush_finds_a_key_another_process_stored_again(): void
    {
        $cache = $this->otherProcess();
        $cache->put('user_1', 'v1', 600);
        $cache->persistManagedKeys();
        $cache->forget('user_1');

        $writer = $this->otherProcess();
        $writer->put('user_1', 'v2', 600);
        $writer->reset();

        // The same request flushes again, e.g. a second model save.
        $this->assertSame(1, $cache->flushPatterns(['user_*']));
        $this->assertNull($this->getCacheStore()->get('user_1'));
    }

    public function test_removed_keys_do_not_come_back_to_the_index(): void
    {
        $cache = $this->otherProcess();
        for ($i = 0; $i < 250; $i++) {
            $cache->put("report_{$i}", $i, 600);
        }
        $cache->put('kept', 'yes', 600);
        $cache->reset();

        $this->assertSame(250, $cache->flushPatterns(['report_*']));
        $cache->reset();

        $this->assertSame(['kept'], $this->getCacheStore()->get('_sc_managed_keys'));
    }
}
