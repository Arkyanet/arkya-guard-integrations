<?php

declare(strict_types=1);

namespace IpGuard\Tests;

use Arkya\Guard\ApiException;
use PHPUnit\Framework\TestCase;
use Pterodactyl\BlueprintFramework\Extensions\ipguard\Services\IpDirectory;
use Pterodactyl\BlueprintFramework\Extensions\ipguard\Services\KeyGate;

final class IpDirectoryTest extends TestCase
{
    private function directory(FakeTransport $transport, ArrayStore $store, string $scope = 'scope'): IpDirectory
    {
        return new IpDirectory(Fixtures::client($transport), $store, $scope, $store->clock());
    }

    public function testListIsCachedForOneMinute(): void
    {
        $store = new ArrayStore();
        $transport = (new FakeTransport())
            ->queue(200, [Fixtures::ip('ip_1', '177.177.255.176')])
            ->queue(200, [Fixtures::ip('ip_2', '177.177.255.177')]);
        $directory = $this->directory($transport, $store);

        self::assertSame('ip_1', $directory->ips()[0]['id']);
        $store->now += 59;
        self::assertSame('ip_1', $directory->ips()[0]['id']);
        $store->now += 1;
        self::assertSame('ip_2', $directory->ips()[0]['id']);
        self::assertCount(2, $transport->requests);
    }

    public function testOutageGivesTheLastKnownListAndWaitsBeforeRetrying(): void
    {
        $store = new ArrayStore();
        $transport = (new FakeTransport())
            ->queue(200, [Fixtures::ip('ip_1', '177.177.255.176')])
            ->queue(503, ['code' => 'guard.unavailable', 'message' => 'down'])
            ->queue(200, [Fixtures::ip('ip_2', '177.177.255.177')]);
        $directory = $this->directory($transport, $store);

        $directory->ips();
        $store->now += 3600;
        self::assertSame('ip_1', $directory->ips()[0]['id']);
        $store->now += 30;
        self::assertSame('ip_1', $directory->ips()[0]['id']);
        self::assertCount(2, $transport->requests);
        $store->now += 30;
        self::assertSame('ip_2', $directory->ips()[0]['id']);
    }

    public function testOutageWithoutAKnownListGivesNothing(): void
    {
        $store = new ArrayStore();
        $transport = (new FakeTransport())->queue(503, ['code' => 'guard.unavailable', 'message' => 'down']);

        self::assertNull($this->directory($transport, $store)->ips());
    }

    public function testRefusedKeyDropsTheListAndStopsCallingUntilTheQuarterHourRecheck(): void
    {
        $store = new ArrayStore();
        $transport = (new FakeTransport())
            ->queue(200, [Fixtures::ip('ip_1', '177.177.255.176')])
            ->queue(401, ['code' => 'guard.keyInvalid', 'message' => 'no'])
            ->queue(401, ['code' => 'guard.keyInvalid', 'message' => 'no'])
            ->queue(200, [Fixtures::ip('ip_1', '177.177.255.176')]);
        $directory = $this->directory($transport, $store);

        $directory->ips();
        $store->now += 61;
        self::assertNull($directory->ips());
        self::assertTrue($directory->refused());
        for ($i = 0; $i < 20; $i++) {
            $store->now += 10;
            self::assertNull($directory->ips());
        }
        self::assertCount(2, $transport->requests);

        $store->now += KeyGate::RECHECK_SECONDS;
        self::assertNull($directory->ips());
        self::assertCount(3, $transport->requests);
        $store->now += KeyGate::RECHECK_SECONDS;
        self::assertSame('ip_1', $directory->ips()[0]['id']);
        self::assertFalse($directory->refused());
    }

    public function testFreshRaisesAndMarksARefusedKey(): void
    {
        $store = new ArrayStore();
        $transport = (new FakeTransport())->queue(401, ['code' => 'guard.keyInvalid', 'message' => 'no']);
        $directory = $this->directory($transport, $store);

        try {
            $directory->fresh();
            self::fail('accepted a refused key');
        } catch (ApiException $error) {
            self::assertTrue($error->isKeyProblem());
        }
        self::assertTrue($directory->refused());
    }

    public function testDeletedIpsAreLeftOut(): void
    {
        $store = new ArrayStore();
        $transport = (new FakeTransport())->queue(200, [
            Fixtures::ip('ip_1', '177.177.255.176', [], 'DELETED'),
            Fixtures::ip('ip_2', '177.177.255.177', [], 'PAUSED'),
        ]);

        self::assertSame(['ip_2'], array_column($this->directory($transport, $store)->fresh(), 'id'));
    }

    public function testScopeSeparatesTheCachesAndTheRefusal(): void
    {
        $store = new ArrayStore();
        $transport = (new FakeTransport())
            ->queue(401, ['code' => 'guard.keyInvalid', 'message' => 'no'])
            ->queue(200, [Fixtures::ip('ip_2', '177.177.255.177')]);

        self::assertNull($this->directory($transport, $store, 'key-a')->ips());
        self::assertSame('ip_2', $this->directory($transport, $store, 'key-b')->ips()[0]['id']);
    }
}
