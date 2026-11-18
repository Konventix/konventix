<?php

declare(strict_types=1);

namespace Konventix\Admission\Support;

use Illuminate\Database\Eloquent\Collection;
use Konventix\Admission\Enums\BadgeMedium;
use Konventix\Admission\Enums\LabelJobStatus;
use Konventix\Admission\Labels\BadgePolicy;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\BadgeIssuance;
use Konventix\Admission\Models\LabelJob;

/**
 * Which tickets of the attendee list a label batch prints for (#801): the
 * list's own ids in the list's own order, narrowed to valid tickets (the
 * single validity authority, as for the reprint) and, for "missing only", to
 * those without a label in the badge ledger, without a label job still open
 * and whose rules give a label at all (the first-label logic's notion, D-BDG-01
 * and D-BDG-16). One place, so the dialog's count is the number the print
 * queues.
 */
final class LabelBatchTargets
{
    /** At most this many labels per batch, as the A6 batch (#759): one request stays a request. */
    public const int LIMIT = 300;

    /**
     * @param  list<string>  $orderedIds  the list's ticket ids, in its order
     * @return Collection<int, Admission> at most `$limit`, in the order of `$orderedIds`
     */
    public function select(string $brandId, string $eventId, array $orderedIds, bool $onlyMissing, int $limit = self::LIMIT): Collection
    {
        /** @var Collection<int, Admission> $picked */
        $picked = new Collection;

        if ($orderedIds === []) {
            return $picked;
        }

        $rows = Admission::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('event_id', $eventId)
            ->whereIn('id', $orderedIds);

        if ($onlyMissing) {
            $rows->whereNotIn('id', BadgeIssuance::withoutBrandScope()
                ->select('admission_id')
                ->where('brand_id', $brandId)
                ->where('medium', BadgeMedium::Label->value))
                ->whereNotIn('id', LabelJob::withoutBrandScope()
                    ->select('admission_id')
                    ->where('brand_id', $brandId)
                    ->where('medium', BadgeMedium::Label->value)
                    ->whereIn('status', [LabelJobStatus::Pending->value, LabelJobStatus::Fetched->value])
                    ->whereNotNull('admission_id'));
        }

        $byId = $rows->get()->keyBy('id');
        $validity = new EvaluateAdmissionValidity;
        $policy = app(BadgePolicy::class);

        foreach ($orderedIds as $id) {
            $admission = $byId->get($id);

            if ($admission === null || ! $validity->handle($admission) || ($onlyMissing && ! $policy->labelFor($admission))) {
                continue;
            }

            $picked->push($admission);

            if ($picked->count() >= $limit) {
                break;
            }
        }

        return $picked;
    }
}
