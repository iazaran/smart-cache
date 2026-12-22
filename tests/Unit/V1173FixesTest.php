<?php

namespace SmartCache\Tests\Unit;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use SmartCache\Contracts\SmartCache as SmartCacheContract;
use SmartCache\SmartCache;
use SmartCache\Tests\TestCase;

/** Fail a number of chunk reads, like a store that is briefly unreachable. */
class V1173FlakyStore extends ArrayStore
{
    public int $failingChunkReads = 0;

    public function get($key)
    {
        if ($this->failingChunkReads > 0 && \str_starts_with($key, '_sc_chunk_rows')) {
            $this->failingChunkReads--;

            throw new \RuntimeException('read error on connection');
        }

        return parent::get($key);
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
}
