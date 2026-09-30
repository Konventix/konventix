<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Admin;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;
use Konventix\Platform\Realtime\OperatorReverbApp;

/**
 * Channel authorisation for the operator console (#374, D-RVB-04). The
 * framework's `/broadcasting/auth` runs with the `web` group only and signs
 * with whichever brand application is ambient; this route sits in the admin
 * group, so the operator host, the signed-in user and `ConsoleScope` are
 * resolved before a channel's `join()` runs, and the answer is signed with
 * the operator console's own application. Only the channels registered on
 * that connection (`routes/channels.php`) can be joined here.
 *
 * Mirrors `Illuminate\Broadcasting\BroadcastController::authenticate()`.
 */
final class ConsoleBroadcastAuthController
{
    public function __invoke(Request $request): mixed
    {
        abort_unless(config()->has('broadcasting.connections.'.OperatorReverbApp::CONNECTION), 404);

        if ($request->hasSession()) {
            $request->session()->reflash();
        }

        return Broadcast::connection(OperatorReverbApp::CONNECTION)->auth($request);
    }
}
