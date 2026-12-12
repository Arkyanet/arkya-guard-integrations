<?php

declare(strict_types=1);

namespace Pterodactyl\BlueprintFramework\Extensions\ipguard\Services;

use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository;

final class CacheLocker implements Locker
{
    public function __construct(private readonly Repository $cache)
    {
    }

    public function run(string $key, int $seconds, int $waitSeconds, \Closure $callback): mixed
    {
        $store = $this->cache->getStore();
        if (!$store instanceof LockProvider) {
            return $callback();
        }

        try {
            return $store->lock($key, $seconds)->block($waitSeconds, $callback);
        } catch (LockTimeoutException) {
            throw new LockUnavailable($key);
        }
    }
}
