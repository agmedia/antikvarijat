<?php

use App\Http\Controllers\Back\Marketing\MobileBannerController;
use Illuminate\Support\Facades\Route;

Route::resource('mobile-banners', MobileBannerController::class)
    ->parameters(['mobile-banners' => 'banner'])->except('show');
