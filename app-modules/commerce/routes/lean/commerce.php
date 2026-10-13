<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Konventix\Commerce\Http\Controllers\WaitingRoomController;

// The waiting room's five-second poll (0.24.2 A1). Same URL, name and JSON as
// before, but in the `lean` group: no session, CSRF, Inertia or locale.
// Behind its own feature exactly like the holding page (routes/web/commerce.php).
Route::middleware(['ensure-feature:commerce:waiting-room'])->group(function (): void {
    Route::get('/waiting-room/status', [WaitingRoomController::class, 'status'])->name('commerce.waiting-room.status');
});
