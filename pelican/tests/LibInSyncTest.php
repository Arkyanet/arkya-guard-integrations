<?php

declare(strict_types=1);

namespace ProtectedIps\Pelican\Tests;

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
        $source = dirname(__DIR__, 2) . '/php-client/src';
        $copy = dirname(__DIR__) . '/lib';

        self::assertDirectoryExists($copy);
        self::assertSame(self::files($source), self::files($copy), 'Run integrations/build.sh to refresh lib/.');
    }
}
