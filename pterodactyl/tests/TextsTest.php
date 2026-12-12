<?php

declare(strict_types=1);

namespace IpGuard\Tests;

use PHPUnit\Framework\TestCase;
use Pterodactyl\BlueprintFramework\Extensions\ipguard\Services\Texts;

final class TextsTest extends TestCase
{
    private static function load(string $language): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/../app/Lang/' . $language . '.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    public function testBothLanguagesHaveTheSameKeys(): void
    {
        $fr = array_keys(self::load('fr'));
        $en = array_keys(self::load('en'));
        sort($fr);
        sort($en);

        self::assertSame($en, $fr);
    }

    public function testEndUserTextsNeverNameTheProvider(): void
    {
        foreach (['fr', 'en'] as $language) {
            foreach (self::load($language) as $key => $text) {
                if (str_starts_with($key, 'client.')) {
                    self::assertDoesNotMatchRegularExpression('/arkya/i', $text, $language . ' ' . $key);
                }
            }
        }
    }

    public function testLanguageFallsBackToEnglish(): void
    {
        self::assertSame('Protection indisponible pour le moment', Texts::for('fr')->get('client.unavailable'));
        self::assertSame('Protection indisponible pour le moment', Texts::for('fr_FR')->get('client.unavailable'));
        self::assertSame('Protection unavailable for now', Texts::for('de')->get('client.unavailable'));
        self::assertSame('Protection unavailable for now', Texts::for('')->get('client.unavailable'));
    }

    public function testReplacementsAndUnknownKeys(): void
    {
        self::assertSame('missing.key', Texts::for('fr')->get('missing.key'));
        self::assertStringContainsString('177.177.255.176:25565', Texts::for('fr')->get('admin.saved', ['address' => '177.177.255.176:25565']));
    }
}
