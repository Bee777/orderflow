<?php

use App\Http\Controllers\OrderController;
use App\Http\Controllers\ProductController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->group(function (): void {
    Route::get('/products', [ProductController::class, 'index']);
    Route::get('/products/{product}', [ProductController::class, 'show'])
        ->where('product', '[1-9][0-9]{0,17}'); // always fits a 64-bit integer

    Route::get('/orders', [OrderController::class, 'index']);
    Route::post('/orders', [OrderController::class, 'store']);
    Route::get('/orders/{order}', [OrderController::class, 'show'])->whereUlid('order');
    Route::post('/orders/{order}/cancel', [OrderController::class, 'cancel'])->whereUlid('order');
    Route::post('/orders/{order}/confirm', [OrderController::class, 'confirm'])->whereUlid('order');
});
