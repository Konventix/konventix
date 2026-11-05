<?php

declare(strict_types=1);

namespace Konventix\Event\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Konventix\Event\Actions\AnnounceEvent;
use Konventix\Event\Actions\ArchiveEvent;
use Konventix\Event\Actions\CancelEvent;
use Konventix\Event\Actions\ConcludeEvent;
use Konventix\Event\Actions\PublishEvent;
use Konventix\Event\Actions\StartEvent;
use Konventix\Event\Actions\UndoStartEvent;
use Konventix\Event\Actions\UnpublishEvent;
use Konventix\Event\Queries\EventsAdminQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * Operator console: lifecycle transitions as one endpoint per Action
 * (ADR-0029). Controllers translate HTTP ↔ Actions, nothing more — every
 * guard lives in the Action; an illegal transition surfaces as its
 * domain exception, not silent state.
 *
 * ADR-0015 (step 3 addendum R19): the event is found through
 * `EventsAdminQuery` (`event.view-events`, console scope), then the Action
 * is dispatched — it checks its own capability (`publish-event`,
 * `cancel-event`, `archive-event`).
 */
class EventLifecycleController
{
    public function announce(string $event, ActionDispatcher $dispatcher, ConsoleScope $scope): RedirectResponse
    {
        return $this->transition(AnnounceEvent::class, $event, __('Event announced.'), $dispatcher, $scope);
    }

    public function publish(string $event, ActionDispatcher $dispatcher, ConsoleScope $scope): RedirectResponse
    {
        return $this->transition(PublishEvent::class, $event, __('Event published.'), $dispatcher, $scope);
    }

    public function unpublish(string $event, ActionDispatcher $dispatcher, ConsoleScope $scope): RedirectResponse
    {
        return $this->transition(UnpublishEvent::class, $event, __('Event unpublished.'), $dispatcher, $scope);
    }

    public function start(string $event, ActionDispatcher $dispatcher, ConsoleScope $scope): RedirectResponse
    {
        return $this->transition(StartEvent::class, $event, __('Event started.'), $dispatcher, $scope);
    }

    public function undoStart(string $event, ActionDispatcher $dispatcher, ConsoleScope $scope): RedirectResponse
    {
        return $this->transition(UndoStartEvent::class, $event, __('Event start undone.'), $dispatcher, $scope);
    }

    public function conclude(string $event, ActionDispatcher $dispatcher, ConsoleScope $scope): RedirectResponse
    {
        return $this->transition(ConcludeEvent::class, $event, __('Event concluded.'), $dispatcher, $scope);
    }

    public function cancel(Request $request, string $event, ActionDispatcher $dispatcher, ConsoleScope $scope): RedirectResponse
    {
        $reason = $request->validate(['reason_code' => ['required', 'string', 'max:64']])['reason_code'];

        return $this->transition(CancelEvent::class, $event, __('Event cancelled.'), $dispatcher, $scope, $reason);
    }

    public function archive(string $event, ActionDispatcher $dispatcher, ConsoleScope $scope): RedirectResponse
    {
        return $this->transition(ArchiveEvent::class, $event, __('Event archived.'), $dispatcher, $scope);
    }

    /**
     * @param  class-string  $action
     */
    private function transition(string $action, string $event, string $message, ActionDispatcher $dispatcher, ConsoleScope $scope, mixed ...$arguments): RedirectResponse
    {
        $model = $dispatcher->query(EventsAdminQuery::class, $scope->brandIds())->whereKey($event)->firstOrFail();

        $dispatcher->dispatch($action, $model, ...$arguments);

        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }
}
