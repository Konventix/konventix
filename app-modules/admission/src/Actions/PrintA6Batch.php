<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use BackedEnum;
use Illuminate\Database\Eloquent\Collection;
use Konventix\Admission\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Admission\Documents\A6BadgeSource;
use Konventix\Admission\Documents\InvalidA6Pdf;
use Konventix\Admission\Enums\BadgeMedium;
use Konventix\Admission\Enums\BadgeRoute;
use Konventix\Admission\Enums\Permission;
use Konventix\Admission\Events\AdmissionActionRecorded;
use Konventix\Admission\Labels\BadgePolicy;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\BadgeIssuance;
use Konventix\Admission\Models\EventSummary;
use Konventix\Admission\Support\EvaluateAdmissionValidity;
use Konventix\Admission\Support\RecordBadgeIssuance;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * The batch print of A6 badges from the console (#759, D-BDG-15, D-BDG-25):
 * one PDF, one copy per ticket, front and back, ready for a duplex printer,
 * and one ledger line per ticket (route batch). The tickets are those the
 * caller chose, narrowed to this event and to valid ones; with `$onlyPending`
 * only those whose rules give the batch route and that have no A6 yet (the
 * "everyone who still lacks one" print), otherwise all of them, which is the
 * staff's own choice and audited when a ticket's rule says no (D-BDG-26).
 * At most `LIMIT` per print, so one request stays a request.
 *
 * Returns the PDF bytes and the number of tickets in it; nothing is stored.
 */
final class PrintA6Batch implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;

    public const int LIMIT = 300;

    public static function capability(): BackedEnum
    {
        return Permission::PrintBadge;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    /**
     * @param  list<string>|null  $admissionIds  the chosen tickets, or null for every ticket of the event
     * @return array{bytes: string, count: int}
     *
     * @throws InvalidA6Pdf
     */
    public function handle(EventSummary $event, ?array $admissionIds, bool $onlyPending, ?string $issuedByUserId): array
    {
        $policy = app(BadgePolicy::class);
        $validity = new EvaluateAdmissionValidity;

        $query = Admission::withoutBrandScope()
            ->where('brand_id', $event->brand_id)
            ->where('event_id', $event->event_id);

        if ($admissionIds !== null) {
            $query->whereIn('id', $admissionIds);
        }

        if ($onlyPending) {
            $query->whereNotIn('id', BadgeIssuance::withoutBrandScope()
                ->select('admission_id')
                ->where('brand_id', $event->brand_id)
                ->where('medium', BadgeMedium::A6->value));
        }

        /** @var Collection<int, Admission> $tickets */
        $tickets = new Collection;

        foreach ($query->lazyById(200) as $admission) {
            if (! $validity->handle($admission) || ($onlyPending && ! $policy->a6Allows($admission, BadgeRoute::Batch))) {
                continue;
            }

            $tickets->push($admission);

            if ($tickets->count() >= self::LIMIT) {
                break;
            }
        }

        // The PDF is the event's, else the brand's: the same for every ticket
        // of the event, so the batch is one file.
        $source = app(A6BadgeSource::class);
        $first = $tickets->first();
        $mediaId = $first === null ? null : $source->mediaIdFor($first);

        if ($first === null || $mediaId === null) {
            throw new InvalidA6Pdf(__('There is no ticket to print a badge for, or no A6 badge PDF is uploaded.'));
        }

        $bytes = $source->copies($first, $mediaId, $tickets->count());
        $ledger = app(RecordBadgeIssuance::class);
        $against = 0;

        foreach ($tickets as $admission) {
            $ledger->handle($admission, BadgeMedium::A6, BadgeRoute::Batch, $mediaId, $issuedByUserId);

            if (! $policy->a6For($admission)['enabled']) {
                $against++;
            }
        }

        $count = $tickets->count();

        AfterCommit::dispatch(new AdmissionActionRecorded('admission.a6-batch-printed', $event->event_id, $event->brand_id, [
            'count' => $count,
            'only_pending' => $onlyPending,
            'against_rule' => $against,
        ]));

        return ['bytes' => $bytes, 'count' => $count];
    }
}
