<?php

declare(strict_types=1);

/*
 * Messaging's console-dashboard card (#504). Loaded the same way as
 * `routes/admin/messaging.php` — every file under `routes/admin/` is
 * `require`d by `ModuleServiceProvider::registerRoutes()`, wrapped in
 * `web`, the operator-host guard, `auth`, the console scope and
 * `can:platform.access-admin` — declare bare routes here, never re-apply
 * those. Named `admin.dashboard.<module>.<card>`, the card endpoint
 * convention `DashboardCard::$endpoint` names.
 */

use Illuminate\Support\Facades\Route;
use Konventix\Messaging\Http\Controllers\Admin\MailQuotaCardController;
use Konventix\Messaging\Http\Controllers\Admin\MailsSentCardController;

Route::get('/dashboard/messaging/mails-sent', MailsSentCardController::class)
    ->name('admin.dashboard.messaging.mails-sent');

Route::get('/dashboard/messaging/mail-quota', MailQuotaCardController::class)
    ->name('admin.dashboard.messaging.mail-quota');
