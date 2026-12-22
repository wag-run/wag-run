<?php

use App\Http\Controllers\Settings\ApiTokensController;
use App\Http\Controllers\Settings\AppearanceController;
use App\Http\Controllers\Settings\McpServersController;
use App\Http\Controllers\Settings\NotificationsController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\SecurityController;
use App\Http\Controllers\Settings\TwoFactorController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->group(function () {
    Route::redirect('settings', 'settings/profile');

    Route::get('settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('settings/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('settings/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
    Route::get('settings/profile/email/{id}/{hash}', [ProfileController::class, 'confirmEmail'])->middleware(['signed', 'throttle:6,1'])->name('profile.email.confirm');
    Route::delete('settings/profile/email', [ProfileController::class, 'cancelEmailChange'])->name('profile.email.cancel');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('settings/appearance', [AppearanceController::class, 'edit'])->name('appearance.edit');

    Route::get('settings/notifications', [NotificationsController::class, 'edit'])->name('notifications.edit');
    Route::put('settings/notifications', [NotificationsController::class, 'update'])->name('notifications.update');

    Route::get('settings/api-tokens', [ApiTokensController::class, 'edit'])->name('api-tokens.edit');
    Route::post('settings/api-tokens', [ApiTokensController::class, 'store'])->name('api-tokens.store');
    Route::delete('settings/api-tokens/{token}', [ApiTokensController::class, 'destroy'])->name('api-tokens.destroy');

    Route::get('settings/mcp-servers', [McpServersController::class, 'edit'])->name('mcp-servers.edit');
    Route::delete('settings/connected-apps/{client}', [McpServersController::class, 'disconnect'])->name('connected-apps.destroy');

    Route::get('settings/security', [SecurityController::class, 'edit'])->name('security.edit');
    Route::put('settings/password', [SecurityController::class, 'updatePassword'])->name('security.password');

    Route::prefix('settings/two-factor')->name('settings.two-factor.')->controller(TwoFactorController::class)->group(function () {
        Route::post('/', 'enable')->name('enable');
        Route::post('confirm', 'confirm')->name('confirm');
        Route::delete('/', 'disable')->name('disable');
        Route::get('recovery-codes', 'recoveryCodes')->name('recovery-codes');
        Route::post('recovery-codes', 'regenerateRecoveryCodes')->name('regenerate-recovery-codes');
    });
});
