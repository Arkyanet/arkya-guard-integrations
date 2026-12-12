<?php

declare(strict_types=1);

namespace ProtectedIps\Pelican\Tests;

use ProtectedIps\Pelican\Services\AllocationMatcher;
use ProtectedIps\Pelican\Services\IpDirectory;
use ProtectedIps\Pelican\Services\LinkIssuer;
use ProtectedIps\Pelican\Services\ProtectionResolver;
use PHPUnit\Framework\TestCase;

final class ProtectionResolverTest extends TestCase
{
    private const SERVER = '6f0c3c62-5a8e-4a43-9d64-3c1c2bfa2a10';

    private ArrayStore $store;

    private function resolver(FakeTransport $transport): ProtectionResolver
    {
        $store = $this->store = new ArrayStore();
        $client = Fixtures::client($transport);
        $now = static fn (): int => 1_800_000_000;

        return new ProtectionResolver(
            new IpDirectory($client, $store, 'k1', $now),
            new LinkIssuer($client, $store, 'k1', $now),
            new AllocationMatcher(),
        );
    }

    private function ips(): array
    {
        return [Fixtures::ip('ip_1', '177.177.255.176', [
            Fixtures::row(25565, 25565, 'tcp', 'minecraft-java'),
            Fixtures::row(25575, 25575, 'tcp', 'generic'),
        ])];
    }

    public function testHiddenWithoutLeasedAllocation(): void
    {
        $transport = (new FakeTransport())->queue(200, $this->ips());
        $resolver = $this->resolver($transport);
        $allocations = [Fixtures::allocation(1, '10.0.0.5', 25565)];

        self::assertFalse($resolver->visible($allocations));
        self::assertSame('hidden', $resolver->resolve(self::SERVER, $allocations, 1, null)['status']);
        self::assertCount(1, $transport->requests);
    }

    public function testHiddenWhenTheListIsUnknown(): void
    {
        $transport = (new FakeTransport())->queue(500, 'oops');
        $resolver = $this->resolver($transport);

        self::assertFalse($resolver->visible([Fixtures::allocation(1, '177.177.255.176', 25565)]));
    }

    public function testReadyWithTheLinkOfThePrimaryAllocation(): void
    {
        $transport = (new FakeTransport())
            ->queue(200, $this->ips())
            ->queue(201, ['url' => 'https://status.example.net/l/rcon', 'expiresAt' => '2027-01-15T08:00:00.000Z']);
        $allocations = [
            Fixtures::allocation(1, '177.177.255.176', 25565),
            Fixtures::allocation(2, '177.177.255.176', 25575),
            Fixtures::allocation(3, '10.0.0.5', 8080),
        ];

        $state = $this->resolver($transport)->resolve(self::SERVER, $allocations, 2, null);

        self::assertSame('ready', $state['status']);
        self::assertSame(2, $state['selected']);
        self::assertSame('https://status.example.net/l/rcon', $state['url']);
        self::assertSame([2, 1], array_column($state['targets'], 'id'));
        self::assertSame(25575, json_decode($transport->requests[1]['body'], true)['port']);
    }

    public function testSelectedAllocationIsUsedAndUnknownOneFallsBack(): void
    {
        $transport = (new FakeTransport())
            ->queue(200, $this->ips())
            ->queue(201, ['url' => 'https://status.example.net/l/a', 'expiresAt' => '2027-01-15T08:00:00.000Z'])
            ->queue(201, ['url' => 'https://status.example.net/l/b', 'expiresAt' => '2027-01-15T08:00:00.000Z']);
        $resolver = $this->resolver($transport);
        $allocations = [Fixtures::allocation(1, '177.177.255.176', 25565), Fixtures::allocation(2, '177.177.255.176', 25575)];

        self::assertSame(1, $resolver->resolve(self::SERVER, $allocations, 2, 1)['selected']);
        self::assertSame(2, $resolver->resolve(self::SERVER, $allocations, 2, 99)['selected']);
    }

