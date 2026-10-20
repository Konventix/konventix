<?php

declare(strict_types=1);

/*
| Identity's dashboard card in the community zone (step-5 §6). Loaded under
| the admin host's middleware by the module provider; the controller
| dispatches its Query first (ADR-0015).
*/

use Illuminate\Support\Facades\Route;
use Konventix\Identity\Http\Controllers\Admin\NewMembersCardController;

Route::get('/dashboard/identity/new-members', NewMembersCardController::class)
    ->name('admin.dashboard.identity.new-members');
