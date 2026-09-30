<?php

declare(strict_types=1);

namespace Konventix\Admission\Queries;

use Carbon\CarbonImmutable;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Konventix\Admission\Enums\CheckInResult;
use Konventix\Admission\Models\EventSummary;

/**
 * The console's check-in log of one event (entrance PWA design §4.5): every
 * `check_ins` row whose checkpoint belongs to the event, undone ones
 * included, newest first. A plain query builder on purpose: `check_ins` is
 * brand-owned and the admin host reads no `BrandScope`, so the brand is the
 * explicit first predicate. A token that never resolved to an admission
 * (invalid signature) has no admission to join and is in the log too.
 *
 * @phpstan-type LogRow object{id: string, admission_id: ?string, scanned_at: string, direction: string, result: string, reason_code: ?string, entry_conditions: mixed, conditions_checked: mixed, operator_label: ?string, cancelled_at: ?string, cancelled_by_operator_label: ?string, checkpoint_name: ?string, checkpoint_kind: string, device_label: ?string, cancelled_device_label: ?string, holder_name: ?string, actor_name: ?string, tag_name: ?string, cancel_tag_name: ?string}
 */
final class CheckInLogQuery
{
    /** @var array<string, list<string>|null> */
    public const array FILTERS = ['result' => ['rejected', 'cancelled'], 'checkpoint' => null];

    /**
     * @param  array<string, string|null>  $filters  `result` and `checkpoint`, as `resolveFilters()` returned them
     * @return LengthAwarePaginator<int, LogRow>
     */
    public function handle(EventSummary $event, array $filters, ?CarbonImmutable $from, ?CarbonImmutable $to, int $perPage): LengthAwarePaginator
    {
        $query = DB::table('check_ins')
            ->join('checkpoints as cp', 'cp.id', '=', 'check_ins.checkpoint_id')
            ->leftJoin('entrance_devices as dev', 'dev.id', '=', 'check_ins.device_id')
            ->leftJoin('entrance_devices as cancel_dev', 'cancel_dev.id', '=', 'check_ins.cancelled_by_device_id')
            ->leftJoin('admissions as adm', 'adm.id', '=', 'check_ins.admission_id')
            ->leftJoin('admission_people as holder', 'holder.id', '=', 'adm.holder_user_id')
            ->leftJoin('admission_people as actor', 'actor.id', '=', 'check_ins.actor_user_id')
            ->leftJoin('admission_people as tag', 'tag.id', '=', 'check_ins.operator_user_id')
            ->leftJoin('admission_people as cancel_tag', 'cancel_tag.id', '=', 'check_ins.cancelled_by_operator_user_id')
            ->where('check_ins.brand_id', $event->brand_id)
            ->where('cp.event_id', $event->event_id)
            ->select([
                'check_ins.id', 'check_ins.admission_id', 'check_ins.scanned_at', 'check_ins.direction', 'check_ins.result',
                'check_ins.reason_code', 'check_ins.conditions_checked', 'check_ins.operator_label',
                'check_ins.cancelled_at', 'check_ins.cancelled_by_operator_label', 'adm.entry_conditions',
                'cp.name as checkpoint_name', 'cp.kind as checkpoint_kind',
                'dev.label as device_label', 'cancel_dev.label as cancelled_device_label',
                'holder.display_name as holder_name', 'actor.display_name as actor_name',
                'tag.display_name as tag_name', 'cancel_tag.display_name as cancel_tag_name',
            ])
            ->orderByDesc('check_ins.scanned_at')
            ->orderByDesc('check_ins.id');

        if ($filters['checkpoint'] !== null) {
            $query->where('check_ins.checkpoint_id', $filters['checkpoint']);
        }

        if ($filters['result'] === 'rejected') {
            $query->where('check_ins.result', CheckInResult::Rejected->value);
        }

        if ($filters['result'] === 'cancelled') {
            $query->whereNotNull('check_ins.cancelled_at');
        }

        if ($from !== null) {
            $query->where('check_ins.scanned_at', '>=', $from);
        }

        if ($to !== null) {
            $query->where('check_ins.scanned_at', '<=', $to);
        }

        return $query->paginate($perPage)->withQueryString();
    }
}
