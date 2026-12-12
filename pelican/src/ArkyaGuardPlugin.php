<?php

namespace ProtectedIps\Pelican;

use Filament\Contracts\Plugin;
use Filament\Panel;

class ArkyaGuardPlugin implements Plugin
{
    public function getId(): string
    {
        return 'arkya-guard';
    }

    public function register(Panel $panel): void
    {
        $id = str($panel->getId())->title();

        $panel->discoverPages(plugin_path($this->getId(), "src/Filament/$id/Pages"), "ProtectedIps\\Pelican\\Filament\\$id\\Pages");
    }

    public function boot(Panel $panel): void {}
}
