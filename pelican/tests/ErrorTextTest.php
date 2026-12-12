<?php

declare(strict_types=1);

namespace ProtectedIps\Pelican\Tests;

use Arkya\Guard\ApiException;
use ProtectedIps\Pelican\Services\ErrorText;
use PHPUnit\Framework\TestCase;

final class ErrorTextTest extends TestCase
{
    public function testKnownCodesHaveTheirOwnText(): void
    {
        self::assertSame(['errors.key', []], ErrorText::for(new ApiException('guard.keyInvalid', 'x', 401)));
        self::assertSame(['errors.key', []], ErrorText::for(new ApiException('guard.keyRequired', 'x', 401)));
        self::assertSame(['errors.unreachable', []], ErrorText::for(new ApiException('guard.unreachable', 'x', 0)));
        self::assertSame(['errors.rate', []], ErrorText::for(new ApiException('guard.rateLimited', 'x', 429, 30)));
        self::assertSame(['errors.ports', []], ErrorText::for(new ApiException('guard.portsTooMany', 'x', 400)));
        self::assertSame(['errors.ports', []], ErrorText::for(new ApiException('guard.portsOverlap', 'x', 400)));
    }

    public function testMissingScopesAreListed(): void
    {
        $error = new ApiException('guard.scopeMissing', 'x', 403, null, ['missing' => ['guard.ips:write', 'guard.whitelabel:read']]);

        self::assertSame(['errors.scope', ['scopes' => 'guard.ips:write, guard.whitelabel:read']], ErrorText::for($error));
    }

    public function testOtherCodesGiveTheCodeOnly(): void
    {
        $error = new ApiException('guard.hostingSuspended', 'Account suspended for 203.0.113.9', 403);

        self::assertSame(['errors.generic', ['code' => 'guard.hostingSuspended']], ErrorText::for($error));
    }
}
