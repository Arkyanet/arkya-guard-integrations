<?php

namespace ProtectedIps\Pelican\Support;

use ProtectedIps\Pelican\Services\Store;
use Illuminate\Contracts\Cache\Repository;

class CacheStore implements Store
{
    public function __construct(private readonly Repository $cache) {}

    public function get(string $key): mixed
    {
        return $this->cache->get($key);
    }

    public function put(string $key, mixed $value, int $seconds): void
    {
        $this->cache->put($key, $value, $seconds);
    }

    public function forget(string $key): void
    {
        $this->cache->forget($key);
    }
}
