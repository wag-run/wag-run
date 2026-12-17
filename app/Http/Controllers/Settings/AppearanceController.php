<?php

namespace App\Http\Controllers\Settings;

use Inertia\Response;

/** Light, dark or the system's: kept in the browser, so there's nothing to save here. */
class AppearanceController extends SettingsController
{
    public function edit(): Response
    {
        return $this->render('settings/appearance', __('settings.appearance.title'));
    }
}
