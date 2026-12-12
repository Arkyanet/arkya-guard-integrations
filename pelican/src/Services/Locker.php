<?php

declare(strict_types=1);

namespace ProtectedIps\Pelican\Services;

interface Locker
{
    public function run(string $key, int $seconds, int $waitSeconds, \Closure $callback): mixed;
}
