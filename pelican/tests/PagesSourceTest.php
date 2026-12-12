<?php

declare(strict_types=1);

namespace ProtectedIps\Pelican\Tests;

use PHPUnit\Framework\TestCase;

final class PagesSourceTest extends TestCase
{
    private static function source(string $path): string
    {
        return (string) file_get_contents(dirname(__DIR__) . '/src/' . $path);
    }

    public function testProtectionPageIsBlockedLikeOtherServerPages(): void
    {
        $source = self::source('Filament/Server/Pages/Protection.php');

        self::assertStringContainsString('use App\Traits\Filament\BlockAccessInConflict;', $source);
        self::assertMatchesRegularExpression('/use BlockAccessInConflict \{\s*canAccess as protected canAccessOutsideConflict;\s*\}/', $source);
        self::assertStringContainsString('static::canAccessOutsideConflict()', $source);
        self::assertStringNotContainsString('parent::canAccess()', $source);
    }

    public function testRenderingPathsNeverWaitForTheRateLimit(): void
    {
        $guard = self::source('Support/Guard.php');

        self::assertStringContainsString('NoWait::sleeper()', $guard);
    }

    public function testAdminWritesGoThroughTheLockedWriter(): void
    {
        $page = self::source('Filament/Admin/Pages/GuardSettings.php');

        self::assertStringContainsString('->profileWriter()', $page);
        self::assertStringNotContainsString('->setPorts(', $page);
        self::assertStringContainsString('ScopeCheck::run(', $page);
    }
}
