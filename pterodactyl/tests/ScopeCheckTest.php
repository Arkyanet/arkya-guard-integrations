<?php

declare(strict_types=1);

namespace IpGuard\Tests;

use Arkya\Guard\ApiException;
use PHPUnit\Framework\TestCase;
use Pterodactyl\BlueprintFramework\Extensions\ipguard\Services\ScopeCheck;

final class ScopeCheckTest extends TestCase
{
    private const ALL = ['guard.ips:read', 'guard.ips:write', 'guard.tunnels:write', 'guard.whitelabel:read'];

    public function testScopesAreReadFromTheKeyAndIpsAreCounted(): void
    {
        $transport = (new FakeTransport())
            ->queue(200, ['id' => 'key_1', 'prefix' => 'agk_AAAAAAAA', 'scopes' => self::ALL])
            ->queue(200, [Fixtures::ip('ip_1', '177.177.255.176'), Fixtures::ip('ip_2', '177.177.255.177')]);

        self::assertSame(['ips' => 2, 'missing' => []], ScopeCheck::run(Fixtures::client($transport)));
        self::assertSame(['GET', 'GET'], array_column($transport->requests, 'method'));
        self::assertStringEndsWith('/v1/guard/key', $transport->requests[0]['url']);
        self::assertStringEndsWith('/v1/guard/ips', $transport->requests[1]['url']);
    }

    public function testMissingScopesAreListedWithoutAnyWrite(): void
    {
        $transport = (new FakeTransport())
            ->queue(200, ['id' => 'key_1', 'prefix' => 'agk_AAAAAAAA', 'scopes' => ['guard.ips:read']])
            ->queue(200, []);

        self::assertSame(['ips' => 0, 'missing' => ['guard.ips:write', 'guard.whitelabel:read']], ScopeCheck::run(Fixtures::client($transport)));
        self::assertSame(['GET', 'GET'], array_column($transport->requests, 'method'));
    }

    public function testWithoutReadScopeTheIpsAreNotListed(): void
    {
        $transport = (new FakeTransport())
            ->queue(200, ['id' => 'key_1', 'prefix' => 'agk_AAAAAAAA', 'scopes' => ['guard.ips:write', 'guard.whitelabel:read']]);

        self::assertSame(['ips' => 0, 'missing' => ['guard.ips:read']], ScopeCheck::run(Fixtures::client($transport)));
        self::assertCount(1, $transport->requests);
    }

    public function testRefusedKeyStopsAtTheFirstCall(): void
    {
        $transport = (new FakeTransport())->queue(401, ['code' => 'guard.keyInvalid', 'message' => 'x']);

        try {
            ScopeCheck::run(Fixtures::client($transport));
            self::fail('Expected an ApiException');
        } catch (ApiException $error) {
            self::assertTrue($error->isKeyProblem());
        }
        self::assertCount(1, $transport->requests);
    }

    public function testUnreachableApiIsPassedOn(): void
    {
        $transport = (new FakeTransport())->queue(503, ['code' => 'guard.unavailable', 'message' => 'x']);

        $this->expectException(ApiException::class);
        ScopeCheck::run(Fixtures::client($transport));
    }
}
