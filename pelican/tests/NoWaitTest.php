<?php

declare(strict_types=1);

namespace ProtectedIps\Pelican\Tests;

use Arkya\Guard\ApiException;
use Arkya\Guard\Client;
use PHPUnit\Framework\TestCase;
use ProtectedIps\Pelican\Services\NoWait;

final class NoWaitTest extends TestCase
{
    public function testRateLimitFailsAtOnceWithoutWaitingOrRetrying(): void
    {
        $transport = (new FakeTransport())->queue(429, ['code' => 'guard.rateLimited', 'message' => 'slow down'], ['Retry-After' => '4']);
        $client = new Client(Fixtures::KEY, $transport, 'https://api.example.test', NoWait::sleeper());
        $started = microtime(true);

        try {
            $client->ips();
            self::fail('Expected an ApiException');
        } catch (ApiException $error) {
            self::assertSame('guard.rateLimited', $error->getErrorCode());
            self::assertSame(429, $error->getStatus());
            self::assertSame(4, $error->getRetryAfter());
        }
        self::assertCount(1, $transport->requests);
        self::assertLessThan(1.0, microtime(true) - $started);
    }
}
