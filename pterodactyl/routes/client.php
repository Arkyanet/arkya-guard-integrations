<?php

use Illuminate\Support\Facades\Route;
use Pterodactyl\BlueprintFramework\Extensions\ipguard\Http\Controllers\ProtectionController;
use Pterodactyl\Http\Middleware\Api\Client\Server\AuthenticateServerAccess;

Route::group([
    'prefix' => '/servers/{server}',
    'middleware' => [AuthenticateServerAccess::class],
], function () {
    Route::get('/protection/status', [ProtectionController::class, 'status']);
    Route::get('/protection', [ProtectionController::class, 'show']);
});
