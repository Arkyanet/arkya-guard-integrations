<?php

declare(strict_types=1);

namespace ProtectedIps\Pelican\Tests;

use ProtectedIps\Pelican\Services\IpDirectory;
use PHPUnit\Framework\TestCase;

final class IpDirectoryTest extends TestCase
{
    private int $now = 1_800_000_000;

    private function directory(FakeTransport $transport, ArrayStore $store, string $scope = 'k1'): IpDirectory
    {
        return new IpDirectory(Fixtures::client($transport), $store, $scope, fn (): int => $this->now);
    }

    public function testListIsCachedFiveMinutes(): void
    {
        $first = [Fixtures::ip('ip_1', '177.177.255.176')];
        $second = [Fixtures::ip('ip_1', '177.177.255.176'), Fixtures::ip('ip_2', '177.177.255.177')];
        $transport = (new FakeTransport())->queue(200, $first)->queue(200, $second);
        $store = new ArrayStore();

        self::assertSame($first, $this->directory($transport, $store)->ips());
        $this->now += 299;
        self::assertSame($first, $this->directory($transport, $store)->ips());
        $this->now += 1;
        self::assertSame($second, $this->directory($transport, $store)->ips());
        self::assertSame(2, $transport->count('GET', '/v1/guard/ips'));
    }

    public function testStaleListIsKeptWhenTheApiFails(): void
    {
        $list = [Fixtures::ip('ip_1', '177.177.255.176')];
        $transport = (new FakeTransport())
            ->queue(200, $list)
            ->queue(503, ['code' => 'guard.unavailable', 'message' => 'down']);
        $store = new ArrayStore();

        $this->directory($transport, $store)->ips();
        $this->now += 600;

        self::assertSame($list, $this->directory($transport, $store)->ips());
        self::assertSame($list, $this->directory($transport, $store)->ips());
        self::assertCount(2, $transport->requests);
    }

    public function testNoListWithoutDataAndNoRetryForAMinute(): void
    {
        $transport = (new FakeTransport())
            ->queue(503, ['code' => 'guard.unavailable', 'message' => 'down'])
            ->queue(200, [Fixtures::ip('ip_1', '177.177.255.176')]);
        $store = new ArrayStore();

        self::assertNull($this->directory($transport, $store)->ips());
        $this->now += 59;
        self::assertNull($this->directory($transport, $store)->ips());
        self::assertCount(1, $transport->requests);
        $this->now += 1;
        self::assertCount(1, $this->directory($transport, $store)->ips());
    }

    public function testRefusedKeyGivesNoListAndNoMoreCalls(): void
    {
        $list = [Fixtures::ip('ip_1', '177.177.255.176')];
        $transport = (new FakeTransport())
            ->queue(200, $list)
            ->queue(401, ['code' => 'guard.keyInvalid', 'message' => 'revoked'])
            ->queue(200, $list);
        $store = new ArrayStore();
        $directory = $this->directory($transport, $store);
        $directory->ips();

        $this->now += 600;
        self::assertNull($directory->ips());
        self::assertTrue($directory->refused());
        $this->now += IpDirectory::RECHECK_SECONDS - 1;
        self::assertNull($directory->ips());
        self::assertCount(2, $transport->requests);
        self::assertSame($list, $directory->lastKnown());

        self::assertSame($list, $directory->fresh());
        self::assertFalse($directory->refused());
        self::assertSame($list, $directory->ips());
    }

    public function testRefreshForgetsTheCachedList(): void
    {
        $transport = (new FakeTransport())->queue(200, [])->queue(200, [Fixtures::ip('ip_1', '177.177.255.176')]);
        $store = new ArrayStore();
        $directory = $this->directory($transport, $store);

        self::assertSame([], $directory->ips());
        $directory->forget();
        self::assertCount(1, $directory->ips());
    }

    public function testFreshThrowsInsteadOfUsingTheCache(): void
    {
        $transport = (new FakeTransport())
            ->queue(200, [])
            ->queue(403, ['code' => 'guard.scopeMissing', 'message' => 'scope', 'missing' => ['guard.ips:read']]);
        $directory = $this->directory($transport, new ArrayStore());
        $directory->ips();

        $this->expectException(\Arkya\Guard\ApiException::class);
        $directory->fresh();
    }

    public function testCacheIsScopedByKey(): void
    {
        $transport = (new FakeTransport())->queue(200, [])->queue(200, []);
        $store = new ArrayStore();

        $this->directory($transport, $store, 'k1')->ips();
        $this->directory($transport, $store, 'k2')->ips();

        self::assertCount(2, $transport->requests);
    }

    public function testRefusedKeyIsReadAgainOnceEveryQuarterOfAnHour(): void
    {
        $list = [Fixtures::ip('ip_1', '177.177.255.176')];
        $transport = (new FakeTransport())
            ->queue(401, ['code' => 'guard.keyInvalid', 'message' => 'blip'])
            ->queue(401, ['code' => 'guard.keyInvalid', 'message' => 'still'])
            ->queue(200, $list);
        $store = new ArrayStore();
        $directory = $this->directory($transport, $store);

        self::assertNull($directory->ips());
        self::assertTrue($directory->refused());
        $this->now += IpDirectory::RECHECK_SECONDS - 1;
        self::assertNull($directory->ips());
        self::assertCount(1, $transport->requests);

        $this->now += 1;
        self::assertNull($directory->ips());
        self::assertNull($directory->ips());
        self::assertCount(2, $transport->requests);
        self::assertTrue($directory->refused());

        $this->now += IpDirectory::RECHECK_SECONDS - 1;
        self::assertNull($directory->ips());
        self::assertCount(2, $transport->requests);
        $this->now += 1;
        self::assertSame($list, $directory->ips());
        self::assertFalse($directory->refused());
        self::assertCount(3, $transport->requests);
    }

    public function testRecheckFailingForAnotherReasonKeepsTheKeyRefused(): void
    {
        $transport = (new FakeTransport())
            ->queue(401, ['code' => 'guard.keyInvalid', 'message' => 'x'])
            ->queue(503, ['code' => 'guard.unavailable', 'message' => 'down']);
        $directory = $this->directory($transport, new ArrayStore());

        $directory->ips();
        $this->now += IpDirectory::RECHECK_SECONDS;

        self::assertNull($directory->ips());
        self::assertTrue($directory->refused());
        self::assertNull($directory->ips());
        self::assertCount(2, $transport->requests);
    }
}
