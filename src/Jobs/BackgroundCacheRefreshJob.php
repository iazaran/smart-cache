<?php

namespace SmartCache\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use SmartCache\Facades\SmartCache;

/**
 * Background Cache Refresh Job
 * 
 * Refreshes cache values in the background using Laravel's queue system.
 * This enables true async SWR (Stale-While-Revalidate) patterns.
 */
class BackgroundCacheRefreshJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * @var string
     */
    protected string $key;

    /**
     * @var callable|string
     */
    protected $callback;

    /**
     * @var int|null
     */
    protected ?int $ttl;

    /**
     * @var array
     */
    protected array $tags;

    /**
     * Namespace that was active when the refresh was queued.
     *
     * Defaults to null so jobs serialized by earlier releases still unserialize.
     *
     * @var string|null
     */
    protected ?string $namespace = null;

    /**
     * Name of the cache store the refresh was queued from; null for the
     * default store.
     *
     * Defaults to null so jobs serialized by earlier releases still unserialize
     * and keep writing to the default store.
     *
     * @var string|null
     */
    protected ?string $storeName = null;

    /** @var array{refresh_id: string, created_at: int, stored_at: int}|null Absent on standalone and older jobs. */
    protected ?array $staleWindow = null;

    /**
     * The number of times the job may be attempted.
     *
     * @var int
     */
    public int $tries = 3;

    /**
     * The number of seconds to wait before retrying the job.
     *
     * @var int
     */
    public int $backoff = 10;

    /**
     * Create a new job instance.
     *
     * @param string $key
     * @param callable|string $callback Serializable callback (class@method or invokable class)
     * @param int|null $ttl
     * @param array $tags
     * @param string|null $namespace Namespace to write the key under
     * @param string|null $storeName Cache store to write the key to; null for the default store
     * @param array{refresh_id: string, created_at: int, stored_at: int}|null $staleWindow Previous SWR timestamps and the dispatch identifier
     */
    public function __construct(
        string $key,
        callable|string $callback,
        ?int $ttl = null,
        array $tags = [],
        ?string $namespace = null,
        ?string $storeName = null,
        ?array $staleWindow = null
    ) {
        // Closures cannot be safely serialized by Laravel's queue drivers,
        // so reject them early with a clear, actionable error rather than
        // letting the worker fail later with a cryptic serialization warning.
        if ($callback instanceof \Closure) {
            throw new \InvalidArgumentException(
                'BackgroundCacheRefreshJob does not accept Closures because they cannot be serialized for the queue. '
                . 'Pass a serializable callback instead: a "Class@method" string, an invokable class name, '
                . 'or a [Class::class, "staticMethod"] array. For inline closures, use SmartCache::swr() (synchronous in-process refresh).'
            );
        }

        $this->key = $key;
        $this->callback = $callback;
        $this->ttl = $ttl;
        $this->tags = $tags;
        $this->namespace = $namespace;
        $this->storeName = $storeName;
        $this->staleWindow = $staleWindow;
    }

    /**
     * Execute the job.
     *
     * @return void
     */
    public function handle(): void
    {
        try {
            // The callback may itself read through SmartCache, so it runs inside
            // the namespace too, not just the write. A job queued without a
            // namespace runs without one, rather than in whatever namespace an
            // earlier job left active on the worker.
            $this->inNamespace(fn () => $this->storeValue($this->resolveCallback()));
        } catch (\Throwable $e) {
            // Allow the queue to retry exceptions before reopening the window.
            \Illuminate\Support\Facades\Log::warning("Background cache refresh failed for key '{$this->key}': " . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Write the refreshed value.
     *
     * @param mixed $value
     * @return void
     */
    protected function storeValue(mixed $value): void
    {
        // The store the refresh was queued from; before 1.17.0 the value always
        // went to the default store. store() keeps the namespace set above.
        $cache = $this->storeName !== null
            ? SmartCache::store($this->storeName)
            : SmartCache::getFacadeRoot();

        $stored = !empty($this->tags)
            ? $cache->tags($this->tags)->put($this->key, $value, $this->ttl)
            : $cache->put($this->key, $value, $this->ttl);

        if (!$stored) {
            // A rejected write does not throw, even on the sync queue.
            $this->restoreStaleWindow();
        }
    }

    /** Laravel calls this when the job has exhausted its retries. */
    public function failed(?\Throwable $exception): void
    {
        $this->restoreStaleWindow();
    }

    private function restoreStaleWindow(): void
    {
        if ($this->staleWindow === null) {
            return;
        }

        $repository = SmartCache::repository($this->storeName);
        $key = $this->namespace === null ? $this->key : "{$this->namespace}:{$this->key}";
        $metaKey = "_sc_meta:{$key}";
        $current = $repository->get($metaKey);
        if (($current['refresh_id'] ?? null) !== $this->staleWindow['refresh_id']) {
            return;
        }

        $repository->put($metaKey, [
            'created_at' => $this->staleWindow['created_at'],
            'stored_at' => $this->staleWindow['stored_at'],
        ], $this->ttl);
    }

    /**
     * Run the refresh under the namespace it was queued from.
     *
     * A queue worker has no active namespace, and a sync-queue job runs inside a
     * request that may have a different one, so the namespace is set for the
     * refresh and the previous one restored afterwards.
     *
     * @param \Closure $refresh
     * @return void
     */
    protected function inNamespace(\Closure $refresh): void
    {
        $cache = SmartCache::getFacadeRoot();

        // getNamespace() is not on the SmartCache contract.
        if (!\is_callable([$cache, 'getNamespace'])) {
            $refresh();

            return;
        }

        $previous = $cache->getNamespace();

        if ($this->namespace === null) {
            $cache->withoutNamespace();
        } else {
            $cache->namespace($this->namespace);
        }

        try {
            $refresh();
        } finally {
            if ($previous === null) {
                $cache->withoutNamespace();
            } else {
                $cache->namespace($previous);
            }
        }
    }

    /**
     * Resolve and execute the callback.
     *
     * @return mixed
     */
    protected function resolveCallback(): mixed
    {
        $callback = $this->callback;

        // If it's a string like "Class@method", resolve it
        if (\is_string($callback) && str_contains($callback, '@')) {
            [$class, $method] = explode('@', $callback, 2);
            $instance = app($class);
            return $instance->$method();
        }

        // If it's an invokable class name
        if (\is_string($callback) && \class_exists($callback)) {
            $instance = app($callback);
            return $instance();
        }

        // This includes [Class::class, 'staticMethod']. Invoking it directly
        // works even when the class has a private constructor.
        if (\is_callable($callback)) {
            return $callback();
        }

        throw new \InvalidArgumentException('Invalid callback provided for background cache refresh');
    }

    /**
     * Get the tags that should be assigned to the job.
     *
     * @return array
     */
    public function tags(): array
    {
        return ['smart-cache', 'cache-refresh', "key:{$this->key}"];
    }
}
