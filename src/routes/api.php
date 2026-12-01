<?php

use App\Http\Controllers\DropController;
use Illuminate\Support\Facades\Route;

Route::get('/drops/{id}', [DropController::class, 'show']);
Route::post('/drops/{id}/buy', [DropController::class, 'buy']);
Route::post('/drops/{id}/reset', [DropController::class, 'reset']);
