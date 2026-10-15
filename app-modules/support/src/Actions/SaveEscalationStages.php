<?php

declare(strict_types=1);

namespace Konventix\Support\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Compliance\Audit\AuditRecorder;
use Konventix\Platform\Users\UserDirectory;
use Konventix\Support\Escalation\EscalationStage;

/**
 * Replaces an operator's stage list as a whole, in one transaction (design
 * 2026-10-15 §6), the way `SyncEventSponsors` replaces a selection: the
 * position is the order of the list, so a reorder is a save.
 *
 * Stage 1 is immediate and never paused whatever arrives (D-ESC-03/04); every
 * later delay must lie in 5-10 080 minutes. Every member must be an account
 * the directory knows - the id arrives from a browser. A refusal leaves the
 * previous list untouched. Requests already in flight read the new list at
 * their next tick (design §4); nothing is migrated.
 */
final class SaveEscalationStages
{
    public const int MAX_STAGES = 10;

    public function __construct(
        private readonly UserDirectory $directory,
        private readonly AuditRecorder $audit,
    ) {}

    /**
     * @param  list<array{delayMinutes: int, pauseAtNight: bool, userIds: list<string>}>  $stages
     */
    public function handle(string $operatorId, array $stages): void
    {
        if (count($stages) > self::MAX_STAGES) {
            throw ValidationException::withMessages(['stages' => __('At most :max stages.', ['max' => self::MAX_STAGES])]);
        }

        $known = $this->directory->namesFor(array_values(array_unique(array_merge([], ...array_column($stages, 'userIds')))));
        $errors = [];

        foreach ($stages as $index => $stage) {
            if ($index > 0 && ($stage['delayMinutes'] < EscalationStage::MIN_DELAY || $stage['delayMinutes'] > EscalationStage::MAX_DELAY)) {
                $errors["stages.{$index}.delayMinutes"] = __('Choose between :min and :max minutes.', [
                    'min' => EscalationStage::MIN_DELAY,
                    'max' => EscalationStage::MAX_DELAY,
                ]);
            }

            if ($stage['userIds'] === []) {
                $errors["stages.{$index}.userIds"] = __('A stage needs at least one person.');
            } elseif (array_diff($stage['userIds'], array_keys($known)) !== []) {
                $errors["stages.{$index}.userIds"] = __('Pick existing accounts.');
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        DB::transaction(function () use ($operatorId, $stages): void {
            $this->serialise($operatorId);

            DB::table('support_escalation_stages')->where('operator_id', $operatorId)->delete();

            $now = now();

            foreach ($stages as $index => $stage) {
                $id = (string) Str::ulid();

                DB::table('support_escalation_stages')->insert([
                    'id' => $id,
                    'operator_id' => $operatorId,
                    'position' => $index + 1,
                    'delay_minutes' => $index === 0 ? 0 : $stage['delayMinutes'],
                    'pause_at_night' => $index === 0 ? false : $stage['pauseAtNight'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                DB::table('support_escalation_stage_members')->insert(array_map(
                    fn (string $userId): array => ['stage_id' => $id, 'user_id' => $userId],
                    array_values(array_unique($stage['userIds'])),
                ));
            }

            // Inside the transaction: a save that is not audited is rolled back.
            $this->audit->record(
                action: 'support.escalation.saved',
                subjectId: $operatorId,
                context: [
                    'stages' => count($stages),
                    'layout' => implode(' | ', array_map(
                        fn (array $stage): string => $stage['delayMinutes'].'m x'.count($stage['userIds']),
                        $stages,
                    )),
                ],
            );
        });
    }

    /**
     * Two saves of one operator's list must not interleave: both would
     * insert position 1 and one would die on the unique index. A
     * transaction-scoped advisory lock also covers the first save, when
     * there are no rows to lock.
     */
    private function serialise(string $operatorId): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::select('select pg_advisory_xact_lock(hashtext(?))', ['support-escalation:'.$operatorId]);

            return;
        }

        DB::table('support_escalation_stages')->where('operator_id', $operatorId)->lockForUpdate()->get();
    }
}
