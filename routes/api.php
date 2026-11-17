<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\WoltDriveWebhookController;
use App\Http\Controllers\Api\PriceListCronController;

Route::post('/cron/price-lists', PriceListCronController::class)
    ->withoutMiddleware('throttle:api')->middleware('throttle:price-lists')
    ->name('api.price-lists.cron');

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/

Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
    return $request->user();
});

Route::post('/wolt-drive/webhook', WoltDriveWebhookController::class)
    ->middleware('throttle:120,1')
    ->name('api.wolt.webhook');
