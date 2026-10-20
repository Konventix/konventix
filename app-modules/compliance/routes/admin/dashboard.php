<?php

declare(strict_types=1);

/*
| The operator zone's data-subject request card (step-5 §6). Loaded under the
| admin host's middleware by the module provider; the controller dispatches
| its Query first (ADR-0015).
*/

use Illuminate\Support\Facades\Route;
use Konventix\Compliance\Http\Controllers\Admin\SubjectRequestsCardController;

Route::get('/dashboard/compliance/subject-requests', SubjectRequestsCardController::class)
    ->name('admin.dashboard.compliance.subject-requests');
