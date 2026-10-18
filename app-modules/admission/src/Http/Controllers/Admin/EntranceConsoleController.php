<?php

declare(strict_types=1);

namespace Konventix\Admission\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Konventix\Admission\Http\Controllers\Admin\Concerns\ResolvesConsoleRows;
use Konventix\Admission\Support\EntranceTabs;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * Operator console: the Einlass page of one event (entrance PWA design §4,
 * D-ENT-07, #328). It has no content of its own — each tab is its own page
 * and controller — so this only sends the user to the first tab they may see
 * (`EntranceTabs`, `canQuery()` per tab). A user who may see none reads 403
 * before the event is looked up (the capability comes first, as in every
 * console controller); an event outside their scope, or one Admission has no
 * summary of, reads 404 through the first tab's own event Query.
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
final class EntranceConsoleController
{
    use ResolvesConsoleRows;

    public function index(string $event, ActionDispatcher $dispatcher): RedirectResponse
    {
        $tabs = EntranceTabs::visible();

        abort_if($tabs === [], 403);

        $summary = $this->resolveEvent($dispatcher, EntranceTabs::eventQueryOf($tabs[0]), $event);

        return to_route('admin.events.entrance.'.$tabs[0], $summary->event_id);
    }
}
