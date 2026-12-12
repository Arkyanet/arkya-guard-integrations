<?php

declare(strict_types=1);

namespace IpGuard\Tests;

use PHPUnit\Framework\TestCase;
use Pterodactyl\BlueprintFramework\Extensions\ipguard\Services\AllocationMatcher;

final class AllocationMatcherTest extends TestCase
{
    public function testLeasedAllocationIsMatchedAndPrivateOneIgnored(): void
    {
        $ips = [Fixtures::ip('ip_1', '177.177.255.176')];
        $allocations = [
            Fixtures::allocation(1, '177.177.255.176', 25565),
            Fixtures::allocation(2, '10.0.0.5', 25565),
        ];

        $matches = (new AllocationMatcher())->match($allocations, $ips);

        self::assertCount(1, $matches);
        self::assertSame(1, $matches[0]['allocationId']);
        self::assertSame(7, $matches[0]['serverId']);
        self::assertSame('177.177.255.176', $matches[0]['address']);
        self::assertSame(25565, $matches[0]['port']);
        self::assertSame('ip_1', $matches[0]['ipId']);
        self::assertSame('ip_1', $matches[0]['ip']['id']);
    }

    public function testAliasCarryingTheLeasedIpIsMatched(): void
    {
        $ips = [Fixtures::ip('ip_1', '177.177.255.180')];
        $allocations = [Fixtures::allocation(3, '10.0.0.5', 30120, ' 177.177.255.180 ')];

        $matches = (new AllocationMatcher())->match($allocations, $ips);

        self::assertCount(1, $matches);
        self::assertSame('177.177.255.180', $matches[0]['address']);
        self::assertSame(30120, $matches[0]['port']);
    }

    public function testDeletedIpsAndMalformedRowsAreIgnored(): void
    {
        $ips = [
            Fixtures::ip('ip_1', '177.177.255.176', [], 'DELETED'),
            ['ip' => '177.177.255.177'],
            'oops',
        ];
        $allocations = [
            Fixtures::allocation(1, '177.177.255.176', 25565),
            Fixtures::allocation(2, '177.177.255.177', 25565),
            ['ip' => '177.177.255.176'],
        ];

        self::assertSame([], (new AllocationMatcher())->match($allocations, $ips));
    }

    public function testOrderOfAllocationsIsKept(): void
    {
        $ips = [Fixtures::ip('ip_1', '177.177.255.176'), Fixtures::ip('ip_2', '177.177.255.177')];
        $allocations = [
            Fixtures::allocation(9, '177.177.255.177', 27015),
            Fixtures::allocation(4, '177.177.255.176', 25565),
        ];

        $matches = (new AllocationMatcher())->match($allocations, $ips);

        self::assertSame([9, 4], array_column($matches, 'allocationId'));
        self::assertSame(['ip_2', 'ip_1'], array_column($matches, 'ipId'));
    }

    public function testListWrappedInItemsIsAccepted(): void
    {
        $matches = (new AllocationMatcher())->match(
            [Fixtures::allocation(1, '177.177.255.176', 25565)],
            ['items' => [Fixtures::ip('ip_1', '177.177.255.176')]],
        );

        self::assertCount(1, $matches);
    }
}
