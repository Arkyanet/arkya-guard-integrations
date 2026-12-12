<?php

declare(strict_types=1);

namespace ProtectedIps\Pelican\Tests;

use ProtectedIps\Pelican\Services\AllocationMatcher;
use PHPUnit\Framework\TestCase;

final class AllocationMatcherTest extends TestCase
{
    public function testLeasedAllocationIsMatchedAndPrivateOneIgnored(): void
    {
        $ips = [Fixtures::ip('ip_1', '177.177.255.176', [Fixtures::row(25565, 25565, 'tcp', 'minecraft-java')])];
        $allocations = [
            Fixtures::allocation(1, '177.177.255.176', 25565),
            Fixtures::allocation(2, '10.0.0.5', 25565),
        ];

        $matches = (new AllocationMatcher())->match($allocations, $ips);

        self::assertCount(1, $matches);
        self::assertSame(1, $matches[0]['id']);
        self::assertSame('ip_1', $matches[0]['ipId']);
        self::assertSame('ACTIVE', $matches[0]['ipStatus']);
        self::assertSame('minecraft-java', $matches[0]['profile']);
        self::assertSame('177.177.255.176:25565', $matches[0]['address']);
    }

    public function testPortWithoutRowHasNoProfile(): void
    {
        $ips = [Fixtures::ip('ip_1', '177.177.255.176', [Fixtures::row(30000, 30010, 'udp', 'generic')])];

        $matches = (new AllocationMatcher())->match([Fixtures::allocation(7, '177.177.255.176', 25565)], $ips);

        self::assertNull($matches[0]['profile']);
    }

    public function testPortInsideARangeTakesTheRangeProfile(): void
    {
        $ips = [Fixtures::ip('ip_1', '177.177.255.176', [Fixtures::row(30100, 30200, 'both', 'fivem')])];

        $matches = (new AllocationMatcher())->match([Fixtures::allocation(7, '177.177.255.176', 30120)], $ips);

        self::assertSame('fivem', $matches[0]['profile']);
    }

    public function testDeletedIpsAndMalformedEntriesAreIgnored(): void
    {
        $ips = [
            Fixtures::ip('ip_old', '177.177.255.177', [], 'DELETED'),
            'garbage',
            ['id' => 'ip_x'],
        ];
        $allocations = [Fixtures::allocation(3, '177.177.255.177', 27015), ['ip' => '177.177.255.177']];

        self::assertSame([], (new AllocationMatcher())->match($allocations, $ips));
    }

    public function testAddressIsComparedWithoutSurroundingSpaces(): void
    {
        $ips = [Fixtures::ip('ip_1', '177.177.255.180')];

        $matches = (new AllocationMatcher())->match([Fixtures::allocation(4, ' 177.177.255.180 ', 7777)], $ips);

        self::assertCount(1, $matches);
        self::assertSame('177.177.255.180', $matches[0]['ip']);
    }
}
