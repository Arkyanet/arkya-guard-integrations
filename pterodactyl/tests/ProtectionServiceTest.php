<?php

declare(strict_types=1);

namespace IpGuard\Tests;

use PHPUnit\Framework\TestCase;
use Pterodactyl\BlueprintFramework\Extensions\ipguard\Services\AllocationMatcher;
use Pterodactyl\BlueprintFramework\Extensions\ipguard\Services\IpDirectory;
use Pterodactyl\BlueprintFramework\Extensions\ipguard\Services\LinkIssuer;
use Pterodactyl\BlueprintFramework\Extensions\ipguard\Services\NoWait;
use Pterodactyl\BlueprintFramework\Extensions\ipguard\Services\ProtectionService;
use Pterodactyl\BlueprintFramework\Extensions\ipguard\Services\Texts;

final class ProtectionServiceTest extends TestCase
{
    private const DECLARED = [
        ['from' => 25575, 'to' => 25575, 'proto' => 'tcp', 'profile' => 'fivem'],
        ['from' => 27000, 'to' => 27010, 'proto' => 'udp', 'profile' => 'generic'],
    ];

    private ArrayStore $store;

    protected function setUp(): void
    {
        $this->store = new ArrayStore();
    }

    private function service(FakeTransport $transport, string $language = 'fr', ?\Closure $report = null): ProtectionService
    {
        $client = Fixtures::client($transport, NoWait::sleeper());

        return new ProtectionService(
            new IpDirectory($client, $this->store, 'scope', $this->store->clock()),
            new LinkIssuer($client, $this->store, 'scope', $this->store->clock()),
            new AllocationMatcher(),
            Texts::for($language),
            $report,
        );
    }

    private function link(string $suffix): array
    {
        return ['url' => 'https://protection.example.net/l/' . $suffix, 'expiresAt' => '2027-01-15T12:00:00.000Z'];
    }

    public function testOnlyDeclaredPortsCountAndTheFirstOneIsFramed(): void
    {
        $transport = (new FakeTransport())
            ->queue(200, [Fixtures::ip('ip_1', '177.177.255.176', self::DECLARED)])
            ->queue(201, $this->link('a'));

        $page = $this->service($transport)->page('uuid-1', [
            Fixtures::allocation(1, '177.177.255.176', 25565),
            Fixtures::allocation(2, '177.177.255.176', 25575),
            Fixtures::allocation(3, '177.177.255.176', 27005),
            Fixtures::allocation(4, '10.0.0.5', 8080),
        ]);

        self::assertSame('ok', $page['state']);
        self::assertSame('Protection', $page['title']);
        self::assertSame([
            ['id' => 2, 'address' => '177.177.255.176:25575'],
            ['id' => 3, 'address' => '177.177.255.176:27005'],
        ], $page['targets']);
        self::assertSame(2, $page['selected']);
        self::assertSame('https://protection.example.net/l/a', $page['url']);
        self::assertSame(['GET ips', 'POST links'], $transport->paths());
        self::assertSame(['ipId' => 'ip_1', 'port' => 25575, 'ttlSeconds' => 3600], $transport->requests[1]['body']);
    }

    public function testSelectedAllocationIsFramedWhenDeclared(): void
    {
        $transport = (new FakeTransport())
            ->queue(200, [Fixtures::ip('ip_1', '177.177.255.176', self::DECLARED)])
            ->queue(201, $this->link('b'));
        $allocations = [Fixtures::allocation(2, '177.177.255.176', 25575), Fixtures::allocation(3, '177.177.255.176', 27005)];

        $page = $this->service($transport)->page('uuid-1', $allocations, 3);

        self::assertSame(3, $page['selected']);
        self::assertSame(27005, $transport->requests[1]['body']['port']);
    }

    public function testUndeclaredSelectionFallsBackToTheFirstDeclaredPort(): void
    {
        $transport = (new FakeTransport())
            ->queue(200, [Fixtures::ip('ip_1', '177.177.255.176', self::DECLARED)])
            ->queue(201, $this->link('c'));

        $page = $this->service($transport)->page('uuid-1', [
            Fixtures::allocation(1, '177.177.255.176', 25565),
            Fixtures::allocation(2, '177.177.255.176', 25575),
        ], 1);

        self::assertSame(2, $page['selected']);
    }

