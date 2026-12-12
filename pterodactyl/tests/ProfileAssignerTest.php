<?php

declare(strict_types=1);

namespace IpGuard\Tests;

use PHPUnit\Framework\TestCase;
use Pterodactyl\BlueprintFramework\Extensions\ipguard\Services\AllocationMatcher;
use Pterodactyl\BlueprintFramework\Extensions\ipguard\Services\AllocationNotProtected;
use Pterodactyl\BlueprintFramework\Extensions\ipguard\Services\LockUnavailable;
use Pterodactyl\BlueprintFramework\Extensions\ipguard\Services\ProfileAssigner;

final class ProfileAssignerTest extends TestCase
{
    private const OTHER = ['from' => 30120, 'to' => 30120, 'proto' => 'both', 'profile' => 'fivem'];

    public function testChangingTheProfileOfAPortSendsTheOtherRowsUnchanged(): void
    {
        $current = [self::OTHER, ['from' => 25565, 'to' => 25565, 'proto' => 'tcp', 'profile' => 'generic']];
        $transport = (new FakeTransport())
            ->queue(200, [Fixtures::ip('ip_1', '177.177.255.176', $current)])
            ->queue(200, Fixtures::ip('ip_1', '177.177.255.176', $current))
            ->queue(200, Fixtures::ip('ip_1', '177.177.255.176'));
        $assigner = new ProfileAssigner(Fixtures::client($transport), new AllocationMatcher(), new FakeLocker(), 'scope');

        $assigner->assign(Fixtures::allocation(1, '177.177.255.176', 25565), 'minecraft-java', null);

        self::assertSame(['GET ips', 'GET ips/ip_1', 'PUT ips/ip_1/ports'], $transport->paths());
        self::assertSame(['ports' => [
            self::OTHER,
            ['from' => 25565, 'to' => 25565, 'proto' => 'tcp', 'profile' => 'minecraft-java'],
        ]], $transport->requests[2]['body']);
    }

    public function testChangedVersionIsReadAgainAndWrittenOnce(): void
    {
        $transport = (new FakeTransport())
            ->queue(200, [Fixtures::ip('ip_1', '177.177.255.176')])
            ->queue(200, array_merge(Fixtures::ip('ip_1', '177.177.255.176'), ['portsVersion' => 3]))
            ->queue(409, ['code' => 'guard.portsChanged', 'message' => 'changed'])
            ->queue(200, array_merge(Fixtures::ip('ip_1', '177.177.255.176', [self::OTHER]), ['portsVersion' => 4]))
            ->queue(200, Fixtures::ip('ip_1', '177.177.255.176'));

        (new ProfileAssigner(Fixtures::client($transport), new AllocationMatcher(), new FakeLocker(), 'scope'))
            ->assign(Fixtures::allocation(1, '177.177.255.176', 25565), 'generic', 'udp');

        self::assertSame(['GET ips', 'GET ips/ip_1', 'PUT ips/ip_1/ports', 'GET ips/ip_1', 'PUT ips/ip_1/ports'], $transport->paths());
        self::assertSame(3, $transport->requests[2]['body']['version']);
        self::assertSame(['ports' => [
            self::OTHER,
            ['from' => 25565, 'to' => 25565, 'proto' => 'udp', 'profile' => 'generic'],
        ], 'version' => 4], $transport->requests[4]['body']);
    }

    public function testExplicitProtocolIsUsed(): void
    {
        $transport = (new FakeTransport())
            ->queue(200, [Fixtures::ip('ip_1', '177.177.255.176')])
            ->queue(200, Fixtures::ip('ip_1', '177.177.255.176', [self::OTHER]))
            ->queue(200, Fixtures::ip('ip_1', '177.177.255.176'));

        (new ProfileAssigner(Fixtures::client($transport), new AllocationMatcher(), new FakeLocker(), 'scope'))
            ->assign(Fixtures::allocation(1, '177.177.255.176', 25565), 'generic', 'udp');

        self::assertSame(['ports' => [
            self::OTHER,
            ['from' => 25565, 'to' => 25565, 'proto' => 'udp', 'profile' => 'generic'],
        ]], $transport->requests[2]['body']);
    }

