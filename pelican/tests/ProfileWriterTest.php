<?php

declare(strict_types=1);

namespace ProtectedIps\Pelican\Tests;

use Arkya\Guard\ApiException;
use PHPUnit\Framework\TestCase;
use ProtectedIps\Pelican\Services\IpDirectory;
use ProtectedIps\Pelican\Services\LockUnavailable;
use ProtectedIps\Pelican\Services\ProfileWriter;

final class ProfileWriterTest extends TestCase
{
    private ArrayStore $store;

    private function writer(FakeTransport $transport, FakeLocker $locker): ProfileWriter
    {
        $this->store = new ArrayStore();
        $client = Fixtures::client($transport);

        return new ProfileWriter($client, new IpDirectory($client, $this->store, 'k1', static fn (): int => 1_800_000_000), $locker, 'k1');
    }

    private function ip(array $ports): array
    {
        return [Fixtures::ip('ip_1', '177.177.255.176', $ports)];
    }

    public function testReadAndWriteHappenUnderTheLockOfTheAddress(): void
    {
        $locker = new FakeLocker();
        $transport = new FakeTransport();
        $transport->queue(200, $this->ip([Fixtures::row(25565, 25565, 'both', 'minecraft-java')]));
        $transport->queue(200, Fixtures::ip('ip_1', '177.177.255.176'));
        $writer = $this->writer($transport, $locker);
        $heldDuring = [];
        $transport->onSend = static function () use ($locker, &$heldDuring): void {
            $heldDuring[] = $locker->held;
        };

        self::assertSame(ProfileWriter::SAVED, $writer->apply('177.177.255.176', 25575, 'fivem'));

        self::assertSame([['arkya-guard:k1:ports:177.177.255.176', ProfileWriter::LOCK_SECONDS, ProfileWriter::WAIT_SECONDS]], $locker->calls);
        self::assertSame([true, true], $heldDuring);
        self::assertSame('PUT', $transport->requests[1]['method']);
        self::assertSame([
            'ports' => [
                Fixtures::row(25565, 25565, 'both', 'minecraft-java'),
                Fixtures::row(25575, 25575, 'both', 'fivem'),
            ],
        ], json_decode($transport->requests[1]['body'], true));
    }

    public function testBusyLockMakesNoCall(): void
    {
        $transport = new FakeTransport();
        $writer = $this->writer($transport, new FakeLocker(false));

        $this->expectException(LockUnavailable::class);
        try {
            $writer->apply('177.177.255.176', 25575, 'fivem');
        } finally {
            self::assertSame([], $transport->requests);
        }
    }

    public function testSameTableIsNotWrittenAgain(): void
    {
        $transport = (new FakeTransport())->queue(200, $this->ip([Fixtures::row(25560, 25570, 'both', 'generic')]));

        self::assertSame(ProfileWriter::UNCHANGED, $this->writer($transport, new FakeLocker())->apply('177.177.255.176', 25565, 'generic'));
        self::assertCount(1, $transport->requests);
    }

    public function testReleasedIpIsReportedWithoutWriting(): void
    {
        $transport = (new FakeTransport())->queue(200, [Fixtures::ip('ip_1', '177.177.255.176', [], 'DELETED')]);

        self::assertSame(ProfileWriter::GONE, $this->writer($transport, new FakeLocker())->apply('177.177.255.176', 25565, 'generic'));
        self::assertCount(1, $transport->requests);
    }

    public function testUnknownProfileIsRefusedBeforeTheLock(): void
    {
        $locker = new FakeLocker();
        $transport = new FakeTransport();

        try {
            $this->writer($transport, $locker)->apply('177.177.255.176', 25565, 'quake');
            self::fail('Expected an InvalidArgumentException');
        } catch (\InvalidArgumentException) {
        }
        self::assertSame([], $locker->calls);
        self::assertSame([], $transport->requests);
    }

    public function testApiErrorIsPassedOnAndTheListIsForgotten(): void
    {
        $transport = (new FakeTransport())
            ->queue(200, $this->ip([]))
            ->queue(400, ['code' => 'guard.portsTooMany', 'message' => 'too many']);
        $writer = $this->writer($transport, new FakeLocker());

        try {
            $writer->apply('177.177.255.176', 25565, 'generic');
            self::fail('Expected an ApiException');
        } catch (ApiException $error) {
            self::assertSame('guard.portsTooMany', $error->getErrorCode());
        }
        self::assertSame([], array_filter(array_keys($this->store->items), static fn (string $key): bool => str_ends_with($key, ':ips:list')));
    }

    public function testChangedVersionIsReadAgainAndWrittenOnce(): void
    {
        $other = Fixtures::row(30120, 30120, 'both', 'fivem');
        $transport = (new FakeTransport())
            ->queue(200, [array_merge(Fixtures::ip('ip_1', '177.177.255.176'), ['portsVersion' => 3])])
            ->queue(409, ['code' => 'guard.portsChanged', 'message' => 'changed'])
            ->queue(200, [array_merge(Fixtures::ip('ip_1', '177.177.255.176', [$other]), ['portsVersion' => 4])])
            ->queue(200, Fixtures::ip('ip_1', '177.177.255.176'));

        self::assertSame(ProfileWriter::SAVED, $this->writer($transport, new FakeLocker())->apply('177.177.255.176', 25565, 'generic'));

        self::assertSame(3, json_decode($transport->requests[1]['body'], true)['version']);
        self::assertSame([
            'ports' => [$other, Fixtures::row(25565, 25565, 'both', 'generic')],
            'version' => 4,
        ], json_decode($transport->requests[3]['body'], true));
    }

    public function testLockOutlivesTheWorstCaseOfReadAndWrite(): void
    {
        $worstCall = 10 + 5 + 10;

        self::assertGreaterThanOrEqual(2 * $worstCall, ProfileWriter::LOCK_SECONDS);
    }
}
