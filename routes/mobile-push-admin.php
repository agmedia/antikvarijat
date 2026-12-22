<?php

use App\Http\Controllers\Back\Marketing\MobilePushController;
use Illuminate\Support\Facades\Route;

Route::get('mobile-push', [MobilePushController::class, 'index'])->name('mobile-push.index');
Route::post('mobile-push/test', [MobilePushController::class, 'test'])->middleware('throttle:10,1,mobile-push-admin:')->name('mobile-push.test');
