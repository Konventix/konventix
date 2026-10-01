<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Konventix\Extensibility\Http\Controllers\Api\MeController;
use Konventix\Extensibility\Http\Controllers\Api\OpenApiController;

Route::get('me', MeController::class)->name('api.v1.me');
Route::get('openapi.json', OpenApiController::class)->name('api.v1.openapi');
