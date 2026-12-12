<?php

declare(strict_types=1);

namespace IpGuard\Tests;

use Arkya\Guard\ApiException;
use PHPUnit\Framework\TestCase;
use Pterodactyl\BlueprintFramework\Extensions\ipguard\Services\LinkIssuer;

final class LinkIssuerTest extends TestCase
{
    private function link(string $suffix): array
    {
        return ['url' => 'https://protection.example.net/l/' . $suffix, 'expiresAt' => '2027-01-15T12:00:00.000Z'];
    }

    private function issuer(FakeTransport $transport, ArrayStore $store): LinkIssuer
    {
        return new LinkIssuer(Fixtures::client($transport), $store, 'scope', $store->clock());
    }

    public function testAsksForAOneHourLinkOnTheAllocationPort(): void
    {
        $store = new ArrayStore();
        $transport = (new FakeTransport())->queue(201, $this->link('a'));

        self::assertSame('https://protection.example.net/l/a', $this->issuer($transport, $store)->issue('uuid-1', 'ip_1', 25565));
        self::assertSame(['POST links'], $transport->paths());
        self::assertSame(['ipId' => 'ip_1', 'port' => 25565, 'ttlSeconds' => 3600], $transport->requests[0]['body']);
    }

    public function testLinkIsReusedBeforeFiftyMinutesAndRenewedAfter(): void
    {
        $store = new ArrayStore();
        $transport = (new FakeTransport())->queue(201, $this->link('a'))->queue(201, $this->link('b'));
        $issuer = $this->issuer($transport, $store);

        $first = $issuer->issue('uuid-1', 'ip_1', 25565);
        $store->now += 49 * 60 + 59;
        $second = $issuer->issue('uuid-1', 'ip_1', 25565);
        $store->now += 1;
        $third = $issuer->issue('uuid-1', 'ip_1', 25565);

        self::assertSame('https://protection.example.net/l/a', $first);
        self::assertSame($first, $second);
        self::assertSame('https://protection.example.net/l/b', $third);
        self::assertCount(2, $transport->requests);
    }

    public function testCacheIsPerServerIpAndPort(): void
    {
        $store = new ArrayStore();
        $transport = (new FakeTransport())
            ->queue(201, $this->link('a'))
            ->queue(201, $this->link('b'))
            ->queue(201, $this->link('c'))
            ->queue(201, $this->link('d'));
        $issuer = $this->issuer($transport, $store);

        $issuer->issue('uuid-1', 'ip_1', 25565);
        $issuer->issue('uuid-2', 'ip_1', 25565);
        $issuer->issue('uuid-1', 'ip_2', 25565);
        $issuer->issue('uuid-1', 'ip_1', 25566);
        $issuer->issue('uuid-1', 'ip_1', 25565);

        self::assertCount(4, $transport->requests);
    }

    public function testFailureIsCachedForThreeMinutes(): void
    {
        $store = new ArrayStore();
        $transport = (new FakeTransport())
            ->queue(409, ['code' => 'guard.portNotDeclared', 'message' => 'Port not declared'])
            ->queue(201, $this->link('b'));
        $issuer = $this->issuer($transport, $store);

        foreach ([0, 60, 119] as $step) {
            $store->now += $step;
            try {
                $issuer->issue('uuid-1', 'ip_1', 25565);
                self::fail('no failure');
            } catch (ApiException $error) {
                self::assertSame('guard.portNotDeclared', $error->getErrorCode());
                self::assertSame(409, $error->getStatus());
            }
        }
        self::assertCount(1, $transport->requests);
        $store->now += 1;
        self::assertSame('https://protection.example.net/l/b', $issuer->issue('uuid-1', 'ip_1', 25565));
    }

    public function testRefusedKeyStopsAllLinkRequests(): void
    {
        $store = new ArrayStore();
        $transport = (new FakeTransport())->queue(401, ['code' => 'guard.keyInvalid', 'message' => 'no']);
        $issuer = $this->issuer($transport, $store);

        for ($i = 0; $i < 3; $i++) {
            try {
                $issuer->issue('uuid-' . $i, 'ip_1', 25565);
                self::fail('no failure');
            } catch (ApiException $error) {
                self::assertTrue($error->isKeyProblem());
            }
            $store->now += 600;
        }
        self::assertCount(1, $transport->requests);
    }

    public function testLinkThatIsNotHttpsIsRefused(): void
    {
        $store = new ArrayStore();
        $transport = (new FakeTransport())->queue(201, ['url' => 'javascript:alert(1)', 'expiresAt' => null]);

        $this->expectException(ApiException::class);

        $this->issuer($transport, $store)->issue('uuid-1', 'ip_1', 25565);
    }

    public function testPurgeAsksForNewLinks(): void
    {
        $store = new ArrayStore();
        $transport = (new FakeTransport())->queue(201, $this->link('a'))->queue(201, $this->link('b'));
        $issuer = $this->issuer($transport, $store);

        $issuer->issue('uuid-1', 'ip_1', 25565);
        $issuer->purge();

        self::assertSame('https://protection.example.net/l/b', $issuer->issue('uuid-1', 'ip_1', 25565));
    }
}
