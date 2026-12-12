<?php

declare(strict_types=1);

namespace ArkyaGuard\Whmcs\Tests;

use PHPUnit\Framework\TestCase;

final class LibInSyncTest extends TestCase
{
    public function testEmbeddedLibraryMatchesTheSharedClient(): void
    {
        $source = dirname(__DIR__, 2) . '/php-client/src';
        $copy = dirname(__DIR__) . '/modules/servers/arkyaguard/lib';

        self::assertDirectoryExists($source);
        self::assertDirectoryExists($copy, 'Run integrations/build.sh');
        self::assertSame($this->files($source), $this->files($copy), 'Run integrations/build.sh');
    }

    private function files(string $root): array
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
}
