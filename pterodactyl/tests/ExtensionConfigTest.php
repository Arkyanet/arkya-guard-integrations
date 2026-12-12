<?php

declare(strict_types=1);

namespace IpGuard\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

final class ExtensionConfigTest extends TestCase
{
    private const ROOT = __DIR__ . '/..';

    private static function conf(): array
    {
        return Yaml::parseFile(self::ROOT . '/conf.yml');
    }

    private static function components(): array
    {
        return Yaml::parseFile(self::ROOT . '/' . self::conf()['dashboard']['components'] . '/Components.yml');
    }

    public function testInfoBlockIsValidForBlueprint(): void
    {
        $info = self::conf()['info'];

        self::assertSame('ipguard', $info['identifier']);
        self::assertMatchesRegularExpression('/^[a-z]+$/', $info['identifier']);
        self::assertSame('beta-2026-08', $info['target']);
        foreach (['name', 'description', 'version', 'author'] as $key) {
            self::assertNotSame('', trim((string) ($info[$key] ?? '')), $key);
        }
        self::assertContains('ignorePlaceholders', array_map('trim', explode(',', (string) $info['flags'])));
    }

    public function testEveryBoundPathExists(): void
    {
        $conf = self::conf();
        $files = [$conf['admin']['view'], $conf['admin']['controller'], $conf['requests']['routers']['client']];
        $directories = [$conf['dashboard']['components'], $conf['data']['directory'], $conf['requests']['app']];

        foreach ($files as $file) {
            self::assertFileExists(self::ROOT . '/' . $file);
        }
        foreach ($directories as $directory) {
            self::assertStringEndsNotWith('/', $directory);
            self::assertDirectoryExists(self::ROOT . '/' . $directory);
        }
        self::assertSame('private', $conf['data']['directory']);
        self::assertFileExists(self::ROOT . '/private/lib/autoload.php');
        foreach ([$conf['info']['icon'] ?? ''] as $icon) {
            if ($icon !== '') {
                self::assertFileExists(self::ROOT . '/' . $icon);
            }
        }
    }

    public function testServerRouteIsUnlistedAndTheTabComesFromTheNavigationItem(): void
    {
        $components = self::components();
        $routes = $components['Navigation']['Routes'];
        $directory = self::ROOT . '/' . self::conf()['dashboard']['components'];

        self::assertCount(1, $routes);
        self::assertSame('server', $routes[0]['Type']);
        self::assertSame('', $routes[0]['Name']);
        self::assertSame('/ip-protection', $routes[0]['Path']);
        self::assertSame('false', $routes[0]['AdminOnly']);
        self::assertFileExists($directory . '/' . $routes[0]['Component'] . '.tsx');
        $item = $components['Navigation']['SubNavigation']['AdditionalServerItems'];
        self::assertFileExists($directory . '/' . $item . '.tsx');
        self::assertStringContainsString("'ip-protection'", (string) file_get_contents($directory . '/' . $item . '.tsx'));
    }

    public function testBrowserCodeNeverCarriesTheProviderNameOrAKey(): void
    {
        foreach (glob(self::ROOT . '/components/*') as $file) {
            $source = (string) file_get_contents($file);
            self::assertDoesNotMatchRegularExpression('/arkya|agk_/i', $source, basename($file));
        }
        foreach (glob(self::ROOT . '/components/*.tsx') as $file) {
            self::assertStringContainsString('/api/client/extensions/ipguard/', (string) file_get_contents($file), basename($file));
        }
    }

    public function testPhpFilesHaveNoComments(): void
    {
        $files = array_merge(
            glob(self::ROOT . '/admin/*.php'),
            glob(self::ROOT . '/routes/*.php'),
            glob(self::ROOT . '/app/*/*.php'),
            glob(self::ROOT . '/app/*/*/*.php'),
            glob(self::ROOT . '/tests/*.php'),
        );
        self::assertNotEmpty($files);
        foreach ($files as $file) {
            foreach (token_get_all((string) file_get_contents($file)) as $token) {
                if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    self::fail(basename($file) . ' has a comment on line ' . $token[2]);
                }
            }
        }
    }

    public function testRemovalScriptPurgesTheSettingsAndLivesOutsideTheLibrary(): void
    {
        $script = self::ROOT . '/private/remove.sh';

        self::assertFileExists($script);
        self::assertTrue(is_executable($script));
        self::assertFileDoesNotExist(self::ROOT . '/private/lib/remove.sh');
        $source = (string) file_get_contents($script);
        self::assertStringStartsWith("#!/bin/bash\n", $source);
        self::assertStringContainsString('"ipguard::%"', $source);
        self::assertStringContainsString('PTERODACTYL_DIRECTORY', $source);
    }

    public function testClientRoutesRequireServerAccess(): void
    {
        $routes = (string) file_get_contents(self::ROOT . '/' . self::conf()['requests']['routers']['client']);

        self::assertStringContainsString('AuthenticateServerAccess::class', $routes);
        self::assertStringContainsString("'/servers/{server}'", $routes);
    }
}
