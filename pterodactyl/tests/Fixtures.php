<?php

declare(strict_types=1);

namespace IpGuard\Tests;

use Arkya\Guard\Client;

final class Fixtures
{
    public static function client(FakeTransport $transport, ?\Closure $sleep = null): Client
    {
        return new Client('agk_test_secret', $transport, 'https://api.test', $sleep ?? static function (int $seconds): void {
        });
    }

    public static function ip(string $id, string $address, array $ports = [], string $status = 'ACTIVE'): array
    {
        return [
            'id' => $id,
            'ip' => $address,
            'name' => null,
            'label' => null,
            'formula' => 'STANDARD',
            'status' => $status,
            'ports' => $ports,
            'served' => true,
        ];
    }

    public static function allocation(int $id, string $ip, int $port, ?string $alias = null, ?int $serverId = 7): array
    {
        return ['id' => $id, 'ip' => $ip, 'ip_alias' => $alias, 'port' => $port, 'server_id' => $serverId];
    }
}