    public function testNoProfileRemovesOnlyTheRowOfThePort(): void
    {
        $current = [['from' => 25565, 'to' => 25565, 'proto' => 'tcp', 'profile' => 'minecraft-java'], self::OTHER];
        $transport = (new FakeTransport())
            ->queue(200, [Fixtures::ip('ip_1', '177.177.255.176')])
            ->queue(200, Fixtures::ip('ip_1', '177.177.255.176', $current))
            ->queue(200, Fixtures::ip('ip_1', '177.177.255.176'));

        (new ProfileAssigner(Fixtures::client($transport), new AllocationMatcher(), new FakeLocker(), 'scope'))
            ->assign(Fixtures::allocation(1, '177.177.255.176', 25565), null, null);

        self::assertSame(['ports' => [self::OTHER]], $transport->requests[2]['body']);
    }

    public function testUnchangedTableIsNotSent(): void
    {
        $current = [['from' => 25565, 'to' => 25565, 'proto' => 'tcp', 'profile' => 'minecraft-java']];
        $transport = (new FakeTransport())
            ->queue(200, [Fixtures::ip('ip_1', '177.177.255.176')])
            ->queue(200, Fixtures::ip('ip_1', '177.177.255.176', $current));

        (new ProfileAssigner(Fixtures::client($transport), new AllocationMatcher(), new FakeLocker(), 'scope'))
            ->assign(Fixtures::allocation(1, '177.177.255.176', 25565), 'minecraft-java', 'tcp');

        self::assertSame(['GET ips', 'GET ips/ip_1'], $transport->paths());
    }

    public function testAllocationOutsideTheLeasedIpsIsRefusedWithoutWriting(): void
    {
        $transport = (new FakeTransport())->queue(200, [Fixtures::ip('ip_1', '177.177.255.176')]);

        $this->expectException(AllocationNotProtected::class);

        try {
            (new ProfileAssigner(Fixtures::client($transport), new AllocationMatcher(), new FakeLocker(), 'scope'))
                ->assign(Fixtures::allocation(2, '10.0.0.5', 25565), 'generic', null);
        } finally {
            self::assertSame(['GET ips'], $transport->paths());
        }
    }

    public function testReadAndWriteHappenUnderASixtySecondLockPerIp(): void
    {
        $locker = new FakeLocker();
        $inner = (new FakeTransport())
            ->queue(200, [Fixtures::ip('ip_1', '177.177.255.176')])
            ->queue(200, Fixtures::ip('ip_1', '177.177.255.176'))
            ->queue(200, Fixtures::ip('ip_1', '177.177.255.176'));
        $held = [];
        $transport = new class ($inner, $locker, $held) implements \Arkya\Guard\Transport {
            public function __construct(private FakeTransport $inner, private FakeLocker $locker, private array &$held)
            {
            }

            public function send(string $method, string $url, array $headers, ?string $body): array
            {
                $this->held[] = $method . ' ' . ($this->locker->held ? 'locked' : 'free');

                return $this->inner->send($method, $url, $headers, $body);
            }
        };

        (new ProfileAssigner(new \Arkya\Guard\Client('agk_test_secret', $transport, 'https://api.test'), new AllocationMatcher(), $locker, 'scope'))
            ->assign(Fixtures::allocation(1, '177.177.255.176', 25565), 'minecraft-java', null);

        self::assertSame([['ipguard:' . hash('sha256', 'scope') . ':ports:ip_1', 60, 5]], $locker->calls);
        self::assertSame(['GET free', 'GET locked', 'PUT locked'], $held);
    }

    public function testBusyLockWritesNothing(): void
    {
        $transport = (new FakeTransport())->queue(200, [Fixtures::ip('ip_1', '177.177.255.176')]);

        $this->expectException(LockUnavailable::class);

        try {
            (new ProfileAssigner(Fixtures::client($transport), new AllocationMatcher(), new FakeLocker(false), 'scope'))
                ->assign(Fixtures::allocation(1, '177.177.255.176', 25565), 'minecraft-java', null);
        } finally {
            self::assertSame(['GET ips'], $transport->paths());
        }
    }

    public function testInvalidProfileIsRefusedBeforeAnyCall(): void
    {
        $transport = new FakeTransport();

        $this->expectException(\InvalidArgumentException::class);

        try {
            (new ProfileAssigner(Fixtures::client($transport), new AllocationMatcher(), new FakeLocker(), 'scope'))
                ->assign(Fixtures::allocation(1, '177.177.255.176', 25565), 'rust', null);
        } finally {
            self::assertSame([], $transport->requests);
        }
    }
}
