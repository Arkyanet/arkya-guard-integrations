<?php

declare(strict_types=1);

namespace IpGuard\Tests;

use Pterodactyl\BlueprintFramework\Extensions\ipguard\Services\Store;

final class ArrayStore implements Store
{
    public int $now = 1_800_000_000;

    private array $items = [];

    public function get(string $key): mixed
    {
        $item = $this->items[$key] ?? null;
        if ($item === null || $item['until'] <= $this->now) {
            return null;
        }

        return $item['value'];
    }

    public function put(string $key, mixed $value, int $seconds): void
    {
        $this->items[$key] = ['value' => $value, 'until' => $this->now + $seconds];
    }

    public function forget(string $key): void
    {
        unset($this->items[$key]);
    }

    public function clock(): \Closure
    {
        return fn (): int => $this->now;
    }
}
