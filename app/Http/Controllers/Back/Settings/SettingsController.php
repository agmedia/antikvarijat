<?php

namespace App\Http\Controllers\Back\Settings;

use App\Http\Controllers\Controller;
use App\Services\StorefrontSettings;

class SettingsController extends Controller
{
    public function index()
    {
        return view('back.settings.settings');
    }

    public function get()
    {
        return app(StorefrontSettings::class)->get();
    }
}
