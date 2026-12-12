<?php

declare(strict_types=1);

namespace IpGuard\Tests;

use PHPUnit\Framework\TestCase;

final class LibInSyncTest extends TestCase
{
    private static function files(string $root): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $files[substr($file->getPathname(), strlen($root) + 1)] = hash_file('sha256', $file->getPathname());
            }
        }
        ksort($files);

        return $files;
    }

    public function testLibIsAnExactCopyOfTheSharedClient(): void
    {
        $source = realpath(__DIR__ . '/../../php-client/src');
        $copy = realpath(__DIR__ . '/../private/lib');
        self::assertNotFalse($source);
        self::assertNotFalse($copy);

        self::assertSame(self::files($source), self::files($copy), 'Run integrations/build.sh');
    }
}
