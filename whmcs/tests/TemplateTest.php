<?php

declare(strict_types=1);

namespace ArkyaGuard\Whmcs\Tests;

use PHPUnit\Framework\TestCase;

final class TemplateTest extends TestCase
{
    public function testClientAreaTemplateRendersTheFrameEscaped(): void
    {
        $html = $this->render([
            'status' => 'suspended',
            'statusLabel' => 'Suspendue',
            'detail' => 'Le service est suspendu.',
            'ip' => '177.177.255.176',
            'frameUrl' => 'https://status.example.net/l/tok"<1',
            'text' => $this->text(),
        ]);

        self::assertStringContainsString('src="https://status.example.net/l/tok&quot;&lt;1"', $html);
        self::assertStringContainsString('referrerpolicy="no-referrer"', $html);
        self::assertStringContainsString('rel="noopener noreferrer"', $html);
        self::assertStringContainsString('label-danger', $html);
        self::assertStringContainsString('Suspendue', $html);
        self::assertStringContainsString('177.177.255.176', $html);
    }

    public function testClientAreaTemplateWithoutFrameShowsTheUnavailableText(): void
    {
        $html = $this->render([
            'status' => 'unavailable',
            'statusLabel' => 'Indisponible',
            'detail' => null,
            'ip' => null,
            'frameUrl' => null,
            'text' => $this->text(),
        ]);

        self::assertStringNotContainsString('<iframe', $html);
        self::assertStringContainsString('indisponibles pour le moment', $html);
    }

    private function render(array $guard): string
    {
        $cache = sys_get_temp_dir() . '/arkyaguard-smarty-' . getmypid();
        $smarty = new \Smarty();
        $smarty->setCompileDir($cache);
        $smarty->setCacheDir($cache);
        $smarty->setTemplateDir(dirname(__DIR__) . '/modules/servers/arkyaguard');
        $smarty->assign('guard', $guard);

        return $smarty->fetch('templates/clientarea.tpl');
    }

    private function text(): array
    {
        return [
            'title' => 'Protection anti-DDoS',
            'ip' => 'IP protégée',
            'state' => 'État',
            'open' => 'Ouvrir dans un nouvel onglet',
            'frameTitle' => 'Tableau de bord de la protection',
            'unavailable' => 'Les informations de protection sont indisponibles pour le moment.',
        ];
    }
}
