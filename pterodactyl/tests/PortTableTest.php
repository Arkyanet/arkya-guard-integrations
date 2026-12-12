<?php

declare(strict_types=1);

namespace IpGuard\Tests;

use PHPUnit\Framework\TestCase;
use Pterodactyl\BlueprintFramework\Extensions\ipguard\Services\PortInRange;
use Pterodactyl\BlueprintFramework\Extensions\ipguard\Services\PortTable;

final class PortTableTest extends TestCase
{
    private const OTHERS = [
        ['from' => 30120, 'to' => 30120, 'proto' => 'both', 'profile' => 'fivem'],
        ['from' => 27000, 'to' => 27010, 'proto' => 'udp', 'profile' => 'generic'],
    ];

    public function testAddsTheRowOfThePortAndKeepsTheOthers(): void
    {
        $ports = PortTable::assign(self::OTHERS, 25565, 'tcp', 'minecraft-java');

        self::assertSame(self::OTHERS[0], $ports[0]);
        self::assertSame(self::OTHERS[1], $ports[1]);
        self::assertSame(['from' => 25565, 'to' => 25565, 'proto' => 'tcp', 'profile' => 'minecraft-java'], $ports[2]);
        self::assertCount(3, $ports);
    }

    public function testReplacesOnlyTheRowOfThePort(): void
    {
        $current = [
            self::OTHERS[0],
            ['from' => 25565, 'to' => 25565, 'proto' => 'tcp', 'profile' => 'generic'],
            self::OTHERS[1],
        ];

        $ports = PortTable::assign($current, 25565, 'tcp', 'minecraft-java');

        self::assertSame([
            self::OTHERS[0],
            ['from' => 25565, 'to' => 25565, 'proto' => 'tcp', 'profile' => 'minecraft-java'],
            self::OTHERS[1],
        ], $ports);
    }

    public function testKeepsARowOfTheSamePortOnTheOtherProtocol(): void
    {
        $current = [
            ['from' => 25565, 'to' => 25565, 'proto' => 'udp', 'profile' => 'generic'],
            ['from' => 25565, 'to' => 25565, 'proto' => 'tcp', 'profile' => 'generic'],
        ];

        $ports = PortTable::assign($current, 25565, 'tcp', 'minecraft-java');

        self::assertSame([
            ['from' => 25565, 'to' => 25565, 'proto' => 'udp', 'profile' => 'generic'],
            ['from' => 25565, 'to' => 25565, 'proto' => 'tcp', 'profile' => 'minecraft-java'],
        ], $ports);
    }

    public function testBothReplacesTcpAndUdpRowsOfThePort(): void
    {
        $current = [
            ['from' => 30120, 'to' => 30120, 'proto' => 'udp', 'profile' => 'generic'],
            self::OTHERS[1],
            ['from' => 30120, 'to' => 30120, 'proto' => 'tcp', 'profile' => 'generic'],
        ];

        $ports = PortTable::assign($current, 30120, 'both', 'fivem');

        self::assertSame([
            ['from' => 30120, 'to' => 30120, 'proto' => 'both', 'profile' => 'fivem'],
            self::OTHERS[1],
        ], $ports);
    }

    public function testPortInsideARangeIsRefused(): void
    {
        $this->expectException(PortInRange::class);

        PortTable::assign(self::OTHERS, 27005, 'udp', 'generic');
    }

    public function testRangeOnTheOtherProtocolDoesNotBlock(): void
    {
        $ports = PortTable::assign(self::OTHERS, 27005, 'tcp', 'generic');

        self::assertSame(self::OTHERS, array_slice($ports, 0, 2));
        self::assertSame(['from' => 27005, 'to' => 27005, 'proto' => 'tcp', 'profile' => 'generic'], $ports[2]);
    }

    public function testRemoveDropsOnlyTheRowOfThePort(): void
    {
        $current = [self::OTHERS[0], ['from' => 25565, 'to' => 25565, 'proto' => 'tcp', 'profile' => 'minecraft-java'], self::OTHERS[1]];

        self::assertSame(self::OTHERS, PortTable::remove($current, 25565, 'both'));
    }

    public function testRemoveOfAPortInsideARangeIsRefused(): void
    {
        $this->expectException(PortInRange::class);

        PortTable::remove(self::OTHERS, 27001, 'both');
    }

    public function testRowsAreNormalisedToTheFourFieldsOfTheContract(): void
    {
        $current = [['to' => 30120, 'from' => 30120, 'profile' => 'fivem', 'proto' => 'both', 'extra' => 1]];

        $ports = PortTable::assign($current, 25565, 'tcp', 'minecraft-java');

        self::assertSame(self::OTHERS[0], $ports[0]);
    }

    public function testInvalidValuesAreRefused(): void
    {
        foreach ([[0, 'tcp', 'generic'], [65536, 'tcp', 'generic'], [25565, 'sctp', 'generic'], [25565, 'tcp', 'rust']] as [$port, $proto, $profile]) {
            try {
                PortTable::assign([], $port, $proto, $profile);
                self::fail('accepted ' . $port . '/' . $proto . '/' . $profile);
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function testProfileForReadsTheRowCoveringThePort(): void
    {
        self::assertSame('fivem', PortTable::profileFor(self::OTHERS, 30120)['profile']);
        self::assertSame('generic', PortTable::profileFor(self::OTHERS, 27003)['profile']);
        self::assertNull(PortTable::profileFor(self::OTHERS, 25565));
    }

    public function testDefaultProtocolPerProfile(): void
    {
        self::assertSame('tcp', PortTable::defaultProto('minecraft-java'));
        self::assertSame('both', PortTable::defaultProto('fivem'));
        self::assertSame('both', PortTable::defaultProto('novalife'));
        self::assertSame('both', PortTable::defaultProto('generic'));
    }
}
