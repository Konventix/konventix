<?php

declare(strict_types=1);

/*
| Community's dashboard card in the community zone (step-5 §6). Loaded under
| the admin host's middleware by the module provider; the controller
| dispatches its Query first (ADR-0015).
*/

use Illuminate\Support\Facades\Route;
use Konventix\Community\Http\Controllers\Admin\CommunityActivityCardController;

Route::get('/dashboard/community/activity', CommunityActivityCardController::class)
    ->name('admin.dashboard.community.activity');
