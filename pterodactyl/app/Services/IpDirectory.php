<?php

declare(strict_types=1);

namespace Pterodactyl\BlueprintFramework\Extensions\ipguard\Services;

use Arkya\Guard\ApiException;
use Arkya\Guard\Client;

final class IpDirectory
{
    public const FRESH_SECONDS = 60;

    public const KEEP_SECONDS = 86400;

    public const RETRY_SECONDS = 60;

    private readonly \Closure $now;

    private readonly KeyGate $gate;

    public function __construct(
        private readonly Client $client,
        private readonly Store $store,
        private readonly string $scope,
        ?\Closure $now = null,
    ) {
        $this->now = $now ?? static fn (): int => time();
        $this->gate = new KeyGate($store, $scope);
    }

    public function refused(): bool
    {
        return $this->gate->refused();
    }

    public function ips(): ?array
    {
        $now = ($this->now)();
        if ($this->gate->refused()) {
            return $this->recheck($now);
        }
        $entry = $this->entry();
        if ($entry !== null && $now - $entry['fetchedAt'] < self::FRESH_SECONDS) {
            return $entry['items'];
        }
        $failedAt = $this->store->get($this->key('failed'));
        if (is_int($failedAt) && $now - $failedAt < self::RETRY_SECONDS) {
            return $entry['items'] ?? null;
        }

        try {
            return $this->fresh();
        } catch (ApiException $error) {
            if ($error->isKeyProblem()) {
                return null;
            }
            $this->store->put($this->key('failed'), $now, self::RETRY_SECONDS);

            return $entry['items'] ?? null;
        }
    }

    public function fresh(): array
    {
        try {
            $list = $this->client->ips();
        } catch (ApiException $error) {
            if ($error->isKeyProblem()) {
                $this->gate->refuse(($this->now)());
            }
            throw $error;
        }
        if (isset($list['items']) && is_array($list['items'])) {
            $list = $list['items'];
        }
        $items = [];
        foreach ($list as $ip) {
            if (is_array($ip) && is_string($ip['id'] ?? null) && is_string($ip['ip'] ?? null) && ($ip['status'] ?? null) !== 'DELETED') {
                $items[] = $ip;
            }
        }
        $this->store->put($this->key('list'), ['fetchedAt' => ($this->now)(), 'items' => $items], self::KEEP_SECONDS);
        $this->store->forget($this->key('failed'));
        $this->gate->clear();

        return $items;
    }

    public function forget(): void
    {
        $this->store->forget($this->key('list'));
        $this->store->forget($this->key('failed'));
    }

    private function recheck(int $now): ?array
    {
        if (!$this->gate->recheckDue($now)) {
            return null;
        }
        $this->gate->refuse($now);

        try {
            return $this->fresh();
        } catch (ApiException) {
            return null;
        }
    }

    private function entry(): ?array
    {
        $entry = $this->store->get($this->key('list'));
        if (!is_array($entry) || !is_int($entry['fetchedAt'] ?? null) || !is_array($entry['items'] ?? null)) {
            return null;
        }

        return $entry;
    }

    private function key(string $name): string
    {
        return 'ipguard:' . hash('sha256', $this->scope) . ':ips:' . $name;
    }
}
