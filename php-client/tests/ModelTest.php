<?php

declare(strict_types=1);

namespace Arkya\Guard\Tests;

use Arkya\Guard\Model\Formula;
use Arkya\Guard\Model\HostedStatus;
use Arkya\Guard\Model\OverageMode;
use Arkya\Guard\Model\PortProto;
use Arkya\Guard\Model\Profile;
use Arkya\Guard\Model\Router;
use Arkya\Guard\Model\Scope;
use Arkya\Guard\Model\StatsRange;
use Arkya\Guard\Model\TunnelKind;
use PHPUnit\Framework\TestCase;

final class ModelTest extends TestCase
{
    private static function values(string $enum): array
    {
        return array_map(static fn ($case) => $case->value, $enum::cases());
    }

    public function testEnumsMatchTheV1Contract(): void
    {
        self::assertSame(['BASIC', 'STANDARD', 'PRO'], self::values(Formula::class));
        self::assertSame(['generic', 'minecraft-java', 'fivem', 'novalife'], self::values(Profile::class));
        self::assertSame(['tcp', 'udp', 'both'], self::values(PortProto::class));
        self::assertSame(['throttle', 'overage'], self::values(OverageMode::class));
        self::assertSame(['1h', '24h', '7d', '30d'], self::values(StatsRange::class));
        self::assertSame(['wireguard', 'gre'], self::values(TunnelKind::class));
        self::assertSame(['linux', 'mikrotik', 'vyos'], self::values(Router::class));
        self::assertSame(['ACTIVE', 'SIMULATION', 'PAUSED', 'SUSPENDED', 'DELETED'], self::values(HostedStatus::class));
        self::assertSame(
            ['guard.ips:read', 'guard.ips:write', 'guard.tunnels:write', 'guard.stats:read', 'guard.whitelabel:read'],
            self::values(Scope::class),
        );
    }

    public function testIncludedVolumePerFormula(): void
    {
        self::assertSame(3_000_000_000_000, Formula::Basic->includedBytes());
        self::assertSame(3_000_000_000_000, Formula::Standard->includedBytes());
        self::assertSame(10_000_000_000_000, Formula::Pro->includedBytes());
        self::assertFalse(Formula::Basic->isProtected());
        self::assertTrue(Formula::Standard->isProtected());
    }
}
