<?php

declare(strict_types=1);

namespace Konventix\Admission\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Konventix\Admission\Actions\CollapseCrewAdmissions;
use Konventix\Admission\Actions\IssueCrewAdmission;
use Konventix\Admission\Actions\ReleaseLocksOfRevokedAdmission;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;

/**
 * The Admission half of the data migration behind the crew list (#661,
 * D-CRW-01): crew tickets lose the window #134 gave them, and a person who holds
 * several crew tickets of one event (one per shift) keeps one, the rest are
 * revoked ({@see CollapseCrewAdmissions} says which stays and why).
 *
 * **Why a command and not a migration:** the operator cannot see production
 * data, and this changes it in a way no rollback undoes (revoked tickets). The
 * command says what it would do first (`--dry-run`: the same work inside a
 * transaction it rolls back, so the numbers are the real ones), runs after the
 * deploy at a time of the operator's choosing, and is safe to interrupt and run
 * again. A migration would run it blind on every deploy and every fresh
 * database. Until it has run, nothing breaks: tickets that still carry a window
 * keep enforcing it, and {@see IssueCrewAdmission}
 * clears it for any person Staffing announces meanwhile.
 *
 * Safe at any size: it walks the people who need work in keyset pages of
 * `--chunk`, one transaction per person, never loading the table. Idempotent:
 * a person who is done drops out of the selection. It sends nothing to
 * anybody: the only events are `AdmissionRevoked` for the duplicates, which
 * projections listen to (no mail, no notice). Nothing is deleted.
 *
 * The release of a revoked duplicate's ticket locks is a listener that runs
 * after the commit of the person's transaction. If it throws, the duplicate is
 * revoked and the person no longer needs work, so the selection would never
 * return to them: a second pass therefore also selects revoked crew tickets
 * that still hold a lock and releases those ({@see ReleaseLocksOfRevokedAdmission}
 * is idempotent), so a re-run finishes what a failed one began.
 */
final class NormalizeCrewTicketsCommand extends Command
{
    protected $signature = 'admission:normalize-crew-tickets
        {--dry-run : Do the work, report it, and roll every change back}
        {--brand= : Only this brand id}
        {--event= : Only this event id}
        {--chunk=200 : People per page}';

    protected $description = 'Give every crew member one whole-event crew ticket: clear shift windows and revoke duplicate crew tickets (#661)';

    public function handle(ActionDispatcher $dispatcher): int
    {
        $dry = (bool) $this->option('dry-run');
        $chunk = max(1, (int) $this->option('chunk'));
        $system = $dispatcher->as(Actor::system('admission:crew-normalize'));
        $after = null;
        $totals = ['people' => 0, 'windows_cleared' => 0, 'duplicates_revoked' => 0, 'labels_carried' => 0, 'checked_in_duplicates' => 0, 'locks_released' => 0];
        $lockedLosers = [];

        do {
            $people = $this->page($after, $chunk);

            foreach ($people as $person) {
                $after = [$person->brand_id, $person->event_id, $person->holder_user_id];

                DB::beginTransaction();

                try {
                    $checkedIn = $this->checkedInDuplicates($person->brand_id, $person->event_id, $person->holder_user_id);
                    $result = $system->dispatch(CollapseCrewAdmissions::class, $person->brand_id, $person->event_id, $person->holder_user_id);
                    $dry ? DB::rollBack() : DB::commit();
                } catch (\Throwable $e) {
                    DB::rollBack();

                    throw $e;
                }

                $totals['people']++;
                $totals['windows_cleared'] += $result->windowCleared ? 1 : 0;
                $totals['duplicates_revoked'] += count($result->revokedIds);
                $totals['labels_carried'] += $result->labelsCarriedOver;
                $totals['checked_in_duplicates'] += $checkedIn;

                foreach ($result->lockedRevokedIds as $lockedId) {
                    $lockedLosers[] = "{$lockedId} (event {$person->event_id}, person {$person->holder_user_id})";
                }
            }
        } while ($people->count() === $chunk);

        $totals['locks_released'] = $this->releaseOrphanedLocks($system, $dry);

        $verb = $dry ? 'Would handle' : 'Handled';
        $this->components->info("{$verb} {$totals['people']} crew member(s): {$totals['windows_cleared']} window(s) cleared, {$totals['duplicates_revoked']} duplicate ticket(s) revoked, {$totals['labels_carried']} printed label(s) carried to the surviving ticket.");

        if ($totals['checked_in_duplicates'] > 0) {
            $this->components->warn("{$totals['checked_in_duplicates']} person(s) had a check-in on a ticket that was not the one kept, or on more than one.");
        }

        if ($lockedLosers !== []) {
            $this->components->warn(count($lockedLosers).' revoked duplicate ticket(s) held a ticket lock, so that person\'s tournament entry is released and cannot be undone by a re-run: '.implode('; ', $lockedLosers).'.');
        }

        if ($totals['locks_released'] > 0) {
            $this->components->info("{$totals['locks_released']} lock(s) of tickets revoked earlier {$this->verb($dry)} released (a release that failed after its commit).");
        }

        if ($dry) {
            $this->components->info('Dry run: nothing was changed.');
        }

        return self::SUCCESS;
    }

