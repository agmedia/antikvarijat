<?php

use App\Http\Controllers\Api\Mobile\AvailabilityController;
use App\Http\Controllers\Api\Mobile\BlogController;
use App\Http\Controllers\Api\Mobile\BookDetailController;
use App\Http\Controllers\Api\Mobile\BookListController;
use App\Http\Controllers\Api\Mobile\CategoryController;
use App\Http\Controllers\Api\Mobile\ContributorController;
use App\Http\Controllers\Api\Mobile\HomeController;
use App\Http\Controllers\Api\Mobile\InformationController;
use App\Http\Controllers\Api\Mobile\LatestReviewsController;
use App\Http\Controllers\Api\Mobile\ReviewController;
use App\Http\Controllers\Api\Mobile\SubmitReviewController;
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

Route::prefix('mobile')
    ->withoutMiddleware('throttle:api')
    ->middleware('throttle:60,1,mobile:')
    ->name('api.mobile.')
    ->group(function () {
        Route::get('/home', HomeController::class)->name('home');
        Route::get('/reviews', [LatestReviewsController::class, 'index'])->name('reviews.index');
        Route::get('/reviews/latest', LatestReviewsController::class)->name('reviews.latest');
        Route::get('/books', BookListController::class)->name('books');
        Route::get('/books/{id}', BookDetailController::class)
            ->where('id', '[0-9]{1,18}')->name('book');
        Route::get('/books/{id}/reviews', [ReviewController::class, 'index'])
            ->where('id', '[0-9]{1,18}')->name('reviews');
        Route::post('/books/{id}/reviews', SubmitReviewController::class)
            ->where('id', '[0-9]{1,18}')->name('reviews.store');
        Route::get('/categories', CategoryController::class)->name('categories');
        Route::get('/contributors', ContributorController::class)->name('contributors');
        Route::get('/information/{slug}', InformationController::class)->name('information');
        Route::get('/availability', AvailabilityController::class)->name('availability');
        Route::get('/blog', [BlogController::class, 'index'])->name('blog');
        Route::get('/blog/{id}', [BlogController::class, 'show'])
            ->where('id', '[0-9]{1,18}')->name('post');

        require __DIR__.'/mobile-accounts.php';
        require __DIR__.'/mobile-quote.php';
        require __DIR__.'/mobile-orders.php';
        require __DIR__.'/mobile-corvus.php';

        // Keep unknown mobile paths out of the storefront's generic catalogue route.
        Route::get('/{mobilePath?}', static fn () => abort(404))
            ->where('mobilePath', '.*')->name('not-found');
    });
