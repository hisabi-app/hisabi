<?php

use App\Http\Controllers\Api\V1\GlassesController;
use App\Http\Controllers\Api\V1\SmsController;

// Bank SMS sent by a device, e.g. tools/mac-sms-sync (token from `php artisan hisabi:sms-sync-token`)
Route::middleware('auth:sanctum')->post('/v1/sms/sync', [SmsController::class, 'sync']);

// The month on Even G2 glasses, read only (token from `php artisan hisabi:glasses-token`)
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/v1/glasses', [GlassesController::class, 'index']);
    // The Dashboard widget, fetched by the Even Realities app, which sends the token as ?token= (AppServiceProvider)
    Route::get('/v1/glasses/widget', [GlassesController::class, 'widget'])->name('glasses.widget');
});
