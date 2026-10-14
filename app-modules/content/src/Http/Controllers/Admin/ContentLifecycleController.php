<?php

declare(strict_types=1);

namespace Konventix\Content\Http\Controllers\Admin;

use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Konventix\Content\Actions\ArchiveEntry;
use Konventix\Content\Actions\PublishEntry;
use Konventix\Content\Actions\UnpublishEntry;
use Konventix\Content\Models\ContentEntry;
use Konventix\Content\Queries\PublishableEntriesQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * One endpoint per lifecycle Action — the Actions own every guard and every
 * emitted event, so this controller only translates HTTP into a call.
 *
 * Everything here needs `PublishEntries`, not `ManageEntries`: Content splits
 * authoring from publishing on purpose, so an author can write an entry that
 * an editor has to release. Archiving counts as publishing because it takes a
 * live entry off the site.
 *
 * Publishing with a future `publishedAt` produces `Scheduled`, not
 * `Published` — that is `PublishEntry`'s decision, and the console shows
 * whichever state came back rather than assuming.
 *
 * `publishedAt` arrives as an ISO-8601 instant with an offset, because a
 * `datetime-local` control speaks wall clock and nothing else: the editor's
 * browser resolves what they typed against their own zone before sending
 * (#246, the shape #202 and #237 settled). Parsing it in
 * `config('app.timezone')` is what made an editor in Berlin who typed 22:00
 * schedule for midnight.
 */
class ContentLifecycleController
{
    public function publish(Request $request, string $entry, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->find($dispatcher, $entry);

        $validated = $request->validate([
            'publishedAt' => ['nullable', 'date'],
            // Unticked "Notify" publishes an announcement silently.
            'notify' => ['sometimes', 'boolean'],
        ]);
        $submitted = $validated['publishedAt'] ?? null;

        // Parsed here, normalised to UTC by `PublishEntry`: the Action owns
        // the transition and therefore the invariant that the zone-less
        // column holds UTC (#246).
        $at = is_string($submitted) && $submitted !== ''
            ? CarbonImmutable::parse($submitted)
            : null;

        /** @var ContentEntry $published */
        $published = $dispatcher->dispatch(PublishEntry::class, $model, $at, $request->boolean('notify', true));

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $published->state->value === 'scheduled'
                ? __('Entry scheduled.')
                : __('Entry published.'),
        ]);

        return back();
    }

    public function unpublish(string $entry, ActionDispatcher $dispatcher): RedirectResponse
    {
        $dispatcher->dispatch(UnpublishEntry::class, $this->find($dispatcher, $entry));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Entry unpublished.')]);

        return back();
    }

    public function archive(string $entry, ActionDispatcher $dispatcher): RedirectResponse
    {
        $dispatcher->dispatch(ArchiveEntry::class, $this->find($dispatcher, $entry));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Entry archived.')]);

        return back();
    }

    /**
     * Through the Query, whose capability is the lifecycle's (`PublishEntries`):
     * an author who may edit but not publish is told 403 here, before any 404.
     */
    private function find(ActionDispatcher $dispatcher, string $entry): ContentEntry
    {
        /** @var ContentEntry */
        return $dispatcher->query(PublishableEntriesQuery::class, app(ConsoleScope::class)->brandIds())->findOrFail($entry);
    }
}
