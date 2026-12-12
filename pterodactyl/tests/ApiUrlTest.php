<?php

declare(strict_types=1);

namespace IpGuard\Tests;

use PHPUnit\Framework\TestCase;
use Pterodactyl\BlueprintFramework\Extensions\ipguard\Services\ApiUrl;

final class ApiUrlTest extends TestCase
{
    public function testMissingOrInvalidValuesFallBackToProduction(): void
    {
        foreach ([null, false, '', 'ftp://api.example.net', 'http://collecte.example', 'https://a.example/path', 'https://user@host.example'] as $value) {
            self::assertSame('https://api.arkya.gg', ApiUrl::resolve($value), var_export($value, true));
        }
    }

    public function testEnvironmentValuesAreAccepted(): void
    {
        self::assertSame('https://api.staging.example', ApiUrl::resolve(' https://api.staging.example/ '));
        self::assertSame('http://127.0.0.1:9911', ApiUrl::resolve('http://127.0.0.1:9911'));
        self::assertSame('http://localhost', ApiUrl::resolve('http://localhost'));
    }

    public function testTheApiUrlNeverComesFromThePanelDatabase(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../app/Services/Gateway.php');

        self::assertStringNotContainsString('apiUrl', $source);
        self::assertSame(1, substr_count($source, 'dbGet('));
        self::assertStringContainsString('dbGet(self::TABLE, self::KEY_RECORD)', $source);
        self::assertStringContainsString('ApiUrl::resolve(env(self::URL_VARIABLE))', $source);
    }
}
