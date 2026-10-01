<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Konventix\Compliance\Http\Controllers\Api\PolicyBindingApiController;
use Konventix\Compliance\Http\Controllers\Api\PolicyController;
use Konventix\Compliance\Http\Controllers\Api\PolicyVersionController;

// Operator-level: no `{brand}` in the path. `{policy}` is a ULID or `slug:<slug>`
// (`?brand=<slug>` picks a brand's policy; without it the operator's own).
Route::post('policies', [PolicyController::class, 'store'])->defaults('dryRunSafe', true)->name('api.v1.policies.store');
Route::post('policies/{policy}/versions', [PolicyVersionController::class, 'store'])->defaults('dryRunSafe', true)->name('api.v1.policies.versions.store');
Route::post('policies/{policy}/versions/{version}:publish', [PolicyVersionController::class, 'publish'])->where('version', '[^/:]+')->defaults('dryRunSafe', true)->name('api.v1.policies.versions.publish');
Route::put('policies/{policy}/bindings', PolicyBindingApiController::class)->defaults('dryRunSafe', true)->name('api.v1.policies.bindings');