    private function verb(bool $dry): string
    {
        return $dry ? 'would be' : 'were';
    }

    /**
     * Releases the locks that revoked crew tickets still hold, the retry of a
     * release that threw after its commit. One transaction per ticket; a dry
     * run rolls it back.
     *
     * @return int locks removed
     */
    private function releaseOrphanedLocks(ActionDispatcher $system, bool $dry): int
    {
        $released = 0;

        $ids = DB::table('admissions')
            ->whereNull('registration_id')
            ->where('state', AdmissionState::Revoked->value)
            ->whereIn('id', DB::table('admission_locks')->select('admission_id'))
            ->when($this->option('brand'), fn ($query, $brand) => $query->where('brand_id', $brand))
            ->when($this->option('event'), fn ($query, $event) => $query->where('event_id', $event))
            ->orderBy('id')
            ->pluck('id');

        foreach ($ids as $id) {
            DB::beginTransaction();

            try {
                $released += (int) $system->dispatch(ReleaseLocksOfRevokedAdmission::class, (string) $id, CollapseCrewAdmissions::REASON_DUPLICATE);
                $dry ? DB::rollBack() : DB::commit();
            } catch (\Throwable $e) {
                DB::rollBack();

                throw $e;
            }
        }

        return $released;
    }

    /**
     * The next people who need work, after the last one done: more than one live
     * crew ticket for an event, or a window on one.
     *
     * @param  array{0: string, 1: string, 2: string}|null  $after
     * @return Collection<int, \stdClass>
     */
    private function page(?array $after, int $chunk)
    {
        return DB::table('admissions')
            ->select('brand_id', 'event_id', 'holder_user_id')
            ->whereNull('registration_id')
            ->whereNotNull('holder_user_id')
            ->whereIn('state', [AdmissionState::Issued->value, AdmissionState::Assigned->value])
            ->when($this->option('brand'), fn ($query, $brand) => $query->where('brand_id', $brand))
            ->when($this->option('event'), fn ($query, $event) => $query->where('event_id', $event))
            ->when($after !== null, fn ($query) => $query->whereRaw('(brand_id, event_id, holder_user_id) > (?, ?, ?)', $after))
            ->groupBy('brand_id', 'event_id', 'holder_user_id')
            ->havingRaw('count(*) > 1 or bool_or(valid_from is not null or valid_until is not null)')
            ->orderBy('brand_id')->orderBy('event_id')->orderBy('holder_user_id')
            ->limit($chunk)
            ->get();
    }

    /**
     * 1 when the person's live tickets have a standing check-in on any ticket
     * (the survivor may then differ from the one they scanned), else 0. Only
     * worth saying for people who hold several.
     */
    private function checkedInDuplicates(string $brandId, string $eventId, string $userId): int
    {
        $ids = DB::table('admissions')
            ->whereNull('registration_id')
            ->where('brand_id', $brandId)->where('event_id', $eventId)->where('holder_user_id', $userId)
            ->whereIn('state', [AdmissionState::Issued->value, AdmissionState::Assigned->value])
            ->pluck('id');

        if ($ids->count() < 2) {
            return 0;
        }

        return DB::table('check_ins')->whereIn('admission_id', $ids)->where('direction', 'in')->where('result', 'accepted')->whereNull('cancelled_at')->exists() ? 1 : 0;
    }
}
