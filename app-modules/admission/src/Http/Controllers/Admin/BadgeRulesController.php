<?php

declare(strict_types=1);

namespace Konventix\Admission\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Admission\Actions\SaveEventBadgeRules;
use Konventix\Admission\Data\EntranceTabsData;
use Konventix\Admission\Data\EventBadgeRulesData;
use Konventix\Admission\Http\Controllers\Admin\Concerns\ResolvesConsoleRows;
use Konventix\Admission\Labels\BadgeFieldConfig;
use Konventix\Admission\Labels\BadgeRuleBook;
use Konventix\Admission\Queries\BadgeRulesEventQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * Badge rules (#759): the operator's brand rules and the organiser's event
 * overrides. Both go through Actions (ADR-0015): the brand's behind
 * `platform.manage-brands`, the event's behind `admission.manage-badge-rules`
 * with the event found by `BadgeRulesEventQuery` (403, then 404 outside the
 * console scope).
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
final class BadgeRulesController
{
    use ResolvesConsoleRows;

    public function edit(string $event, ActionDispatcher $dispatcher, BadgeRuleBook $book): Response
    {
        $summary = $this->resolveEvent($dispatcher, BadgeRulesEventQuery::class, $event);
        $form = $book->eventForm($summary->brand_id, $summary->event_id);

        return Inertia::render('admin/entrance/BadgeRules', [
            'tabs' => EntranceTabsData::ofEvent($summary, 'badge-rules'),
            'event' => ['id' => $summary->event_id, 'name' => $summary->name ?? $summary->event_id],
            'rules' => $form['rules'],
            'typeNames' => $book->typesOfEvent($summary->brand_id, $summary->event_id),
            'overview' => $book->overview($summary->brand_id, $summary->event_id),
            'brandConfigured' => $form['brandConfigured'],
            'brandFields' => $form['brandFields'],
            'fieldKeys' => BadgeFieldConfig::KEYS,
        ]);
    }

    public function update(string $event, EventBadgeRulesData $data, ActionDispatcher $dispatcher): RedirectResponse
    {
        $summary = $this->resolveEvent($dispatcher, BadgeRulesEventQuery::class, $event);

        $dispatcher->dispatch(SaveEventBadgeRules::class, $summary, $data);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Badge rules saved.')]);

        return back();
    }
}
