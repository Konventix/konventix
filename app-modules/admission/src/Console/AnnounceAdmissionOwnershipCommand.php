<?php

declare(strict_types=1);

namespace Konventix\Admission\Console;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Konventix\Admission\Events\AdmissionOwnershipAnnounced;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Support\TicketReference;

/**
 * Re-emits `AdmissionOwnershipAnnounced` for every admission, so Resources
 * can fill `resource_admissions` for rows that predate that read model
 * (#292). Same shape as `registration:announce-ownership`, and the same
 * rule: only a projection listens, so running it any number of times
 * changes nothing once every row has been projected.
 *
 * It also carries each admission's first standing `in` scan (#720), which is
 * how Commerce's `commerce_checked_in_admissions` — the read model that blocks
 * a refund of a used ticket — is rebuilt after `konventix:reconcile` reports it
 * contradicting Admission.
 */
final class AnnounceAdmissionOwnershipCommand extends Command
{
    protected $signature = 'admission:announce-ownership {--chunk=500 : Admissions per database round trip}';

    protected $description = 'Re-emit AdmissionOwnershipAnnounced for every admission so Resources can backfill its admission read model';

    public function handle(): int
    {
        $chunk = max(1, (int) $this->option('chunk'));
        $announced = 0;

        Admission::withoutBrandScope()
            ->orderBy('id')
            ->chunkById($chunk, function (Collection $admissions) use (&$announced): void {
                $firstScans = $this->firstScans(array_values($admissions->map(fn (Admission $admission): string => $admission->id)->all()));

                /** @var Admission $admission */
                foreach ($admissions as $admission) {
                    event(new AdmissionOwnershipAnnounced(
                        admissionId: $admission->id,
                        registrationId: $admission->registration_id,
                        eventId: $admission->event_id,
                        brandId: $admission->brand_id,
                        holderUserId: $admission->holder_user_id,
                        buyerUserId: $admission->buyer_user_id,
                        state: $admission->state->value,
                        ticketReference: TicketReference::of($admission->id),
                        issuedAt: $admission->created_at->toIso8601String(),
                        firstCheckedInAt: $firstScans[$admission->id] ?? null,
                    ));
                    $announced++;
                }
            });

        $this->components->info("Announced ownership for {$announced} admission(s).");

        return self::SUCCESS;
    }

    /**
     * @param  list<string>  $admissionIds
     * @return array<string, string> admission id => ISO-8601 instant
     */
    private function firstScans(array $admissionIds): array
    {
        $scans = [];

        $rows = CheckIn::withoutBrandScope()
            ->whereIn('admission_id', $admissionIds)
            ->where('direction', 'in')
            ->standing()
            ->groupBy('admission_id')
            ->selectRaw('admission_id, min(scanned_at) as first_scan')
            ->get();

        foreach ($rows as $row) {
            $scans[(string) $row->getAttribute('admission_id')] = CarbonImmutable::parse((string) $row->getAttribute('first_scan'))->toIso8601String();
        }

        return $scans;
    }
}
