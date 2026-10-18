<?php

declare(strict_types=1);

namespace Konventix\Support\Listeners;

use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Support\Actions\StartEscalation;
use Konventix\Support\Events\SupportRequestOpened;
use Konventix\Support\Models\SupportRequest;

/**
 * The operators' half of `SupportRequestOpened` (design §7): stage 1 of the
 * escalation — at once, or armed for the tick when it has a delay or is
 * inside its night pause. Who stage 1 is — configured people or the fallback
 * — is the Action's business (D-ESC-08).
 *
 * It dispatches `StartEscalation` as `support:escalate-on-open` (ADR-0015),
 * which owns the failure handling: nothing that goes wrong there fails the
 * report, and a stage 1 that never committed is retried by the tick. The
 * dispatcher is resolved in `handle()` (`.ai/rules/listeners.md`).
 */
final class EscalateOnRequestOpened
{
    public function handle(SupportRequestOpened $event): void
    {
        $request = SupportRequest::query()->whereKey($event->requestId)->first();

        if ($request === null) {
            return;
        }

        app(ActionDispatcher::class)
            ->as(Actor::system('support:escalate-on-open'))
            ->dispatch(StartEscalation::class, $request);
    }
}
