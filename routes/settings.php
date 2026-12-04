<?php

use App\Http\Controllers\OAuthConnectionController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->group(function () {
    Route::redirect('settings', 'settings/profile');

    Route::livewire('settings/profile', 'pages::settings.profile')->name('profile.edit');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::livewire('settings/appearance', 'pages::settings.appearance')->name('appearance.edit');
    Route::livewire('settings/notifications', 'pages::settings.notifications')->name('notifications.edit');
    Route::livewire('settings/api-tokens', 'pages::settings.api-tokens')->name('api-tokens.edit');
    Route::livewire('settings/connections', 'pages::settings.connections')->name('connections.edit');
    Route::get('settings/connections/{credential}/connect', [OAuthConnectionController::class, 'connectForPerson'])
        ->middleware('throttle:30,1')->name('connections.connect');

    Route::livewire('settings/security', 'pages::settings.security')->name('security.edit');
});
