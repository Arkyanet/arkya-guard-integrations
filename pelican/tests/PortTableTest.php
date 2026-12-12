<?php

declare(strict_types=1);

namespace ProtectedIps\Pelican\Tests;

use ProtectedIps\Pelican\Services\PortTable;
use PHPUnit\Framework\TestCase;

final class PortTableTest extends TestCase
{
    public function testAddsARowForAPortWithoutOneAndKeepsTheOthers(): void
    {
        $rows = [Fixtures::row(27015, 27015, 'udp', 'generic')];

        $result = PortTable::withProfile($rows, 25565, 'minecraft-java');

        self::assertSame([
            Fixtures::row(27015, 27015, 'udp', 'generic'),
            Fixtures::row(25565, 25565, 'both', 'minecraft-java'),
        ], $result);
    }

    public function testReplacesTheExactRowForBothProtocolsAndKeepsTheOthers(): void
    {
        $rows = [
            Fixtures::row(25565, 25565, 'tcp', 'generic'),
            Fixtures::row(30120, 30120, 'both', 'fivem'),
        ];

        $result = PortTable::withProfile($rows, 25565, 'minecraft-java');

        self::assertSame([
            Fixtures::row(25565, 25565, 'both', 'minecraft-java'),
            Fixtures::row(30120, 30120, 'both', 'fivem'),
        ], $result);
    }

    public function testSplitsARangeWithoutChangingTheOtherPorts(): void
    {
        $rows = [Fixtures::row(30100, 30200, 'both', 'generic')];

        $result = PortTable::withProfile($rows, 30120, 'fivem');

        self::assertSame([
            Fixtures::row(30100, 30119, 'both', 'generic'),
            Fixtures::row(30120, 30120, 'both', 'fivem'),
            Fixtures::row(30121, 30200, 'both', 'generic'),
        ], $result);
    }

    public function testSplitAtTheEdgesOfARange(): void
    {
        $rows = [Fixtures::row(100, 102, 'udp', 'generic')];

        self::assertSame([
            Fixtures::row(100, 100, 'both', 'novalife'),
            Fixtures::row(101, 102, 'udp', 'generic'),
        ], PortTable::withProfile($rows, 100, 'novalife'));
        self::assertSame([
            Fixtures::row(100, 101, 'udp', 'generic'),
            Fixtures::row(102, 102, 'both', 'novalife'),
        ], PortTable::withProfile($rows, 102, 'novalife'));
    }

    public function testSeparateTcpAndUdpRowsBecomeOneRowForBoth(): void
    {
        $rows = [
            Fixtures::row(7777, 7777, 'tcp', 'generic'),
            Fixtures::row(8000, 8000, 'tcp', 'generic'),
            Fixtures::row(7777, 7777, 'udp', 'generic'),
        ];

        self::assertSame([
            Fixtures::row(7777, 7777, 'both', 'fivem'),
            Fixtures::row(8000, 8000, 'tcp', 'generic'),
        ], PortTable::withProfile($rows, 7777, 'fivem'));
    }

    public function testNullProfileRemovesOnlyThatPort(): void
    {
        $rows = [
            Fixtures::row(25565, 25565, 'tcp', 'minecraft-java'),
            Fixtures::row(25560, 25570, 'udp', 'generic'),
        ];

        self::assertSame([
            Fixtures::row(25560, 25564, 'udp', 'generic'),
            Fixtures::row(25566, 25570, 'udp', 'generic'),
        ], PortTable::withProfile($rows, 25565, null));
    }

    public function testUnknownProfileAndPortAreRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        PortTable::withProfile([], 25565, 'quake');
    }

    public function testPortOutOfRangeIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        PortTable::withProfile([], 70000, 'generic');
    }

    public function testRowsAreNormalisedToTheContractShape(): void
    {
        $rows = [['from' => '27015', 'to' => '27016', 'proto' => 'udp', 'profile' => 'generic', 'extra' => true]];

        self::assertSame([
            Fixtures::row(27015, 27016, 'udp', 'generic'),
            Fixtures::row(25565, 25565, 'both', 'generic'),
        ], PortTable::withProfile($rows, 25565, 'generic'));
    }

    public function testProfileForReadsTheRowCoveringThePort(): void
    {
        $rows = [Fixtures::row(30100, 30200, 'both', 'fivem'), Fixtures::row(25565, 25565, 'tcp', 'minecraft-java')];

        self::assertSame('fivem', PortTable::profileFor($rows, 30150));
        self::assertSame('minecraft-java', PortTable::profileFor($rows, 25565));
        self::assertNull(PortTable::profileFor($rows, 80));
    }

    public function testNewRowAlwaysCoversBothProtocols(): void
    {
        $rows = [Fixtures::row(25000, 26000, 'udp', 'generic')];

        self::assertSame([
            Fixtures::row(25000, 25564, 'udp', 'generic'),
            Fixtures::row(25565, 25565, 'both', 'minecraft-java'),
            Fixtures::row(25566, 26000, 'udp', 'generic'),
        ], PortTable::withProfile($rows, 25565, 'minecraft-java'));
    }

    public function testRoundTripMergesBackIntoOneRow(): void
    {
        $rows = [Fixtures::row(30100, 30200, 'both', 'generic'), Fixtures::row(25565, 25565, 'tcp', 'minecraft-java')];

        $changed = PortTable::withProfile($rows, 30120, 'fivem');
        $back = PortTable::withProfile($changed, 30120, 'generic');

        self::assertSame($rows, $back);
    }

    public function testJoinsNeighbourRowsOfTheSameProfileOnly(): void
    {
        $rows = [
            Fixtures::row(27014, 27014, 'both', 'generic'),
            Fixtures::row(27016, 27020, 'both', 'generic'),
            Fixtures::row(27021, 27021, 'udp', 'generic'),
            Fixtures::row(27013, 27013, 'both', 'fivem'),
        ];

        self::assertSame([
            Fixtures::row(27014, 27020, 'both', 'generic'),
            Fixtures::row(27021, 27021, 'udp', 'generic'),
            Fixtures::row(27013, 27013, 'both', 'fivem'),
        ], PortTable::withProfile($rows, 27015, 'generic'));
    }

    public function testSameProfileOnABothRowGivesTheSameRows(): void
    {
        $rows = [Fixtures::row(25565, 25565, 'both', 'minecraft-java'), Fixtures::row(30000, 30010, 'both', 'generic')];

        self::assertSame($rows, PortTable::withProfile($rows, 25565, 'minecraft-java'));
        self::assertSame($rows, PortTable::withProfile($rows, 30005, 'generic'));
    }
}
