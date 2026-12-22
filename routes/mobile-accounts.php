<?php

use App\Http\Controllers\Api\Mobile\AddressController;
use App\Http\Controllers\Api\Mobile\AuthController;
use App\Http\Controllers\Api\Mobile\DeviceController;
use App\Http\Controllers\Api\Mobile\ProfileController;
use App\Http\Controllers\Api\Mobile\WatchController;
use App\Http\Middleware\MobileAuth;
use Illuminate\Support\Facades\Route;

Route::prefix('auth')->name('auth.')->group(function () {
    Route::post('register', [AuthController::class, 'register'])->middleware('throttle:5,10,mobile-register:')->name('register');
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:10,1,mobile-login:')->name('login');
    Route::post('forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:5,10,mobile-forgot:')->name('forgot');

    Route::middleware(MobileAuth::class.':unverified')->group(function () {
        Route::post('logout', [AuthController::class, 'logout'])->name('logout');
        Route::post('verify-email/send', [AuthController::class, 'sendVerification'])->middleware('throttle:3,10,mobile-send:')->name('verify.send');
        Route::post('verify-email', [AuthController::class, 'verify'])->middleware('throttle:5,10,mobile-verify:')->name('verify');
    });
});

Route::middleware(MobileAuth::class)->group(function () {
    Route::get('profile', [ProfileController::class, 'show'])->name('profile');
    Route::patch('profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::get('addresses', [AddressController::class, 'index'])->name('addresses');
    Route::post('addresses', [AddressController::class, 'store'])->name('addresses.store');
    Route::put('addresses/{id}', [AddressController::class, 'update'])->where('id', '[1-9][0-9]{0,17}')->name('addresses.update');
    Route::delete('addresses/{id}', [AddressController::class, 'destroy'])->where('id', '[1-9][0-9]{0,17}')->name('addresses.destroy');

    require __DIR__.'/customer-favorites.php';
});

foreach (['searches', 'follows'] as $resource) {
    Route::middleware(MobileAuth::class)->prefix($resource)->name($resource.'.')->group(function () {
        Route::get('/', [WatchController::class, 'index'])->name('index');
        Route::post('/', [WatchController::class, 'store'])->middleware('throttle:10,1,mobile-watches:')->name('store');
        Route::get('{id}/books', [WatchController::class, 'books'])->where('id', '[1-9][0-9]{0,17}')->name('books');
        Route::patch('{id}', [WatchController::class, 'update'])->where('id', '[1-9][0-9]{0,17}')->name('update');
        Route::delete('{id}', [WatchController::class, 'destroy'])->where('id', '[1-9][0-9]{0,17}')->name('destroy');
    });
}

Route::middleware(MobileAuth::class)->group(function () {
    Route::put('devices/apns', [DeviceController::class, 'register'])->middleware('throttle:10,1,mobile-device:')->name('devices.apns');
    Route::delete('devices/apns', [DeviceController::class, 'revoke'])->name('devices.revoke');
    Route::match(['get', 'patch'], 'notifications/preferences', [DeviceController::class, 'preferences'])->name('notifications.preferences');
});
