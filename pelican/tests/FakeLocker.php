<?php

declare(strict_types=1);

namespace ProtectedIps\Pelican\Tests;

use ProtectedIps\Pelican\Services\Locker;
use ProtectedIps\Pelican\Services\LockUnavailable;

final class FakeLocker implements Locker
{
    public array $calls = [];

    public bool $held = false;

    public function __construct(private readonly bool $available = true)
    {
    }

    public function run(string $key, int $seconds, int $waitSeconds, \Closure $callback): mixed
    {
        $this->calls[] = [$key, $seconds, $waitSeconds];
        if (!$this->available) {
            throw new LockUnavailable($key);
        }
        $this->held = true;
        try {
            return $callback();
        } finally {
            $this->held = false;
        }
    }
}
