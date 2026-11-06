<?php

declare(strict_types=1);

/*
 * Messaging's token API (ADR-0073, #665): four reads, and nothing that sends.
 * The delivery log (metadata), the suppression list, the template catalogue
 * and the sending budget of a brand, over the console's own Queries. Loaded
 * under `/v1` with the `api-v1` group, which resolves the host, the token and
 * `{brand}` inside the token's console scope.
 *
 * Messaging is a kernel module (never gated), so there is no `ModuleGate`
 * check here; `MessagingApiTest` fails if that ever changes.
 *
 * Not here, on purpose (operator decision 2026-11-05, D-MCP-05): resend, test
 * mail, adding or lifting a suppression, template editing, notice chains,
 * on-call, SMTP/IMAP settings, and every message body, subject or payload.
 * Every route below is a GET.
 */

use Illuminate\Support\Facades\Route;
use Konventix\Messaging\Http\Controllers\Api\MailSetupApiController;
use Konventix\Messaging\Http\Controllers\Api\MessageLogApiController;
use Konventix\Messaging\Http\Controllers\Api\SuppressionApiController;

Route::prefix('brands/{brand}')->group(function (): void {
    Route::get('messages', [MessageLogApiController::class, 'index'])->defaults('personalData', true)->name('api.v1.messaging.messages.index');
    Route::get('messages/{message}', [MessageLogApiController::class, 'show'])->whereUlid('message')->defaults('personalData', true)->name('api.v1.messaging.messages.show');
    Route::get('suppressions', [SuppressionApiController::class, 'index'])->defaults('personalData', true)->name('api.v1.messaging.suppressions.index');
    Route::get('templates', [MailSetupApiController::class, 'templates'])->name('api.v1.messaging.templates.index');
    Route::get('mail-quota', [MailSetupApiController::class, 'quota'])->name('api.v1.messaging.mail-quota.show');
});
