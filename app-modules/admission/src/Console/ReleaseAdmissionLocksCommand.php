<?php

declare(strict_types=1);

namespace Konventix\Admission\Console;

use Illuminate\Console\Command;
use Konventix\Admission\Actions\ReleaseAdmissionLocks;
use Konventix\Admission\Models\AdmissionLock;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;

/**
 * The operator's repair for a ticket lock its origin never gave up (ADR-0085,
 * #596): the ticket page says "Locked by …", but the entry or order behind it
 * is gone and no `AdmissionLockReleased` will ever come. Admission cannot ask
 * the origin module whether its record still exists (ADR-0004), so nothing
 * reaps such a lock by itself; this lists the locks of one ticket and releases
 * them through the same Action the origin's release runs, so each is announced
 * as `AdmissionUnlocked` with reason `released` — which tells the origin there
 * is nothing to do. Check with the origin first: a lock whose record still
 * stands is released all the same, and that record stops protecting its
 * ticket. `--dry-run` lists without releasing.
 *
 * Dispatched as `admission:unlock`, the actor of the origin's own release.
 */
final class ReleaseAdmissionLocksCommand extends Command
{
    protected $signature = 'admission:release-locks
        {admission : The ticket (admission ULID) whose locks to release}
        {--origin= : Only the locks of this origin module}
        {--reference= : Only the locks of this reference (ULID)}
        {--dry-run : List the locks without releasing them}';

    protected $description = 'List and release the ticket locks of one admission whose origin never released them (ADR-0085)';

    public function handle(ActionDispatcher $dispatcher): int
    {
        $admissionId = (string) $this->argument('admission');
        $origin = $this->option('origin');
        $reference = $this->option('reference');

        $locks = AdmissionLock::withoutBrandScope()
            ->where('admission_id', $admissionId)
            ->when(is_string($origin) && $origin !== '', fn ($query) => $query->where('origin_module', $origin))
            ->when(is_string($reference) && $reference !== '', fn ($query) => $query->where('reference_id', $reference))
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        if ($locks->isEmpty()) {
            $this->components->info("Admission [{$admissionId}] has no matching locks.");

            return self::SUCCESS;
        }

        $this->table(
            ['Lock', 'Origin', 'Reason', 'Reference', 'Label', 'Locked at'],
            $locks->map(static fn (AdmissionLock $lock): array => [
                $lock->id,
                $lock->origin_module,
                $lock->reason,
                $lock->reference_id,
                $lock->label,
                $lock->created_at?->toIso8601String() ?? '',
            ])->all(),
        );

        if ($this->option('dry-run') === true) {
            $this->components->info("Dry run: {$locks->count()} lock(s) left in place.");

            return self::SUCCESS;
        }

        $system = $dispatcher->as(Actor::system('admission:unlock'));
        $released = 0;

        foreach ($locks as $lock) {
            $released += (int) $system->dispatch(
                ReleaseAdmissionLocks::class,
                brandId: $lock->brand_id,
                originModule: $lock->origin_module,
                referenceId: $lock->reference_id,
                admissionId: $lock->admission_id,
            );
        }

        $this->components->info("Released {$released} lock(s); each origin module hears AdmissionUnlocked (released).");

        return self::SUCCESS;
    }
}
