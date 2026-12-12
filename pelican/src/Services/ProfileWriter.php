<?php

declare(strict_types=1);

namespace ProtectedIps\Pelican\Services;

use Arkya\Guard\ApiException;
use Arkya\Guard\Client;

final class ProfileWriter
{
    public const LOCK_SECONDS = 60;

    public const WAIT_SECONDS = 5;

    public const SAVED = 'saved';

    public const UNCHANGED = 'unchanged';

    public const GONE = 'gone';

    public function __construct(
        private readonly Client $client,
        private readonly IpDirectory $directory,
        private readonly Locker $locker,
        private readonly string $scope,
    ) {
    }

    public function apply(string $address, int $port, ?string $profile): string
    {
        $address = trim($address);
        if ($profile !== null) {
            PortTable::withProfile([], $port, $profile);
        }

        try {
            return $this->locker->run(
                'arkya-guard:' . $this->scope . ':ports:' . $address,
                self::LOCK_SECONDS,
                self::WAIT_SECONDS,
                fn (): string => $this->write($address, $port, $profile),
            );
        } finally {
            $this->directory->forget();
        }
    }

    private function write(string $address, int $port, ?string $profile): string
    {
        try {
            return $this->attempt($address, $port, $profile);
        } catch (ApiException $e) {
            if ($e->getErrorCode() !== ApiException::PORTS_CHANGED) {
                throw $e;
            }
            $this->directory->forget();

            return $this->attempt($address, $port, $profile);
        }
    }

    private function attempt(string $address, int $port, ?string $profile): string
    {
        $ip = null;
        foreach ($this->directory->fresh() as $item) {
            if (trim((string) ($item['ip'] ?? '')) === $address && ($item['status'] ?? null) !== 'DELETED' && is_string($item['id'] ?? null)) {
                $ip = $item;
            }
        }
        if ($ip === null) {
            return self::GONE;
        }
        $current = PortTable::rows(is_array($ip['ports'] ?? null) ? $ip['ports'] : []);
        $next = PortTable::withProfile($current, $port, $profile);
        if (self::sorted($next) === self::sorted($current)) {
            return self::UNCHANGED;
        }
        $this->client->setPorts($ip['id'], $next, is_int($ip['portsVersion'] ?? null) ? $ip['portsVersion'] : null);

        return self::SAVED;
    }

    private static function sorted(array $rows): array
    {
        usort($rows, static fn (array $a, array $b): int => [$a['from'], $a['proto']] <=> [$b['from'], $b['proto']]);

        return $rows;
    }
}
