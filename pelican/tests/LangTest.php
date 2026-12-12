<?php

declare(strict_types=1);

namespace ProtectedIps\Pelican\Tests;

use PHPUnit\Framework\TestCase;

final class LangTest extends TestCase
{
    private const FORBIDDEN = ['arkya', 'agk_live'];

    private static function strings(string $locale): array
    {
        return require dirname(__DIR__) . '/lang/' . $locale . '/strings.php';
    }

    private static function flatten(array $values, string $prefix = ''): array
    {
        $flat = [];
        foreach ($values as $key => $value) {
            if (is_array($value)) {
                $flat += self::flatten($value, $prefix . $key . '.');
            } else {
                $flat[$prefix . $key] = (string) $value;
            }
        }

        return $flat;
    }

    public function testFrenchAndEnglishHaveTheSameKeys(): void
    {
        $fr = array_keys(self::flatten(self::strings('fr')));
        $en = array_keys(self::flatten(self::strings('en')));
        sort($fr);
        sort($en);

        self::assertSame($fr, $en);
    }

    public function testEveryKeyUsedInTheCodeExists(): void
    {
        $root = dirname(__DIR__);
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/src'));
        $sources = [];
        foreach ($files as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), '.php')) {
                $sources[] = (string) file_get_contents($file->getPathname());
            }
        }
        foreach (glob($root . '/resources/views/*.blade.php') as $view) {
            $sources[] = (string) file_get_contents($view);
        }
        preg_match_all("/arkya-guard::strings\\.([a-z0-9_.]+)/", implode("\n", $sources), $matches);
        $used = array_unique($matches[1]);
        self::assertNotEmpty($used);

        foreach (['fr', 'en'] as $locale) {
            $known = self::flatten(self::strings($locale));
            foreach ($used as $key) {
                if (str_ends_with($key, '.')) {
                    $prefixed = array_filter(array_keys($known), static fn (string $name): bool => str_starts_with($name, $key));
                    self::assertNotEmpty($prefixed, $locale . ': ' . $key);
                    continue;
                }
                self::assertArrayHasKey($key, $known, $locale . ': ' . $key);
            }
        }
    }

    public function testTextsSeenByTheEndCustomerNameNoBrandOrProvider(): void
    {
        foreach (['fr', 'en'] as $locale) {
            foreach (self::flatten(self::strings($locale)['server']) as $key => $text) {
                foreach (self::FORBIDDEN as $word) {
                    self::assertDoesNotMatchRegularExpression('/\b' . preg_quote($word, '/') . '\b/i', $text, $locale . ': server.' . $key);
                }
            }
        }
    }

    public function testNoProviderNameAnywhere(): void
    {
        foreach (['fr', 'en'] as $locale) {
            foreach (self::flatten(self::strings($locale)) as $key => $text) {
                foreach (array_slice(self::FORBIDDEN, 1) as $word) {
                    self::assertDoesNotMatchRegularExpression('/\b' . preg_quote($word, '/') . '\b/i', $text, $locale . ': ' . $key);
                }
            }
        }
    }

    public function testProtectionViewHasNoHardCodedBrand(): void
    {
        $view = (string) file_get_contents(dirname(__DIR__) . '/resources/views/protection.blade.php');
        $withoutNamespaces = str_replace('arkya-guard::', '', $view);

        self::assertDoesNotMatchRegularExpression('/arkya/i', $withoutNamespaces);
        self::assertStringContainsString('referrerpolicy="no-referrer"', $view);
    }
}
