<?php

declare(strict_types=1);

namespace Pterodactyl\BlueprintFramework\Extensions\ipguard\Services;

use Arkya\Guard\ApiException;
use Arkya\Guard\Client;

final class LinkIssuer
{
    public const TTL_SECONDS = 3600;

    public const REUSE_SECONDS = 3000;

    public const FAILURE_SECONDS = 180;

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

    public function issue(string $serverUuid, string $ipId, int $port): string
    {
        if ($this->gate->refused()) {
            throw $this->gate->exception();
        }
        $key = $this->prefix() . ':link:' . $this->generation() . ':' . hash('sha256', $serverUuid . '|' . $ipId . '|' . $port);
        $now = ($this->now)();
        $cached = $this->store->get($key);
        if (is_array($cached) && is_string($cached['url'] ?? null) && is_int($cached['issuedAt'] ?? null)
            && $now - $cached['issuedAt'] < self::REUSE_SECONDS) {
            return $cached['url'];
        }
        $failure = $this->store->get($key . ':failed');
        if (is_array($failure) && is_string($failure['code'] ?? null) && is_int($failure['status'] ?? null)
            && is_int($failure['at'] ?? null) && $now - $failure['at'] < self::FAILURE_SECONDS) {
            throw new ApiException($failure['code'], 'The previous link request failed.', $failure['status']);
        }

        try {
            $link = $this->client->link($ipId, $port, self::TTL_SECONDS);
            $url = $link['url'] ?? null;
            if (!is_string($url) || preg_match('#^https://[^\s"\'<>]+$#i', $url) !== 1) {
                throw new ApiException(ApiException::INVALID_RESPONSE, 'The signed link is not an https URL.', 200);
            }
        } catch (ApiException $error) {
            if ($error->isKeyProblem()) {
                $this->gate->refuse($now);
            } else {
                $this->store->put($key . ':failed', ['code' => $error->getErrorCode(), 'status' => $error->getStatus(), 'at' => $now], self::FAILURE_SECONDS);
            }
            throw $error;
        }
        $this->store->put($key, ['url' => $url, 'issuedAt' => $now], self::REUSE_SECONDS);

        return $url;
    }

    public function purge(): void
    {
        $this->store->put($this->prefix() . ':link-generation', bin2hex(random_bytes(8)), KeyGate::REFUSED_SECONDS);
    }

    private function generation(): string
    {
        $generation = $this->store->get($this->prefix() . ':link-generation');

        return is_string($generation) ? $generation : '0';
    }

    private function prefix(): string
    {
        return 'ipguard:' . hash('sha256', $this->scope);
    }
}
