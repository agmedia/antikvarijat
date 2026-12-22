<?php

use App\Http\Controllers\Api\Mobile\QuoteController;
use App\Http\Middleware\MobileAuth;
use Illuminate\Support\Facades\Route;

Route::middleware([MobileAuth::class . ':optional', 'throttle:30,1,mobile-quote:'])->group(function () {
    Route::post('cart/quote', [QuoteController::class, 'quote'])->name('cart.quote');
    Route::post('shipping/methods', [QuoteController::class, 'quote'])->name('shipping.methods');
    Route::post('payments/methods', [QuoteController::class, 'quote'])->name('payments.methods');
    Route::get('cart/gift-vouchers', [QuoteController::class, 'vouchers'])->name('cart.vouchers');
    Route::get('shipping/lockers/{carrier}', [QuoteController::class, 'lockers'])
        ->where('carrier', 'gls_eu|boxnow')->name('shipping.lockers');
});
