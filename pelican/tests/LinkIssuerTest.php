<?php

declare(strict_types=1);

namespace ProtectedIps\Pelican\Tests;

use Arkya\Guard\ApiException;
use ProtectedIps\Pelican\Services\IpDirectory;
use ProtectedIps\Pelican\Services\KeyGate;
use ProtectedIps\Pelican\Services\LinkIssuer;
use PHPUnit\Framework\TestCase;

final class LinkIssuerTest extends TestCase
{
    private const SERVER = '6f0c3c62-5a8e-4a43-9d64-3c1c2bfa2a10';

    private int $now = 1_800_000_000;

    private function issuer(FakeTransport $transport, ArrayStore $store, string $scope = 'k1'): LinkIssuer
    {
        return new LinkIssuer(Fixtures::client($transport), $store, $scope, fn (): int => $this->now);
    }

    private function link(string $suffix): array
    {
        return ['url' => 'https://status.example.net/l/' . $suffix, 'expiresAt' => '2027-01-15T08:00:00.000Z'];
    }

    public function testIssuesALinkForTheAllocationPortWithAOneHourLifetime(): void
    {
        $transport = (new FakeTransport())->queue(201, $this->link('a'));

        $url = $this->issuer($transport, new ArrayStore())->issue(self::SERVER, 'ip_1', 25565);

        self::assertSame('https://status.example.net/l/a', $url);
        self::assertSame('POST', $transport->requests[0]['method']);
        self::assertSame('https://api.example.test/v1/guard/links', $transport->requests[0]['url']);
        self::assertSame(['ipId' => 'ip_1', 'port' => 25565, 'ttlSeconds' => 3600], json_decode($transport->requests[0]['body'], true));
    }

    public function testLinkIsReusedBeforeFiftyMinutesAndRenewedAfter(): void
    {
        $transport = (new FakeTransport())->queue(201, $this->link('a'))->queue(201, $this->link('b'));
        $store = new ArrayStore();
        $issuer = $this->issuer($transport, $store);

        self::assertSame('https://status.example.net/l/a', $issuer->issue(self::SERVER, 'ip_1', 25565));
        $this->now += 50 * 60 - 1;
        self::assertSame('https://status.example.net/l/a', $issuer->issue(self::SERVER, 'ip_1', 25565));
        self::assertCount(1, $transport->requests);
        $this->now += 1;
        self::assertSame('https://status.example.net/l/b', $issuer->issue(self::SERVER, 'ip_1', 25565));
        self::assertCount(2, $transport->requests);
    }

    public function testCacheIsPerServerPortAndKey(): void
    {
        $transport = (new FakeTransport())
            ->queue(201, $this->link('a'))
            ->queue(201, $this->link('b'))
            ->queue(201, $this->link('c'))
            ->queue(201, $this->link('d'));
        $store = new ArrayStore();

        $this->issuer($transport, $store)->issue(self::SERVER, 'ip_1', 25565);
        $this->issuer($transport, $store)->issue('11111111-2222-3333-4444-555555555555', 'ip_1', 25565);
        $this->issuer($transport, $store)->issue(self::SERVER, 'ip_1', 25566);
        $this->issuer($transport, $store, 'k2')->issue(self::SERVER, 'ip_1', 25565);

        self::assertCount(4, $transport->requests);
    }

    public function testRefusedLinkIsCachedForAFewMinutes(): void
    {
        $transport = (new FakeTransport())
            ->queue(409, ['code' => 'guard.portNotDeclared', 'message' => 'Port not declared'])
            ->queue(201, $this->link('a'));
        $issuer = $this->issuer($transport, new ArrayStore());

        foreach ([0, LinkIssuer::FAILURE_SECONDS - 1] as $offset) {
            $this->now = 1_800_000_000 + $offset;
            try {
                $issuer->issue(self::SERVER, 'ip_1', 25565);
                self::fail('Expected an ApiException');
            } catch (ApiException $error) {
                self::assertSame('guard.portNotDeclared', $error->getErrorCode());
                self::assertSame(409, $error->getStatus());
            }
        }
        self::assertCount(1, $transport->requests);

        $this->now = 1_800_000_000 + LinkIssuer::FAILURE_SECONDS;
        self::assertSame('https://status.example.net/l/a', $issuer->issue(self::SERVER, 'ip_1', 25565));
        self::assertCount(2, $transport->requests);
    }

