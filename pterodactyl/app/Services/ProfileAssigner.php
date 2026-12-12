<?php

declare(strict_types=1);

namespace Pterodactyl\BlueprintFramework\Extensions\ipguard\Services;

use Arkya\Guard\ApiException;
use Arkya\Guard\Client;

final class ProfileAssigner
{
    public const LOCK_SECONDS = 60;

    public const WAIT_SECONDS = 5;

    public function __construct(
        private readonly Client $client,
        private readonly AllocationMatcher $matcher,
        private readonly Locker $locker,
        private readonly string $scope,
    ) {
    }

    public function assign(array $allocation, ?string $profile, ?string $proto): array
    {
        if ($profile !== null && $profile !== '') {
            PortTable::assign([], 1, $proto ?: PortTable::defaultProto($profile), $profile);
        } elseif ($proto !== null && $proto !== '') {
            PortTable::remove([], 1, $proto);
        }
        $matches = $this->matcher->match([$allocation], $this->client->ips());
        if ($matches === []) {
            throw new AllocationNotProtected();
        }
        $match = $matches[0];

        return $this->locker->run(
            'ipguard:' . hash('sha256', $this->scope) . ':ports:' . $match['ipId'],
            self::LOCK_SECONDS,
            self::WAIT_SECONDS,
            fn (): array => $this->write($match['ipId'], $match['port'], $profile, $proto),
        );
    }

    private function write(string $ipId, int $port, ?string $profile, ?string $proto): array
    {
        try {
            return $this->attempt($ipId, $port, $profile, $proto);
        } catch (ApiException $e) {
            if ($e->getErrorCode() !== ApiException::PORTS_CHANGED) {
                throw $e;
            }

            return $this->attempt($ipId, $port, $profile, $proto);
        }
    }

    private function attempt(string $ipId, int $port, ?string $profile, ?string $proto): array
    {
        $ip = $this->client->ip($ipId);
        $current = PortTable::normalise(is_array($ip['ports'] ?? null) ? $ip['ports'] : []);

        if ($profile === null || $profile === '') {
            $next = PortTable::remove($current, $port, $proto ?: 'both');
        } else {
            $next = PortTable::assign($current, $port, $proto ?: PortTable::defaultProto($profile), $profile);
        }

        if ($next === $current) {
            return $ip;
        }

        return $this->client->setPorts($ipId, $next, is_int($ip['portsVersion'] ?? null) ? $ip['portsVersion'] : null);
    }
}
