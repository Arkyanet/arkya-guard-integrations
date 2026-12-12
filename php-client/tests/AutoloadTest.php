<?php

declare(strict_types=1);

namespace Arkya\Guard\Tests;

use PHPUnit\Framework\TestCase;

final class AutoloadTest extends TestCase
{
    public function testStandaloneAutoloaderLoadsTheLibraryWithoutComposer(): void
    {
        $script = 'require ' . var_export(dirname(__DIR__) . '/src/autoload.php', true) . ';'
            . '$c = new Arkya\Guard\Client("agk_x", new Arkya\Guard\CurlTransport());'
            . 'echo get_class($c), "|", Arkya\Guard\Model\Formula::Pro->value, "|", class_exists("Arkya\Guard\ApiException") ? "ok" : "ko";';

        $output = shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script) . ' 2>&1');

        self::assertSame('Arkya\Guard\Client|PRO|ok', $output);
    }
}
