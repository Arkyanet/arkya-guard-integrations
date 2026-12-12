<?php

declare(strict_types=1);

namespace Pterodactyl\BlueprintFramework\Extensions\ipguard\Services;

final class Texts
{
    private static array $loaded = [];

    private function __construct(private readonly array $texts, private readonly array $fallback)
    {
    }

    public static function for(?string $language): self
    {
        $code = strtolower(substr((string) $language, 0, 2)) === 'fr' ? 'fr' : 'en';

        return new self(self::load($code), self::load('en'));
    }

    public function get(string $key, array $replace = []): string
    {
        $text = $this->texts[$key] ?? $this->fallback[$key] ?? $key;
        foreach ($replace as $name => $value) {
            $text = str_replace(':' . $name, (string) $value, $text);
        }

        return $text;
    }

    public function all(string $prefix): array
    {
        $texts = [];
        foreach (array_merge($this->fallback, $this->texts) as $key => $text) {
            if (str_starts_with($key, $prefix)) {
                $texts[substr($key, strlen($prefix))] = $text;
            }
        }

        return $texts;
    }

    private static function load(string $code): array
    {
        if (!isset(self::$loaded[$code])) {
            $raw = file_get_contents(dirname(__DIR__) . '/Lang/' . $code . '.json');
            $decoded = $raw === false ? null : json_decode($raw, true);
            self::$loaded[$code] = is_array($decoded) ? $decoded : [];
        }

        return self::$loaded[$code];
    }
}
