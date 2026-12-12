<?php

declare(strict_types=1);

namespace IpGuard\Tests;

use Arkya\Guard\ApiException;
use PHPUnit\Framework\TestCase;
use Pterodactyl\BlueprintFramework\Extensions\ipguard\Services\NoWait;

final class NoWaitTest extends TestCase
{
    public function testRateLimitIsRaisedInsteadOfWaited(): void
    {
        $transport = (new FakeTransport())
            ->queue(429, ['code' => 'guard.rateLimited', 'message' => 'slow down'], ['Retry-After' => '3'])
            ->queue(200, []);
        $client = Fixtures::client($transport, NoWait::sleeper());
        $started = microtime(true);

        try {
            $client->ips();
            self::fail('no exception');
        } catch (ApiException $error) {
            self::assertSame(429, $error->getStatus());
            self::assertSame(3, $error->getRetryAfter());
        }
        self::assertLessThan(1.0, microtime(true) - $started);
        self::assertCount(1, $transport->requests);
    }
}
