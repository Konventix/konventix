<?php

declare(strict_types=1);

namespace Konventix\Support\Listeners;

use Illuminate\Support\Facades\Log;
use Konventix\Support\Actions\EscalateSupportRequest;
use Konventix\Support\Events\SupportRequestOpened;
use Konventix\Support\Models\SupportRequest;
use Throwable;

/**
 * The operators' half of `SupportRequestOpened` (design §7): stage 1 of the
 * escalation, immediately. Who stage 1 is - configured people or the
 * fallback - is the Action's business (D-ESC-08); this listener replaced
 * `NotifyOperatorsOnRequestOpened` and its inline copy of the recipient rule.
 *
 * Nothing that goes wrong here may fail the report, so a failure is logged
 * and swallowed. The Action is resolved in `handle()` (`.ai/rules/listeners.md`).
 */
final class EscalateOnRequestOpened
{
    public function handle(SupportRequestOpened $event): void
    {
        $request = SupportRequest::query()->whereKey($event->requestId)->first();

        if ($request === null) {
            return;
        }

        try {
            app(EscalateSupportRequest::class)->handle($request, 1);
        } catch (Throwable $exception) {
            Log::error('Escalating a new support request failed.', [
                'request_id' => $event->requestId,
                'reason' => $exception->getMessage(),
            ]);
        }
    }
}
