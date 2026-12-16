<?php

namespace App\Http\Controllers\Settings;

use App\Enums\NotificationKind;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class NotificationsController extends SettingsController
{
    public function edit(Request $request): Response
    {
        $user = $request->user();

        return $this->render('settings/notifications', __('settings.notifications.title'), [
            'kinds' => array_map(fn (NotificationKind $kind): array => [
                'value' => $kind->value,
                'label' => $kind->label(),
                'description' => $kind->description(),
            ], NotificationKind::cases()),
            'preferences' => collect(NotificationKind::cases())->mapWithKeys(fn (NotificationKind $kind): array => [
                $kind->value => [
                    'database' => $user->wantsNotification($kind, 'database'),
                    'mail' => $user->wantsNotification($kind, 'mail'),
                ],
            ]),
            'updateUrl' => route('notifications.update'),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $request->validate([
            'preferences.*.database' => ['boolean'],
            'preferences.*.mail' => ['boolean'],
        ]);

        $saved = [];

        foreach (NotificationKind::cases() as $kind) {
            $saved[$kind->value] = [
                'database' => $request->boolean("preferences.{$kind->value}.database", true),
                'mail' => $request->boolean("preferences.{$kind->value}.mail", true),
            ];
        }

        $request->user()->forceFill(['notification_preferences' => $saved])->save();

        Inertia::flash('toast', ['text' => __('settings.notifications.preferences_saved'), 'variant' => 'success']);

        return back();
    }
}
