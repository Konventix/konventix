<?php

declare(strict_types=1);

namespace Konventix\Admission\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Admission\Actions\SaveEventBadgeRules;
use Konventix\Admission\Actions\SetEventBadgePdf;
use Konventix\Admission\Data\EntranceTabsData;
use Konventix\Admission\Data\EventBadgeRulesData;
use Konventix\Admission\Http\Controllers\Admin\Concerns\ResolvesConsoleRows;
use Konventix\Admission\Labels\BadgeFieldConfig;
use Konventix\Admission\Labels\BadgeRuleBook;
use Konventix\Admission\Queries\BadgeRulesEventQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Media\MediaUploadRules;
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
            'document' => $book->documentOf($summary->brand_id, $summary->event_id),
            'withoutRules' => config('admission.badges.without_rules') === 'off' ? 'off' : 'today',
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

    /**
     * The event's own A6 badge PDF (#759, D-BDG-14): it goes before the
     * brand's. A bad file answers 422 with the reason.
     */
    public function pdf(Request $request, string $event, ActionDispatcher $dispatcher): RedirectResponse
    {
        $summary = $this->resolveEvent($dispatcher, BadgeRulesEventQuery::class, $event);
        $validated = $request->validate(['file' => ['required', 'file', 'mimes:pdf', 'max:'.MediaUploadRules::MAX_KILOBYTES]]);

        $dispatcher->dispatch(SetEventBadgePdf::class, $summary, $validated['file'], (string) $request->user()?->getAuthIdentifier());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Badge PDF saved.')]);

        return back();
    }

    public function removePdf(Request $request, string $event, ActionDispatcher $dispatcher): RedirectResponse
    {
        $summary = $this->resolveEvent($dispatcher, BadgeRulesEventQuery::class, $event);

        $dispatcher->dispatch(SetEventBadgePdf::class, $summary, null, (string) $request->user()?->getAuthIdentifier());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Badge PDF removed.')]);

        return back();
    }
}
