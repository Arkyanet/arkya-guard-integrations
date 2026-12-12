<?php

declare(strict_types=1);

namespace ProtectedIps\Pelican\Services;

interface Store
{
    public function get(string $key): mixed;

    public function put(string $key, mixed $value, int $seconds): void;

    public function forget(string $key): void;
}
