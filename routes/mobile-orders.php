<?php

use App\Http\Controllers\Api\Mobile\OrderController;
use App\Http\Middleware\MobileAuth;
use Illuminate\Support\Facades\Route;

Route::post('checkout/orders', [OrderController::class, 'store'])
    ->middleware([MobileAuth::class.':optional', 'throttle:10,1,mobile-checkout:'])->name('checkout.store');
Route::prefix('orders')->middleware(MobileAuth::class)->name('orders.')->where(['id' => '[1-9][0-9]{0,17}'])->group(function () {
    Route::get('/', [OrderController::class, 'index'])->name('index');
    Route::get('{id}', [OrderController::class, 'show'])->name('show');
    Route::post('{id}/reorder', [OrderController::class, 'reorder'])->name('reorder');
    Route::post('{id}/tracking', [OrderController::class, 'refresh'])->middleware('throttle:3,1,mobile-tracking:')->name('tracking');
});
