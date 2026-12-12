#!/bin/bash
cd "${PTERODACTYL_DIRECTORY:-.}" || exit 0
php -r 'require "vendor/autoload.php"; $app = require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); Illuminate\Support\Facades\DB::table("settings")->where("key", "like", "ipguard::%")->delete();' || true