    public function testApiErrorGivesTheUnavailableMessageWithoutDetailAndIsCached(): void
    {
        $reported = [];
        $transport = (new FakeTransport())
            ->queue(200, [Fixtures::ip('ip_1', '177.177.255.176', self::DECLARED)])
            ->queue(403, ['code' => 'guard.scopeMissing', 'message' => 'Missing scope guard.whitelabel:read', 'missing' => ['guard.whitelabel:read']]);
        $service = $this->service($transport, 'fr', function (\Throwable $error) use (&$reported): void {
            $reported[] = $error;
        });
        $allocations = [Fixtures::allocation(2, '177.177.255.176', 25575)];

        $page = $service->page('uuid-1', $allocations);
        $again = $service->page('uuid-1', $allocations);

        self::assertSame('unavailable', $page['state']);
        self::assertSame('Protection indisponible pour le moment', $page['message']);
        self::assertNull($page['url']);
        $encoded = json_encode($page);
        self::assertStringNotContainsString('scope', $encoded);
        self::assertStringNotContainsString('guard.', $encoded);
        self::assertSame('unavailable', $again['state']);
        self::assertCount(2, $transport->requests);
        self::assertCount(2, $reported);
    }

    public function testRateLimitDoesNotWaitAndGivesUnavailableInEnglish(): void
    {
        $transport = (new FakeTransport())
            ->queue(200, [Fixtures::ip('ip_1', '177.177.255.176', self::DECLARED)])
            ->queue(429, ['code' => 'guard.rateLimited', 'message' => 'slow'], ['Retry-After' => '5']);
        $started = microtime(true);

        $page = $this->service($transport, 'en')->page('uuid-1', [Fixtures::allocation(2, '177.177.255.176', 25575)]);

        self::assertSame('unavailable', $page['state']);
        self::assertSame('Protection unavailable for now', $page['message']);
        self::assertLessThan(1.0, microtime(true) - $started);
        self::assertCount(2, $transport->requests);
    }

    public function testServerWithoutDeclaredPortHasNoTabAndNoLinkRequest(): void
    {
        $transport = (new FakeTransport())->queue(200, [Fixtures::ip('ip_1', '177.177.255.176', self::DECLARED)]);
        $service = $this->service($transport);
        $allocations = [Fixtures::allocation(1, '177.177.255.176', 25565), Fixtures::allocation(4, '10.0.0.5', 25575)];

        self::assertFalse($service->status($allocations)['visible']);
        self::assertSame('none', $service->page('uuid-1', $allocations)['state']);
        self::assertSame(['GET ips'], $transport->paths());
    }

    public function testStatusIsVisibleWithADeclaredPortAndNeverIssuesALink(): void
    {
        $transport = (new FakeTransport())->queue(200, [Fixtures::ip('ip_1', '177.177.255.176', self::DECLARED)]);

        self::assertSame(
            ['visible' => true, 'label' => 'Protection'],
            $this->service($transport)->status([Fixtures::allocation(3, '10.0.0.5', 27001, '177.177.255.176')]),
        );
        self::assertSame(['GET ips'], $transport->paths());
    }

    public function testRefusedKeyHidesTheTabAndStopsCalling(): void
    {
        $transport = (new FakeTransport())->queue(401, ['code' => 'guard.keyInvalid', 'message' => 'no']);
        $service = $this->service($transport);
        $allocations = [Fixtures::allocation(2, '177.177.255.176', 25575)];

        self::assertFalse($service->status($allocations)['visible']);
        for ($i = 0; $i < 7; $i++) {
            $this->store->now += 120;
            self::assertFalse($service->status($allocations)['visible']);
            self::assertSame('none', $service->page('uuid-1', $allocations)['state']);
        }
        self::assertCount(1, $transport->requests);
    }

    public function testNotConfiguredExtensionShowsNothingAndCallsNothing(): void
    {
        $service = new ProtectionService(null, null, new AllocationMatcher(), Texts::for('fr'));

        self::assertSame('none', $service->page('uuid-1', [Fixtures::allocation(1, '177.177.255.176', 25565)])['state']);
        self::assertFalse($service->status([Fixtures::allocation(1, '177.177.255.176', 25565)])['visible']);
    }

    public function testSameAddressAndPortIsListedOnce(): void
    {
        $transport = (new FakeTransport())
            ->queue(200, [Fixtures::ip('ip_1', '177.177.255.176', self::DECLARED)])
            ->queue(201, $this->link('a'));

        $page = $this->service($transport)->page('uuid-1', [
            Fixtures::allocation(2, '177.177.255.176', 25575),
            Fixtures::allocation(5, '10.0.0.5', 25575, '177.177.255.176'),
        ]);

        self::assertSame([['id' => 2, 'address' => '177.177.255.176:25575']], $page['targets']);
    }
}
