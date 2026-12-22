<?php

use App\Http\Controllers\Api\Mobile\FavoriteController;
use Illuminate\Support\Facades\Route;

Route::get('favorites', [FavoriteController::class, 'index'])->name('favorites');
Route::put('favorites/{id}', [FavoriteController::class, 'store'])->where('id', '[1-9][0-9]{0,17}')->name('favorites.store');
Route::delete('favorites/{id}', [FavoriteController::class, 'destroy'])->where('id', '[1-9][0-9]{0,17}')->name('favorites.destroy');
