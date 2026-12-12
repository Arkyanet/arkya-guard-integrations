<?php

declare(strict_types=1);

namespace Arkya\Guard\Tests;

use Arkya\Guard\ApiException;
use Arkya\Guard\Client;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ContractTest extends TestCase
{
    private const KEY = 'agk_AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';

    private const IDS = [
        'ip' => 'cmip00000000000000000000001',
        'tunnel' => 'cmtun0000000000000000000001',
        'freeTunnel' => 'cmtun0000000000000000000002',
    ];

    private static function contract(): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/fixtures/guard-v1-contract.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    public static function calls(): array
    {
        $cases = [];
        foreach (self::contract()['calls'] as $call) {
            $cases[$call['client'] . ' ' . $call['method'] . ' ' . $call['path']] = [$call];
        }

        return $cases;
    }

    public static function scopedCalls(): array
    {
        return array_filter(self::calls(), static fn (array $case): bool => $case[0]['scope'] !== null);
    }

    private static function fill(mixed $value): mixed
    {
        $json = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $filled = preg_replace_callback('/\{(ip|tunnel|freeTunnel)\}/', static fn (array $m): string => self::IDS[$m[1]], $json);

        return json_decode((string) $filled, true, 512, JSON_THROW_ON_ERROR);
    }

    private static function idIn(string $path): string
    {
        preg_match('/\{(ip|tunnel|freeTunnel)\}/', $path, $match);

        return self::IDS[$match[1] ?? 'ip'];
    }

    private static function responseFor(string $shape, array $shapes): mixed
    {
        if ($shape === 'empty') {
            return null;
        }
        if (str_ends_with($shape, '[]')) {
            return [self::responseFor(substr($shape, 0, -2), $shapes)];
        }
        if ($shape === 'tunnelConfig') {
            return ['router' => 'linux', 'text' => "[Interface]\n"];
        }
        $object = [];
        foreach ($shapes[$shape] as $key) {
            $object[$key] = $key === 'ip' ? '177.177.255.176' : 'value';
        }

        return $object;
    }

    private static function invoke(Client $client, array $call, mixed $body): mixed
    {
        $id = self::idIn($call['path']);
        parse_str((string) parse_url($call['path'], PHP_URL_QUERY), $query);

        return match ($call['client']) {
            'key' => $client->key(),
            'sales' => $client->sales(),
            'waitlist' => $client->waitlist(),
            'ips' => $client->ips(),
            'ip' => $client->ip($id),
            'volume' => $client->volume($id),
            'stats' => $client->stats($id, (string) $query['range']),
            'attacks' => $client->attacks($id),
            'orderIp' => $client->orderIp($body),
            'updateIp' => $client->updateIp($id, $body),
            'setPorts' => $client->setPorts($id, $body['ports'], $body['version'] ?? null),
            'setTunnel' => $client->setTunnel($id, $body['tunnelId']),
            'setFormula' => $client->setFormula($id, $body['formula']),
            'setOverage' => $client->setOverage($id, $body['overage']),
            'pause' => $client->pause($id),
            'resume' => $client->resume($id),
            'release' => $client->release($id),
            'tunnels' => $client->tunnels(),
            'tunnel' => $client->tunnel($id),
            'createTunnel' => $client->createTunnel($body),
            'tunnelConfig' => $client->tunnelConfig($id, (string) $query['router']),
            'rotateTunnel' => $client->rotateTunnel($id),
            'deleteTunnel' => $client->deleteTunnel($id),
            'link' => $client->link($body['ipId'], $body['port'], $body['ttlSeconds']),
        };
    }

    private function client(FakeTransport $transport): Client
    {
        return new Client(self::KEY, $transport, 'https://api.arkya.gg', static function (int $seconds): void {
        });
    }

    #[DataProvider('calls')]
    public function testEveryCallMatchesTheApiContract(array $call): void
    {
        $contract = self::contract();
        $transport = new FakeTransport();
        $response = self::responseFor($call['response'], $contract['shapes']);
        $transport->queue($call['status'], $response);
        $body = array_key_exists('body', $call) ? self::fill($call['body']) : null;

        $result = self::invoke($this->client($transport), $call, $body);

        $request = $transport->last();
        self::assertSame($call['method'], $request['method']);
        self::assertSame('https://api.arkya.gg' . $contract['basePath'] . self::fill($call['path']), $request['url']);
        self::assertSame('Bearer ' . self::KEY, $request['headers']['Authorization']);
        if ($body === null) {
            self::assertNull($request['body']);
        } else {
            self::assertSame($body, json_decode((string) $request['body'], true, 512, JSON_THROW_ON_ERROR));
        }
        match ($call['response']) {
            'empty' => self::assertNull($result),
            'tunnelConfig' => self::assertSame("[Interface]\n", $result),
            default => self::assertSame($response, $result),
        };
    }

    #[DataProvider('scopedCalls')]
    public function testMissingScopeIsReadFromTheErrorBody(array $call): void
    {
        $transport = new FakeTransport();
        $transport->queue(403, ['code' => 'guard.scopeMissing', 'message' => 'This API key lacks the scopes this route requires.', 'missing' => [$call['scope']]]);
        $body = array_key_exists('body', $call) ? self::fill($call['body']) : null;

        try {
            self::invoke($this->client($transport), $call, $body);
            self::fail('ApiException expected');
        } catch (ApiException $error) {
            self::assertSame('guard.scopeMissing', $error->getErrorCode());
            self::assertSame(403, $error->getStatus());
            self::assertSame([$call['scope']], $error->getDetails()['missing']);
        }
    }

    public function testEveryContractRouteHasAClientMethod(): void
    {
        $contract = self::contract();
        foreach (array_merge($contract['calls'], $contract['pending']) as $call) {
            self::assertTrue(method_exists(Client::class, $call['client']), $call['client']);
        }
        self::assertSame(['code', 'message'], $contract['error']['keys']);
        self::assertSame('/v1/guard/', $contract['basePath']);
    }
}
