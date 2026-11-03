<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Konventix\Messaging\Http\Controllers\NoticeAcknowledgementController;
use Konventix\Messaging\Http\Controllers\NotificationPreferencesController;
use Konventix\Messaging\Http\Controllers\NotificationsController;
use Konventix\Messaging\Http\Controllers\PushSubscriptionsController;

// These run on the admin host too, outside `routes/admin/` and so without
// `ResolveConsoleScope`. They are bound to the signed-in user's own rows, not
// to a brand or operator: nothing here widens or narrows with the console
// scope, so there is nothing to leak (#370, ruled won't fix).
Route::middleware(['auth'])->group(function (): void {
    // The preferences page lives with the account's other settings pages;
    // Identity links here — the rows live in Messaging (ADR-0041,
    // D-MSG-06).
    Route::get('settings/notifications', [NotificationPreferencesController::class, 'edit'])
        ->name('notification-preferences.edit');
    Route::put('settings/notifications', [NotificationPreferencesController::class, 'update'])
        ->name('notification-preferences.update');

    // The inbox as a page: everything the bell's short list leaves out,
    // paginated. Holds the `/notifications` path because that is what a
    // person following a link expects to land on; the bell's feed moved a
    // level deeper.
    Route::get('notifications', [NotificationsController::class, 'page'])
        ->name('notifications.index');

    // The bell's JSON endpoint (ADR-0041 point 6): fetched once per browser
    // page load by the persistent layout, live-updated over Reverb.
    Route::get('notifications/feed', [NotificationsController::class, 'index'])
        ->name('notifications.feed');
    Route::post('notifications/read-all', [NotificationsController::class, 'readAll'])
        ->name('notifications.read-all');
    Route::post('notifications/{notification}/read', [NotificationsController::class, 'read'])
        ->name('notifications.read');

    // The archive (#315): a third state beside new and read.
    Route::post('notifications/archive-read', [NotificationsController::class, 'archiveRead'])
        ->name('notifications.archive-read');
    Route::post('notifications/{notification}/archive', [NotificationsController::class, 'archive'])
        ->name('notifications.archive');
    Route::delete('notifications/{notification}/archive', [NotificationsController::class, 'unarchive'])
        ->name('notifications.unarchive');

    // #649 AP3 (D-NTF-04): acknowledging a notice from the inbox (by row)
    // and from its timeline (by notice).
    Route::post('notifications/{notification}/acknowledge', [NoticeAcknowledgementController::class, 'acknowledgeFromInbox'])
        ->name('notifications.acknowledge');
    Route::post('notices/{notice}/acknowledge', [NoticeAcknowledgementController::class, 'acknowledge'])
        ->name('messaging.notices.acknowledge');

    // Web-push device subscriptions (ADR-0041 point 7): registered from
    // the notification settings page after the permission grant.
    Route::post('push-subscriptions', [PushSubscriptionsController::class, 'store'])
        ->name('push-subscriptions.store');
    Route::delete('push-subscriptions', [PushSubscriptionsController::class, 'destroy'])
        ->name('push-subscriptions.destroy');
});

/*
 * The acknowledgement link of a notice mail (#649 AP3, D-NTF-04): signed per
 * recipient and relative (`NoticeLinks`), because it is minted in a worker
 * and opens on the console's host. No session needed — the signature names
 * the account. The GET only shows the button; the POST acknowledges.
 */
Route::middleware(['signed:relative', 'throttle:60,1'])->group(function (): void {
    Route::get('notices/{notice}/acknowledge/{user}', [NoticeAcknowledgementController::class, 'show'])
        ->whereUlid('user')
        ->name('messaging.notices.acknowledge.show');
    Route::post('notices/{notice}/acknowledge/{user}', [NoticeAcknowledgementController::class, 'store'])
        ->whereUlid('user')
        ->name('messaging.notices.acknowledge.store');
});

/*
 * Routes owned by the Messaging module.
 *
 * This file lives in `routes/web/`, one level deeper than Laravel's default, on
 * purpose: InterNACHI/modular auto-requires every `routes/*.php` with no
 * middleware at all. From here, the module's ServiceProvider is the only thing
 * that loads it, and it always wraps these routes in the `web` group plus —
 * for gateable modules — `ensure-module:messaging` (ADR-0003).
 *
 * So: declare bare routes here. Do not re-apply `web` or the module gate, and
 * never register these routes from routes/web.php.
 */
