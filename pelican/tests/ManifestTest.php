<?php

declare(strict_types=1);

namespace ProtectedIps\Pelican\Tests;

use PHPUnit\Framework\TestCase;

final class ManifestTest extends TestCase
{
    private static function manifest(): array
    {
        return json_decode((string) file_get_contents(dirname(__DIR__) . '/plugin.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    private static function compatible(string $constraint, string $panel): bool
    {
        if (!str_starts_with($constraint, '^')) {
            return version_compare($panel, $constraint, '=');
        }
        $parts = explode('.', ltrim($constraint, '^'));
        $minimum = implode('.', array_pad($parts, 3, '0'));
        $upper = match (true) {
            $parts[0] !== '0' || !isset($parts[1]) => ((int) $parts[0] + 1) . '.0.0',
            $parts[1] !== '0' || !isset($parts[2]) => '0.' . ((int) $parts[1] + 1) . '.0',
            default => '0.0.' . ((int) $parts[2] + 1),
        };

        return version_compare($panel, $minimum, '>=') && version_compare($panel, $upper, '<');
    }

    public function testRequiredFieldsArePresent(): void
    {
        $manifest = self::manifest();

        self::assertSame('arkya-guard', $manifest['id']);
        self::assertMatchesRegularExpression('/^[a-z0-9][a-z0-9._-]*$/', $manifest['id']);
        self::assertNotSame('', $manifest['name']);
        self::assertNotSame('', $manifest['author']);
        self::assertSame('plugin', $manifest['category']);
        self::assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', $manifest['version']);
        self::assertSame(1, $manifest['api_version']);
        self::assertSame(['admin', 'server'], $manifest['panels']);
        self::assertArrayNotHasKey('meta', $manifest);
        self::assertArrayNotHasKey('composer_packages', $manifest);
    }

    public function testMainClassFileMatchesNamespaceAndClass(): void
    {
        $manifest = self::manifest();
        $source = (string) file_get_contents(dirname(__DIR__) . '/src/' . $manifest['class'] . '.php');

        self::assertStringContainsString('namespace ' . $manifest['namespace'] . ';', $source);
        self::assertStringContainsString('class ' . $manifest['class'] . ' implements Plugin', $source);
        self::assertStringContainsString("return '" . $manifest['id'] . "';", $source);
    }

    public function testPanelVersionTargetsPelicanOne(): void
    {
        $constraint = self::manifest()['panel_version'];

        self::assertStringStartsWith('^1.0', $constraint);
        foreach (['1.0.0-rc.4', '1.0.0', '1.0.3', '1.4.0'] as $panel) {
            self::assertTrue(self::compatible($constraint, $panel), $panel);
        }
        foreach (['1.0.0-rc.3', '1.0.0-beta38', '0.9.0', '2.0.0'] as $panel) {
            self::assertFalse(self::compatible($constraint, $panel), $panel);
        }
    }
}
