<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Konventix\Extensibility\Http\Controllers\Api\MeController;

Route::get('me', MeController::class)->name('api.v1.me');
