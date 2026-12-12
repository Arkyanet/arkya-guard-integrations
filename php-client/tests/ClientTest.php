<?php

declare(strict_types=1);

namespace Arkya\Guard\Tests;

use Arkya\Guard\ApiException;
use Arkya\Guard\Client;
use PHPUnit\Framework\TestCase;

final class ClientTest extends TestCase
{
    private const KEY = 'agk_s3cr3tK3yValue_0123456789abcdefghijklmno';

    private FakeTransport $transport;

    private array $sleeps;

    private Client $client;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
        $this->sleeps = [];
        $this->client = new Client(self::KEY, $this->transport, 'https://api.arkya.gg', function (int $seconds): void {
            $this->sleeps[] = $seconds;
        });
    }

    private function ipDto(string $id, string $ip): array
    {
        return [
            'id' => $id,
            'ip' => $ip,
            'name' => 'srv-' . $id,
            'label' => null,
            'formula' => 'STANDARD',
            'status' => 'ACTIVE',
            'ports' => [],
        ];
    }

    public function testSendsBearerKeyAndJsonAcceptOnEveryRequest(): void
    {
        $this->transport->queue(200, [$this->ipDto('ip_1', '177.177.255.176')]);

        $ips = $this->client->ips();

        $request = $this->transport->last();
        self::assertSame('GET', $request['method']);
        self::assertSame('https://api.arkya.gg/v1/guard/ips', $request['url']);
        self::assertSame('Bearer ' . self::KEY, $request['headers']['Authorization']);
        self::assertSame('application/json', $request['headers']['Accept']);
        self::assertNull($request['body']);
        self::assertArrayNotHasKey('Content-Type', $request['headers']);
        self::assertSame('177.177.255.176', $ips[0]['ip']);
    }

    public function testOrderIpSendsTheExactJsonBody(): void
    {
        $body = [
            'formula' => 'PRO',
            'tunnelId' => 'tun_1',
            'name' => 'srv-42.example.net',
            'label' => 'Client #42',
            'overage' => 'throttle',
            'ports' => [['from' => 25565, 'to' => 25565, 'proto' => 'tcp', 'profile' => 'minecraft-java']],
        ];
        $this->transport->queue(201, $this->ipDto('ip_9', '177.177.255.180'));

        $result = $this->client->orderIp($body);

        $request = $this->transport->last();
        self::assertSame('POST', $request['method']);
        self::assertSame('https://api.arkya.gg/v1/guard/ips', $request['url']);
        self::assertSame('application/json', $request['headers']['Content-Type']);
        self::assertSame(
            '{"formula":"PRO","tunnelId":"tun_1","name":"srv-42.example.net","label":"Client #42","overage":"throttle","ports":[{"from":25565,"to":25565,"proto":"tcp","profile":"minecraft-java"}]}',
            $request['body'],
        );
        self::assertSame('ip_9', $result['id']);
    }

    public function testScopeMissingBecomesApiExceptionWithStableCode(): void
    {
        $this->transport->queue(403, [
            'code' => 'guard.scopeMissing',
            'message' => 'This key lacks the required scopes.',
            'missing' => ['guard.ips:write'],
        ]);

        try {
            $this->client->orderIp(['formula' => 'STANDARD']);
            self::fail('ApiException expected');
        } catch (ApiException $error) {
            self::assertSame('guard.scopeMissing', $error->getErrorCode());
            self::assertSame(403, $error->getStatus());
            self::assertSame('This key lacks the required scopes.', $error->getMessage());
            self::assertNull($error->getRetryAfter());
            self::assertSame(['guard.ips:write'], $error->getDetails()['missing']);
        }
        self::assertCount(1, $this->transport->requests);
    }

    public function testRateLimitedIsRetriedOnceAfterRetryAfterThenSucceeds(): void
    {
        $this->transport
            ->queue(429, ['code' => 'guard.rateLimited', 'message' => 'Too many requests.'], ['Retry-After' => '1'])
            ->queue(200, ['open' => true, 'reason' => null]);

        $sales = $this->client->sales();

        self::assertTrue($sales['open']);
        self::assertSame([1], $this->sleeps);
        self::assertCount(2, $this->transport->requests);
        self::assertSame($this->transport->requests[0], $this->transport->requests[1]);
    }

    public function testRepeatedRateLimitThrowsAfterASingleRetry(): void
    {
        $this->transport
            ->queue(429, ['code' => 'guard.rateLimited', 'message' => 'Too many requests.'], ['retry-after' => '1'])
            ->queue(429, ['code' => 'guard.rateLimited', 'message' => 'Too many requests.'], ['retry-after' => '2']);

        try {
            $this->client->pause('ip_1');
            self::fail('ApiException expected');
        } catch (ApiException $error) {
            self::assertSame('guard.rateLimited', $error->getErrorCode());
            self::assertSame(429, $error->getStatus());
            self::assertSame(2, $error->getRetryAfter());
        }
        self::assertSame([1], $this->sleeps);
        self::assertCount(2, $this->transport->requests);
    }

    public function testRateLimitWithLongRetryAfterIsNotRetried(): void
    {
        $this->transport->queue(429, ['code' => 'guard.rateLimited', 'message' => 'Too many requests.'], ['Retry-After' => '30']);

        try {
            $this->client->ips();
            self::fail('ApiException expected');
        } catch (ApiException $error) {
            self::assertSame(30, $error->getRetryAfter());
        }
        self::assertSame([], $this->sleeps);
        self::assertCount(1, $this->transport->requests);
    }

    public function testRateLimitWithoutRetryAfterIsNotRetried(): void
    {
        $this->transport->queue(429, ['code' => 'guard.rateLimited', 'message' => 'Too many requests.']);

        $this->expectException(ApiException::class);
        try {
            $this->client->ips();
        } finally {
            self::assertCount(1, $this->transport->requests);
            self::assertSame([], $this->sleeps);
        }
    }

    public function testFindIpByAddressReturnsTheMatchingIp(): void
    {
        $this->transport->queue(200, [
            $this->ipDto('ip_1', '177.177.255.177'),
            $this->ipDto('ip_2', '177.177.255.176'),
        ]);

        $ip = $this->client->findIpByAddress('177.177.255.176');

        self::assertNotNull($ip);
        self::assertSame('ip_2', $ip['id']);
        self::assertSame('https://api.arkya.gg/v1/guard/ips', $this->transport->last()['url']);
    }

    public function testFindIpByAddressReturnsNullWhenTheAddressIsNotLeased(): void
    {
        $this->transport->queue(200, [$this->ipDto('ip_1', '177.177.255.177')]);

        self::assertNull($this->client->findIpByAddress('10.0.0.5'));
    }

    public function testFindIpByAddressAcceptsAnItemsEnvelope(): void
    {
        $this->transport->queue(200, ['items' => [$this->ipDto('ip_3', '177.177.255.178')]]);

        self::assertSame('ip_3', $this->client->findIpByAddress(' 177.177.255.178 ')['id']);
    }

    public function testApiKeyNeverAppearsInAnExceptionMessage(): void
    {
        $this->transport->queue(401, ['code' => 'guard.keyInvalid', 'message' => 'Invalid key ' . self::KEY . '.']);

        try {
            $this->client->ips();
            self::fail('ApiException expected');
        } catch (ApiException $error) {
            self::assertSame('guard.keyInvalid', $error->getErrorCode());
            self::assertTrue($error->isKeyProblem());
            self::assertStringNotContainsString(self::KEY, $error->getMessage());
            self::assertStringNotContainsString(self::KEY, (string) $error);
        }
    }

    public function testTransportFailureBecomesUnreachableWithoutLeakingTheKey(): void
    {
        $this->transport->queueThrowable(new \RuntimeException('Failed with Authorization: Bearer ' . self::KEY));

        try {
            $this->client->ips();
            self::fail('ApiException expected');
        } catch (ApiException $error) {
            self::assertSame('guard.unreachable', $error->getErrorCode());
            self::assertSame(0, $error->getStatus());
            self::assertStringNotContainsString(self::KEY, $error->getMessage());
            self::assertStringNotContainsString(self::KEY, (string) $error);
            self::assertNull($error->getPrevious());
        }
    }

    public function testApiKeyIsHiddenFromDumps(): void
    {
        self::assertStringNotContainsString(self::KEY, print_r($this->client, true));
        ob_start();
        var_dump($this->client);
        self::assertStringNotContainsString(self::KEY, (string) ob_get_clean());
    }

    public function testErrorWithoutGuardCodeKeepsTheStatus(): void
    {
        $this->transport->queue(502, '<html>Bad gateway</html>');

        try {
            $this->client->ip('ip_1');
            self::fail('ApiException expected');
        } catch (ApiException $error) {
            self::assertSame('guard.httpError', $error->getErrorCode());
            self::assertSame(502, $error->getStatus());
        }
    }

    public function testInvalidJsonOnSuccessIsAnInvalidResponse(): void
    {
        $this->transport->queue(200, 'not json');

        try {
            $this->client->ips();
            self::fail('ApiException expected');
        } catch (ApiException $error) {
            self::assertSame('guard.invalidResponse', $error->getErrorCode());
            self::assertSame(200, $error->getStatus());
        }
    }

    public function testReleaseSendsDeleteAndAcceptsAnEmptyBody(): void
    {
        $this->transport->queue(204);

        $this->client->release('ip_1');

        $request = $this->transport->last();
        self::assertSame('DELETE', $request['method']);
        self::assertSame('https://api.arkya.gg/v1/guard/ips/ip_1', $request['url']);
        self::assertNull($request['body']);
    }

    public function testMalformedIdIsAnInvalidRequestWithoutACall(): void
    {
        foreach (['../tunnels/a b', '', 'ip.1', str_repeat('a', 65)] as $id) {
            try {
                $this->client->ip($id);
                self::fail('ApiException expected for ' . $id);
            } catch (ApiException $error) {
                self::assertSame('guard.invalidRequest', $error->getErrorCode());
                self::assertSame(400, $error->getStatus());
            }
        }
        self::assertSame([], $this->transport->requests);
    }

    public function testUpdateIpWithoutFieldsIsRefusedWithoutACall(): void
    {
        try {
            $this->client->updateIp('ip_1', []);
            self::fail('InvalidArgumentException expected');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('Nothing to update', $error->getMessage());
        }
        self::assertSame([], $this->transport->requests);

        $this->transport->queue(200, $this->ipDto('ip_1', '177.177.255.176'));
        $this->client->updateIp('ip_1', ['label' => null, 'overage' => 'overage']);
        self::assertSame('PATCH', $this->transport->last()['method']);
        self::assertSame('{"label":null,"overage":"overage"}', $this->transport->last()['body']);
    }

    public function testSetOverageUsesItsOwnRoute(): void
    {
        $this->transport->queue(200, $this->ipDto('ip_1', '177.177.255.176'));

        $this->client->setOverage('ip_1', 'overage');

        self::assertSame(['PUT', 'https://api.arkya.gg/v1/guard/ips/ip_1/overage', '{"overage":"overage"}'], [$this->transport->last()['method'], $this->transport->last()['url'], $this->transport->last()['body']]);
    }

    public function testWaitlistPostsWithoutBodyAndAcceptsNoContent(): void
    {
        $this->transport->queue(204);

        $this->client->waitlist();

        self::assertSame(['POST', 'https://api.arkya.gg/v1/guard/waitlist', null], [$this->transport->last()['method'], $this->transport->last()['url'], $this->transport->last()['body']]);
    }

    public function testWireguardTunnelSendsANullRemoteIpByDefault(): void
    {
        $this->transport->queue(201, ['id' => 'tun_1'])->queue(201, ['id' => 'tun_2']);

        $this->client->createTunnel(['name' => 'edge', 'kind' => 'wireguard']);
        self::assertSame('{"name":"edge","kind":"wireguard","remoteIp":null}', $this->transport->last()['body']);

        $this->client->createTunnel(['name' => 'gre', 'kind' => 'gre', 'remoteIp' => '203.0.113.7', 'keyless' => true]);
        self::assertSame('{"name":"gre","kind":"gre","remoteIp":"203.0.113.7","keyless":true}', $this->transport->last()['body']);
    }

    public function testPortsFormulaAndTunnelAreReplacedWithPut(): void
    {
        $ports = [['from' => 30120, 'to' => 30120, 'proto' => 'both', 'profile' => 'fivem']];
        $this->transport->queue(200, [])->queue(200, [])->queue(200, []);

        $this->client->setPorts('ip_1', $ports);
        self::assertSame(['PUT', 'https://api.arkya.gg/v1/guard/ips/ip_1/ports'], [$this->transport->last()['method'], $this->transport->last()['url']]);
        self::assertSame('{"ports":[{"from":30120,"to":30120,"proto":"both","profile":"fivem"}]}', $this->transport->last()['body']);

        $this->client->setFormula('ip_1', 'PRO');
        self::assertSame(['PUT', 'https://api.arkya.gg/v1/guard/ips/ip_1/formula'], [$this->transport->last()['method'], $this->transport->last()['url']]);
        self::assertSame('{"formula":"PRO"}', $this->transport->last()['body']);

        $this->client->setTunnel('ip_1', 'tun_2');
        self::assertSame(['PUT', 'https://api.arkya.gg/v1/guard/ips/ip_1/tunnel'], [$this->transport->last()['method'], $this->transport->last()['url']]);
        self::assertSame('{"tunnelId":"tun_2"}', $this->transport->last()['body']);
    }

    public function testPortsCarryTheVersionWhenGiven(): void
    {
        $this->transport->queue(200, [])->queue(409, ['code' => 'guard.portsChanged', 'message' => 'The ports of this IP changed elsewhere: read them again and retry.']);

        $this->client->setPorts('ip_1', [], 4);
        self::assertSame('{"ports":[],"version":4}', $this->transport->last()['body']);

        try {
            $this->client->setPorts('ip_1', [], 4);
            self::fail('409 attendu');
        } catch (ApiException $e) {
            self::assertSame(ApiException::PORTS_CHANGED, $e->getErrorCode());
            self::assertSame(409, $e->getStatus());
        }
    }

    public function testPortsAlwaysEncodeAsAList(): void
    {
        $this->transport->queue(200, []);

        $this->client->setPorts('ip_1', [3 => ['from' => 1, 'to' => 1, 'proto' => 'udp', 'profile' => 'generic']]);

        self::assertSame('{"ports":[{"from":1,"to":1,"proto":"udp","profile":"generic"}]}', $this->transport->last()['body']);
    }

    public function testPauseAndResumePostWithoutBody(): void
    {
        $this->transport->queue(200, ['status' => 'PAUSED'])->queue(200, ['status' => 'ACTIVE']);

        self::assertSame('PAUSED', $this->client->pause('ip_1')['status']);
        self::assertSame(['POST', 'https://api.arkya.gg/v1/guard/ips/ip_1/pause', null], [$this->transport->last()['method'], $this->transport->last()['url'], $this->transport->last()['body']]);

        self::assertSame('ACTIVE', $this->client->resume('ip_1')['status']);
        self::assertSame('https://api.arkya.gg/v1/guard/ips/ip_1/resume', $this->transport->last()['url']);
    }

    public function testTunnelRoutes(): void
    {
        $this->transport
            ->queue(200, [['id' => 'tun_1']])
            ->queue(201, ['id' => 'tun_2'])
            ->queue(200, ['id' => 'tun_2'])
            ->queue(200, ['id' => 'tun_2'])
            ->queue(204);

        self::assertSame('tun_1', $this->client->tunnels()[0]['id']);
        self::assertSame('https://api.arkya.gg/v1/guard/tunnels', $this->transport->last()['url']);

        $this->client->createTunnel(['name' => 'edge', 'kind' => 'gre', 'remoteIp' => '203.0.113.7']);
        self::assertSame(['POST', '{"name":"edge","kind":"gre","remoteIp":"203.0.113.7"}'], [$this->transport->last()['method'], $this->transport->last()['body']]);

        $this->client->tunnel('tun_2');
        self::assertSame(['GET', 'https://api.arkya.gg/v1/guard/tunnels/tun_2'], [$this->transport->last()['method'], $this->transport->last()['url']]);

        $this->client->rotateTunnel('tun_2');
        self::assertSame(['POST', 'https://api.arkya.gg/v1/guard/tunnels/tun_2/rotate'], [$this->transport->last()['method'], $this->transport->last()['url']]);

        $this->client->deleteTunnel('tun_2');
        self::assertSame(['DELETE', 'https://api.arkya.gg/v1/guard/tunnels/tun_2'], [$this->transport->last()['method'], $this->transport->last()['url']]);
    }

    public function testTunnelConfigReturnsTheConfigurationText(): void
    {
        $this->transport->queue(200, ['router' => 'mikrotik', 'text' => "/interface gre add name=guard\n"]);

        $text = $this->client->tunnelConfig('tun_1', 'mikrotik');

        self::assertSame("/interface gre add name=guard\n", $text);
        self::assertSame('https://api.arkya.gg/v1/guard/tunnels/tun_1/config?router=mikrotik', $this->transport->last()['url']);
    }

    public function testTunnelConfigWithoutTextIsAnInvalidResponse(): void
    {
        $this->transport->queue(200, ['router' => 'linux']);

        $this->expectException(ApiException::class);
        $this->client->tunnelConfig('tun_1', 'linux');
    }

    public function testStatisticsRoutes(): void
    {
        $this->transport
            ->queue(200, ['available' => true, 'range' => '24h', 'series' => []])
            ->queue(200, ['items' => [['id' => 'atk_1']], 'nextCursor' => 'c1'])
            ->queue(200, ['items' => [], 'nextCursor' => null])
            ->queue(200, ['month' => '2026-11', 'bytes' => 1_500_000_000_000, 'includedBytes' => 3_000_000_000_000]);

        self::assertSame('24h', $this->client->stats('ip_1', '24h')['range']);
        self::assertSame('https://api.arkya.gg/v1/guard/ips/ip_1/stats?range=24h', $this->transport->last()['url']);

        $page = $this->client->attacks('ip_1');
        self::assertSame('atk_1', $page['items'][0]['id']);
        self::assertSame('https://api.arkya.gg/v1/guard/ips/ip_1/attacks', $this->transport->last()['url']);
        self::assertSame([], $this->client->attacks('ip_1', (string) $page['nextCursor'])['items']);
        self::assertSame('https://api.arkya.gg/v1/guard/ips/ip_1/attacks?cursor=c1', $this->transport->last()['url']);

        self::assertSame(1_500_000_000_000, $this->client->volume('ip_1')['bytes']);
        self::assertSame('https://api.arkya.gg/v1/guard/ips/ip_1/volume', $this->transport->last()['url']);
    }

    public function testLinkPostsIpPortAndTtl(): void
    {
        $this->transport->queue(201, ['url' => 'https://status.example.net/p/tok', 'expiresAt' => '2026-11-28T13:00:00.000Z']);
        $this->transport->queue(201, ['url' => 'https://status.example.net/p/tok2', 'expiresAt' => '2026-11-28T13:00:00.000Z']);

        $link = $this->client->link('ip_1', 25565, 3600);
        self::assertSame('https://status.example.net/p/tok', $link['url']);
        self::assertSame(['POST', 'https://api.arkya.gg/v1/guard/links'], [$this->transport->last()['method'], $this->transport->last()['url']]);
        self::assertSame('{"ipId":"ip_1","port":25565,"ttlSeconds":3600}', $this->transport->last()['body']);

        $this->client->link('ip_1', null, 300);
        self::assertSame('{"ipId":"ip_1","port":null,"ttlSeconds":300}', $this->transport->last()['body']);
    }

    public function testBaseUrlTrailingSlashIsIgnored(): void
    {
        $client = new Client(self::KEY, $this->transport, 'http://localhost:3001/', fn (int $s) => null);
        $this->transport->queue(200, ['open' => false, 'reason' => 'closed']);

        $client->sales();

        self::assertSame('http://localhost:3001/v1/guard/sales', $this->transport->last()['url']);
    }

    public function testDefaultsToTheCurlTransportAndProductionUrl(): void
    {
        $client = new Client(self::KEY);

        self::assertSame('https://api.arkya.gg', $client->baseUrl());
    }

    public function testEmptyKeyIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Client('  ', $this->transport);
    }
}
