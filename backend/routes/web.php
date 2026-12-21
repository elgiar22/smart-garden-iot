<?php

use App\Http\Controllers\Api\V1\AlertController;
use App\Http\Controllers\Api\V1\DeviceManagementController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\DashboardController;
use Illuminate\Support\Facades\Route;

Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1')->name('login.attempt');
Route::post('/logout', [AuthController::class, 'logout'])->middleware('auth')->name('logout');

Route::middleware('auth')->group(function (): void {
    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/alerts', [DashboardController::class, 'alerts'])->name('dashboard.alerts');
    Route::get('/devices', [DashboardController::class, 'devices'])->name('dashboard.devices');
});

/*
|--------------------------------------------------------------------------
| Authenticated Dashboard REST API (/api/v1/*)
| Uses Laravel session + CSRF auth for the Blade dashboard UI.
|--------------------------------------------------------------------------
*/
Route::prefix('api/v1')->middleware(['auth', 'throttle:dashboard-api'])->group(function (): void {
    Route::get('/devices', [DeviceManagementController::class, 'index'])->name('api.v1.devices.index');
    Route::post('/devices', [DeviceManagementController::class, 'store'])->name('api.v1.devices.store');
    Route::get('/devices/{device}', [DeviceManagementController::class, 'show'])->name('api.v1.devices.show');
    Route::patch('/devices/{device}', [DeviceManagementController::class, 'update'])->name('api.v1.devices.update');
    Route::delete('/devices/{device}', [DeviceManagementController::class, 'destroy'])->name('api.v1.devices.destroy');

    Route::post('/devices/{device}/token/rotate', [DeviceManagementController::class, 'rotateToken'])->name('api.v1.devices.token.rotate');
    Route::post('/devices/{device}/token/revoke', [DeviceManagementController::class, 'revokeToken'])->name('api.v1.devices.token.revoke');

    Route::get('/devices/{device}/config', [DeviceManagementController::class, 'showConfig'])->name('api.v1.devices.config.show');
    Route::put('/devices/{device}/config', [DeviceManagementController::class, 'updateConfig'])->name('api.v1.devices.config.update');

    Route::get('/devices/{device}/readings', [DeviceManagementController::class, 'readings'])->name('api.v1.devices.readings');
    Route::get('/devices/{device}/readings/export.csv', [DeviceManagementController::class, 'exportCsv'])->name('api.v1.devices.readings.export');
    Route::get('/devices/{device}/connections', [DeviceManagementController::class, 'connections'])->name('api.v1.devices.connections');

    Route::get('/alerts', [AlertController::class, 'index'])->name('api.v1.alerts.index');
    Route::post('/alerts/{alert}/acknowledge', [AlertController::class, 'acknowledge'])->name('api.v1.alerts.acknowledge');
    Route::post('/alerts/{alert}/resolve', [AlertController::class, 'resolve'])->name('api.v1.alerts.resolve');
});
