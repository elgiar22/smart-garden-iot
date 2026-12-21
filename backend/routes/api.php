<?php

use App\Http\Controllers\Api\V1\DeviceProtocolController;
use App\Http\Controllers\Api\V1\DeviceTelemetryController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| ESP32 Device Protocol API Routes (Stateless Bearer Token Auth)
|--------------------------------------------------------------------------
*/
Route::prefix('v1')->middleware(['device.auth'])->group(function (): void {
    Route::get('/device/config', [DeviceProtocolController::class, 'config'])
        ->middleware('throttle:device-config')
        ->name('api.v1.device.config');

    Route::post('/device/heartbeat', [DeviceProtocolController::class, 'heartbeat'])
        ->middleware('throttle:device-telemetry')
        ->name('api.v1.device.heartbeat');

    Route::post('/device/diagnostics', [DeviceProtocolController::class, 'diagnostics'])
        ->middleware('throttle:device-telemetry')
        ->name('api.v1.device.diagnostics');

    Route::post('/telemetry', [DeviceTelemetryController::class, 'store'])
        ->middleware('throttle:device-telemetry')
        ->name('api.v1.telemetry.store');

    Route::post('/telemetry/batch', [DeviceTelemetryController::class, 'batch'])
        ->middleware('throttle:device-telemetry')
        ->name('api.v1.telemetry.batch');
});
