<?php

declare(strict_types=1);

namespace Arkya\Guard\Tests;

use Arkya\Guard\Client;
use Arkya\Guard\CurlTransport;
use PHPUnit\Framework\TestCase;

final class CurlTransportTest extends TestCase
{
    private static mixed $server = null;

    private static string $base;

    public static function setUpBeforeClass(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        self::$base = 'http://127.0.0.1:' . $port;
        self::$server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, __DIR__ . '/server/echo.php'],
            [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
            $pipes,
        );
        for ($attempt = 0; $attempt < 100; $attempt++) {
            $probe = @fsockopen('127.0.0.1', $port);
            if ($probe !== false) {
                fclose($probe);
                return;
            }
            usleep(50_000);
        }
        self::fail('Test server did not start');
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
    }

    public function testSendsMethodHeadersBodyAndUserAgent(): void
    {
        $response = (new CurlTransport())->send(
            'POST',
            self::$base . '/v1/guard/ips?x=1',
            ['Authorization' => 'Bearer agk_test', 'Content-Type' => 'application/json', 'Accept' => 'application/json'],
            '{"a":1}',
        );

        self::assertSame(200, $response['status']);
        self::assertSame('application/json', $response['headers']['content-type']);
        self::assertSame('1', $response['headers']['retry-after']);
        $echo = json_decode($response['body'], true);
        self::assertSame('POST', $echo['method']);
        self::assertSame('/v1/guard/ips?x=1', $echo['uri']);
        self::assertSame('Bearer agk_test', $echo['headers']['authorization']);
        self::assertSame('application/json', $echo['headers']['content-type']);
        self::assertSame('arkya-guard-php/' . Client::VERSION, $echo['headers']['user-agent']);
        self::assertSame('{"a":1}', $echo['body']);
    }

    public function testSupportsPutPatchAndDelete(): void
    {
        foreach (['PUT', 'PATCH', 'DELETE'] as $method) {
            $response = (new CurlTransport())->send($method, self::$base . '/x', [], $method === 'DELETE' ? null : '{}');
            self::assertSame($method, json_decode($response['body'], true)['method']);
        }
    }

    public function testReturnsErrorStatusesAndEmptyBodies(): void
    {
        self::assertSame(429, (new CurlTransport())->send('GET', self::$base . '/limited', [], null)['status']);

        $empty = (new CurlTransport())->send('DELETE', self::$base . '/empty', [], null);
        self::assertSame(204, $empty['status']);
        self::assertSame('', $empty['body']);
    }

    public function testTimesOut(): void
    {
        $this->expectException(\RuntimeException::class);
        (new CurlTransport(1))->send('GET', self::$base . '/slow', [], null);
    }

    public function testConnectionFailureThrows(): void
    {
        $this->expectException(\RuntimeException::class);
        (new CurlTransport())->send('GET', 'http://127.0.0.1:1/', [], null);
    }

    public function testClientEndToEndOverCurl(): void
    {
        $client = new Client('agk_e2e', new CurlTransport(), self::$base);

        $echo = $client->orderIp(['formula' => 'STANDARD']);

        self::assertSame('/v1/guard/ips', $echo['uri']);
        self::assertSame('Bearer agk_e2e', $echo['headers']['authorization']);
        self::assertSame('{"formula":"STANDARD"}', $echo['body']);
    }
}