    public function testRefusedKeyStopsEveryCallUntilCleared(): void
    {
        $transport = (new FakeTransport())
            ->queue(401, ['code' => 'guard.keyInvalid', 'message' => 'bad key'])
            ->queue(201, $this->link('a'));
        $store = new ArrayStore();
        $issuer = $this->issuer($transport, $store);

        foreach ([0, 3600, 86400] as $offset) {
            $this->now = 1_800_000_000 + $offset;
            try {
                $issuer->issue(self::SERVER, 'ip_2', 27015);
                self::fail('Expected an ApiException');
            } catch (ApiException $error) {
                self::assertTrue($error->isKeyProblem());
            }
        }
        self::assertCount(1, $transport->requests);

        (new KeyGate($store, 'k1'))->clear();
        self::assertSame('https://status.example.net/l/a', $issuer->issue(self::SERVER, 'ip_2', 27015));
    }

    public function testPurgeDropsCachedLinksAndFailures(): void
    {
        $transport = (new FakeTransport())
            ->queue(201, $this->link('a'))
            ->queue(201, $this->link('b'));
        $issuer = $this->issuer($transport, new ArrayStore());

        $issuer->issue(self::SERVER, 'ip_1', 25565);
        $issuer->purge();

        self::assertSame('https://status.example.net/l/b', $issuer->issue(self::SERVER, 'ip_1', 25565));
        self::assertCount(2, $transport->requests);
    }

    public function testUrlThatIsNotHttpIsRefused(): void
    {
        $transport = (new FakeTransport())->queue(201, ['url' => 'javascript:alert(1)', 'expiresAt' => '2027-01-15T08:00:00.000Z']);
        $store = new ArrayStore();

        try {
            $this->issuer($transport, $store)->issue(self::SERVER, 'ip_1', 25565);
            self::fail('Expected an ApiException');
        } catch (ApiException $error) {
            self::assertSame(ApiException::INVALID_RESPONSE, $error->getErrorCode());
        }
        self::assertSame([], array_filter($store->items, static fn (mixed $value): bool => is_array($value) && isset($value['url'])));
    }

    public function testCachedEntryOfAnotherShapeIsIgnored(): void
    {
        foreach (['broken', ['url' => 5], ['url' => 'https://x.test', 'issuedAt' => 'soon']] as $value) {
            $transport = (new FakeTransport())->queue(201, $this->link('a'))->queue(201, $this->link('b'));
            $store = new ArrayStore();
            $issuer = $this->issuer($transport, $store);
            $issuer->issue(self::SERVER, 'ip_1', 25565);
            $key = array_values(array_filter(array_keys($store->items), static fn (string $name): bool => str_contains($name, ':link:') && !str_ends_with($name, ':failed')))[0];
            $store->items[$key] = $value;

            self::assertSame('https://status.example.net/l/b', $issuer->issue(self::SERVER, 'ip_1', 25565));
            self::assertCount(2, $transport->requests);
        }
    }

    public function testRefusedLinkPostponesTheListRecheck(): void
    {
        $transport = (new FakeTransport())->queue(401, ['code' => 'guard.keyInvalid', 'message' => 'x']);
        $store = new ArrayStore();
        $directory = new IpDirectory(Fixtures::client($transport), $store, 'k1', fn (): int => $this->now);

        try {
            $this->issuer($transport, $store)->issue(self::SERVER, 'ip_1', 25565);
            self::fail('Expected an ApiException');
        } catch (ApiException $error) {
            self::assertTrue($error->isKeyProblem());
        }
        $this->now += KeyGate::RECHECK_SECONDS - 1;

        self::assertNull($directory->ips());
        self::assertCount(1, $transport->requests);
    }
}
