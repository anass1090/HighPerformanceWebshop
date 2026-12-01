<?php

use App\Http\Controllers\ShopController;
use Illuminate\Support\Facades\Route;

Route::get('/product', [ShopController::class, 'show']);
Route::post('/order', [ShopController::class, 'order']);
Route::post('/reset', [ShopController::class, 'reset']);
