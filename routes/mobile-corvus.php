<?php

use App\Http\Controllers\Api\Mobile\CorvusController;
use App\Http\Middleware\MobileAuth;
use Illuminate\Support\Facades\Route;

Route::prefix('payments/corvus/{orderId}')
    ->where(['orderId' => '[1-9][0-9]{0,17}'])
    ->middleware([MobileAuth::class . ':optional', 'throttle:20,1,mobile-corvus:'])
    ->name('corvus.')
    ->group(function () {
        Route::post('initialize', [CorvusController::class, 'initialize'])->name('initialize');
        Route::post('confirm', [CorvusController::class, 'confirm'])->name('confirm');
        Route::post('status', [CorvusController::class, 'status'])->name('status');
    });
