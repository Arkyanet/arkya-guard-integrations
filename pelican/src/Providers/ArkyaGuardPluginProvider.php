<?php

namespace ProtectedIps\Pelican\Providers;

use ProtectedIps\Pelican\Support\Guard;
use Illuminate\Support\ServiceProvider;

class ArkyaGuardPluginProvider extends ServiceProvider
{
    public function register(): void
    {
        require_once dirname(__DIR__, 2) . '/lib/autoload.php';

        $this->app->scoped(Guard::class);
    }
}
