<?php

declare(strict_types=1);

namespace ProtectedIps\Pelican\Tests;

use Arkya\Guard\Client;

final class Fixtures
{
    public const KEY = 'agk_test_0123456789abcdef';

    public static function client(FakeTransport $transport): Client
    {
        return new Client(self::KEY, $transport, 'https://api.example.test', static function (int $seconds): void {
        });
    }

    public static function ip(string $id, string $address, array $ports = [], string $status = 'ACTIVE'): array
    {
        return [
            'id' => $id,
            'ip' => $address,
            'name' => 'node-1',
            'label' => null,
            'formula' => 'STANDARD',
            'status' => $status,
            'ports' => $ports,
        ];
    }

    public static function row(int $from, int $to, string $proto, string $profile): array
    {
        return ['from' => $from, 'to' => $to, 'proto' => $proto, 'profile' => $profile];
    }

    public static function allocation(int $id, string $ip, int $port): array
    {
        return ['id' => $id, 'ip' => $ip, 'port' => $port];
    }
}
