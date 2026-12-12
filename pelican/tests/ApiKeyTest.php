<?php

declare(strict_types=1);

namespace ProtectedIps\Pelican\Tests;

use ProtectedIps\Pelican\Services\ApiKey;
use PHPUnit\Framework\TestCase;

final class ApiKeyTest extends TestCase
{
    public function testNormaliseTrimsAndKeepsAnAgkKey(): void
    {
        self::assertSame('agk_live_abcdef123456', ApiKey::normalise("  agk_live_abcdef123456\n"));
    }

    public function testOtherKeysAreRefused(): void
    {
        foreach (['', 'ark_abcdef123456', 'agk_', 'agk_ abc', 'Bearer agk_abc'] as $value) {
            try {
                ApiKey::normalise($value);
                self::fail('Accepted ' . $value);
            } catch (\InvalidArgumentException $error) {
                self::assertStringNotContainsString('agk_abc', $error->getMessage());
            }
        }
    }

    public function testMaskShowsOnlyThePrefixAndTheLastCharacters(): void
    {
        self::assertSame('agk_…3456', ApiKey::mask('agk_live_abcdef123456'));
        self::assertSame('agk_…', ApiKey::mask('agk_12'));
    }

    public function testFingerprintIsStableAndDoesNotContainTheKey(): void
    {
        $fingerprint = ApiKey::fingerprint('agk_live_abcdef123456');

        self::assertSame($fingerprint, ApiKey::fingerprint('agk_live_abcdef123456'));
        self::assertNotSame($fingerprint, ApiKey::fingerprint('agk_live_abcdef123457'));
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $fingerprint);
    }
}
