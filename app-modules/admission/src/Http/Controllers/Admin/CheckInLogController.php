<?php

declare(strict_types=1);

namespace Konventix\Admission\Http\Controllers\Admin;

use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Admission\Data\CheckInLogCheckpointData;
use Konventix\Admission\Data\CheckInLogRowData;
use Konventix\Admission\Data\EntranceTabsData;
use Konventix\Admission\Data\EventDoorCheckData;
use Konventix\Admission\Http\Controllers\Admin\Concerns\ResolvesConsoleRows;
use Konventix\Admission\Lookups\EntranceLookups;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Queries\CheckInLogEventQuery;
use Konventix\Admission\Queries\CheckInLogQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Concerns\HasDataTableQuery;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * Operator console, "Einlass" → Log (entrance PWA design §4.5): every
 * check-in of the event, newest first. The event is read through
 * `CheckInLogEventQuery` (403 without `view-check-in-log`, then 404 outside
 * the console scope), the rows through `CheckInLogQuery`; the checkpoint
 * filter and the door-check labels hang off the event (`EntranceLookups`).
 * The `from` / `to` filters are wall-clock times in the event's timezone.
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
final class CheckInLogController
{
    use HasDataTableQuery;
    use ResolvesConsoleRows;

    public function index(Request $request, string $event, ActionDispatcher $dispatcher, EntranceLookups $lookups): Response
    {
        $summary = $this->resolveEvent($dispatcher, CheckInLogEventQuery::class, $event);
        $zone = $summary->timezone ?? 'UTC';

        $perPage = $this->resolvePerPage($request, default: 25);
        $filters = $this->resolveFilters($request, CheckInLogQuery::FILTERS);
        $checkpoints = $lookups->checkpoints($summary);

        // A checkpoint id of another event is simply no filter.
        if ($filters['checkpoint'] !== null && ! $checkpoints->contains('id', $filters['checkpoint'])) {
            $filters['checkpoint'] = null;
        }

        $eventLabels = collect(EventDoorCheckData::ofProfile($lookups->profile($summary)))->pluck('label', 'key')->all();

        $from = $this->localInstant($request->string('from')->toString(), $zone);
        $to = $this->localInstant($request->string('to')->toString(), $zone, endOfMinute: true);

        return Inertia::render('admin/entrance/Log', [
            'tabs' => EntranceTabsData::ofEvent($summary, 'log'),
            'rows' => $dispatcher->query(CheckInLogQuery::class, $summary, $filters, $from, $to)
                ->paginate($perPage)
                ->withQueryString()
                ->through(fn (CheckIn $row): CheckInLogRowData => CheckInLogRowData::ofCheckIn($row, $eventLabels)),
            'filters' => $this->currentFilters($request, ['column' => 'scanned_at', 'direction' => 'desc'], $perPage, [
                ...$filters,
                'from' => $from === null ? null : $request->string('from')->toString(),
                'to' => $to === null ? null : $request->string('to')->toString(),
            ]),
            'checkpoints' => $checkpoints->map(fn (Checkpoint $c): CheckInLogCheckpointData => new CheckInLogCheckpointData($c->id, $c->name))->all(),
            'timezone' => $zone,
        ]);
    }

    /** `YYYY-MM-DDTHH:mm` read as wall-clock time in the event's zone, as a UTC instant; null when unparsable or out of range. */
    private function localInstant(string $value, string $zone, bool $endOfMinute = false): ?CarbonImmutable
    {
        if ($value === '') {
            return null;
        }

        try {
            $local = CarbonImmutable::createFromFormat('Y-m-d\TH:i', $value, $zone);
        } catch (InvalidFormatException) {
            return null;
        }

        // Overflow ("2026-13-45T99:99") is rolled over rather than refused; a
        // round trip that does not give the input back means it was not a time.
        if (! $local instanceof CarbonImmutable || $local->format('Y-m-d\TH:i') !== $value) {
            return null;
        }

        // `to` is inclusive of its whole minute.
        return ($endOfMinute ? $local->endOfMinute() : $local)->utc();
    }
}
