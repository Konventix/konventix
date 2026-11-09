<?php

declare(strict_types=1);

namespace Konventix\Admission\Http\Controllers\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Konventix\Admission\Actions\PrintA6Badge;
use Konventix\Admission\Actions\PrintA6Batch;
use Konventix\Admission\Documents\InvalidA6Pdf;
use Konventix\Admission\Http\Controllers\Admin\Concerns\ResolvesConsoleRows;
use Konventix\Admission\Queries\AttendeeEventQuery;
use Konventix\Admission\Queries\AttendeeListQuery;
use Konventix\Admission\Queries\BadgeAdmissionQuery;
use Konventix\Admission\Support\LatestAcceptedCheckIn;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Concerns\HasDataTableQuery;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * The console prints the A6 badge (#759, D-BDG-15, D-BDG-26): one ticket, or
 * a batch for the attendee list's search and filters. Both are GETs that open
 * the PDF inline in the print dialog, as the old console badge did, and both
 * write the ledger as they render. A ticket is found by `BadgeAdmissionQuery`
 * (`print-badge`: 403, then 404 outside the console scope) before anything is
 * written. The batch also needs `check-in-attendees`, because it prints what
 * the list shows.
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
final class A6BadgeController
{
    use HasDataTableQuery;
    use ResolvesConsoleRows;

    public function show(Request $request, string $admission, ActionDispatcher $dispatcher): SymfonyResponse
    {
        $model = $this->resolveAdmission($dispatcher, BadgeAdmissionQuery::class, $admission);

        try {
            /** @var string $bytes */
            $bytes = $dispatcher->dispatch(PrintA6Badge::class, $model, (string) ($request->user() ?? abort(401))->getAuthIdentifier());
        } catch (InvalidA6Pdf $invalid) {
            abort(422, $invalid->getMessage());
        }

        return $this->pdf($bytes, 'badge-'.$model->id.'.pdf');
    }

    /**
     * `scope=pending` prints the tickets the rules give the batch route that
     * have no A6 yet; `scope=listed` prints every ticket the list shows with
     * the current search and filters (the staff's own choice, audited where a
     * rule said no).
     */
    public function batch(Request $request, string $event, ActionDispatcher $dispatcher): SymfonyResponse
    {
        $summary = $this->resolveEvent($dispatcher, AttendeeEventQuery::class, $event);
        $request->validate(['scope' => ['required', 'in:pending,listed']]);

        $filters = $this->resolveFilters($request, AttendeeListQuery::FILTERS);
        $search = $request->filled('search') ? $request->string('search')->toString() : null;
        $sort = $this->resolveSort($request, AttendeeListQuery::LIST_SORTS, AttendeeListQuery::SORT_NAME);
        $day = LatestAcceptedCheckIn::day($summary->brand_id, $summary->event_id, now());

        $pending = $request->string('scope')->toString() === 'pending';

        // `pending` is every ticket of the event whatever the list is narrowed
        // to; `listed` is what the list shows with its search and filters.
        $ids = $pending ? null : $dispatcher->query(AttendeeListQuery::class, $summary, $search, $filters, $sort, $day)
            ->reorder()->limit(PrintA6Batch::LIMIT * 4)->pluck('id')->all();
        $ids = $ids === null ? null : array_values(array_map(strval(...), $ids));

        try {
            /** @var array{bytes: string, count: int} $result */
            $result = $dispatcher->dispatch(PrintA6Batch::class, $summary, $ids, $pending, (string) ($request->user() ?? abort(401))->getAuthIdentifier());
        } catch (InvalidA6Pdf $invalid) {
            abort(422, $invalid->getMessage());
        }

        return $this->pdf($result['bytes'], 'badges-'.$summary->event_id.'.pdf');
    }

    private function pdf(string $bytes, string $name): Response
    {
        return new Response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => sprintf('inline; filename="%s"', $name),
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
