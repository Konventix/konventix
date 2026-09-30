<?php

declare(strict_types=1);

namespace Konventix\Admission\Http\Controllers\Admin;

use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Admission\Data\CheckInLogCheckpointData;
use Konventix\Admission\Data\CheckInLogRowData;
use Konventix\Admission\Data\EntranceTabsData;
use Konventix\Admission\Enums\Permission;
use Konventix\Admission\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Queries\CheckInLogQuery;
use Konventix\Platform\Http\Concerns\HasDataTableQuery;

/**
 * Operator console, "Einlass" → Log (entrance PWA design §4.5): every
 * check-in of the event, newest first. The capability comes first (403),
 * then the operator scope (404). The `from` / `to` filters are wall-clock
 * times in the event's timezone.
 */
final class CheckInLogController
{
    use HasDataTableQuery;
    use ScopesToOperator;

    public function index(Request $request, string $event, CheckInLogQuery $query): Response
    {
        Gate::authorize(Permission::ViewCheckInLog->value);

        $summary = $this->findEventSummary($event);
        $zone = $summary->timezone ?? 'UTC';

        $perPage = $this->resolvePerPage($request, default: 25);
        $filters = $this->resolveFilters($request, CheckInLogQuery::FILTERS);
        $checkpoints = Checkpoint::withoutBrandScope()
            ->where('brand_id', $summary->brand_id)->where('event_id', $summary->event_id)
            ->orderBy('name')->get(['id', 'name']);

        // A checkpoint id of another event is simply no filter.
        if ($filters['checkpoint'] !== null && ! $checkpoints->contains('id', $filters['checkpoint'])) {
            $filters['checkpoint'] = null;
        }

        $from = $this->localInstant($request->string('from')->toString(), $zone);
        $to = $this->localInstant($request->string('to')->toString(), $zone);

        return Inertia::render('admin/entrance/Log', [
            'tabs' => EntranceTabsData::ofEvent($summary, 'log'),
            'rows' => $query->handle($summary, $filters, $from, $to, $perPage)
                ->through(fn (object $row): CheckInLogRowData => CheckInLogRowData::ofRow($row)),
            'filters' => $this->currentFilters($request, ['column' => 'scanned_at', 'direction' => 'desc'], $perPage, [
                ...$filters,
                'from' => $from === null ? null : $request->string('from')->toString(),
                'to' => $to === null ? null : $request->string('to')->toString(),
            ]),
            'checkpoints' => $checkpoints->map(fn (Checkpoint $c): CheckInLogCheckpointData => new CheckInLogCheckpointData($c->id, $c->name))->all(),
            'timezone' => $zone,
        ]);
    }

    /** `YYYY-MM-DDTHH:mm` read as wall-clock time in the event's zone, as a UTC instant; null when unparsable. */
    private function localInstant(string $value, string $zone): ?CarbonImmutable
    {
        if ($value === '') {
            return null;
        }

        try {
            return CarbonImmutable::createFromFormat('Y-m-d\TH:i', $value, $zone)?->utc() ?: null;
        } catch (InvalidFormatException) {
            return null;
        }
    }
}