    public function testApiErrorGivesUnavailableWithoutDetail(): void
    {
        $transport = (new FakeTransport())
            ->queue(200, $this->ips())
            ->queue(503, ['code' => 'guard.linksUnavailable', 'message' => 'Portal secret missing at 10.1.1.4']);

        $state = $this->resolver($transport)->resolve(self::SERVER, [Fixtures::allocation(1, '177.177.255.176', 25565)], 1, null);

        self::assertSame('unavailable', $state['status']);
        self::assertNull($state['url']);
        self::assertSame([1], array_column($state['targets'], 'id'));
        self::assertStringNotContainsString('10.1.1.4', json_encode($state));
        self::assertStringNotContainsString('linksUnavailable', json_encode($state));
    }

    public function testTargetsExposeNoIdentifierOfTheAccount(): void
    {
        $transport = (new FakeTransport())
            ->queue(200, $this->ips())
            ->queue(201, ['url' => 'https://status.example.net/l/a', 'expiresAt' => '2027-01-15T08:00:00.000Z']);

        $state = $this->resolver($transport)->resolve(self::SERVER, [Fixtures::allocation(1, '177.177.255.176', 25565)], 1, null);

        self::assertSame(['id', 'address'], array_keys($state['targets'][0]));
        self::assertStringNotContainsString(Fixtures::KEY, json_encode($state));
    }

    public function testUndeclaredPortsAreSkippedAndDeclaredOneComesFirst(): void
    {
        $transport = (new FakeTransport())
            ->queue(200, $this->ips())
            ->queue(201, ['url' => 'https://status.example.net/l/mc', 'expiresAt' => '2027-01-15T08:00:00.000Z']);
        $allocations = [
            Fixtures::allocation(1, '177.177.255.176', 27015),
            Fixtures::allocation(2, '177.177.255.176', 25565),
        ];

        $state = $this->resolver($transport)->resolve(self::SERVER, $allocations, 1, null);

        self::assertSame('ready', $state['status']);
        self::assertSame(2, $state['selected']);
        self::assertSame([2], array_column($state['targets'], 'id'));
    }

    public function testHiddenWhenNoPortOfTheServerIsDeclared(): void
    {
        $transport = (new FakeTransport())->queue(200, $this->ips());
        $resolver = $this->resolver($transport);
        $allocations = [Fixtures::allocation(1, '177.177.255.176', 27015)];

        self::assertFalse($resolver->visible($allocations));
        self::assertSame('hidden', $resolver->resolve(self::SERVER, $allocations, 1, null)['status']);
        self::assertCount(1, $transport->requests);
    }

    public function testRefusedKeyShowsUnavailableWithoutAnyCall(): void
    {
        $transport = (new FakeTransport())
            ->queue(200, $this->ips())
            ->queue(401, ['code' => 'guard.keyInvalid', 'message' => 'revoked']);
        $resolver = $this->resolver($transport);
        $allocations = [Fixtures::allocation(1, '177.177.255.176', 25565)];
        self::assertTrue($resolver->visible($allocations));
        $this->store->items = array_map(
            static fn (mixed $value): mixed => is_array($value) && isset($value['fetchedAt']) ? ['fetchedAt' => 0] + $value : $value,
            $this->store->items,
        );

        self::assertTrue($resolver->visible($allocations));
        self::assertTrue($resolver->visible($allocations));
        $state = $resolver->resolve(self::SERVER, $allocations, 1, null);

        self::assertSame('unavailable', $state['status']);
        self::assertSame([1], array_column($state['targets'], 'id'));
        self::assertCount(2, $transport->requests);
    }

    public function testReleasedIpRefreshesTheList(): void
    {
        $transport = (new FakeTransport())
            ->queue(200, $this->ips())
            ->queue(404, ['code' => 'guard.hostedNotFound', 'message' => 'gone'])
            ->queue(200, []);
        $resolver = $this->resolver($transport);
        $allocations = [Fixtures::allocation(1, '177.177.255.176', 25565)];

        self::assertSame('unavailable', $resolver->resolve(self::SERVER, $allocations, 1, null)['status']);
        self::assertFalse($resolver->visible($allocations));
        self::assertSame(2, $transport->count('GET', '/v1/guard/ips'));
    }
}
