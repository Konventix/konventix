<?php

declare(strict_types=1);

namespace Konventix\Support\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Compliance\Audit\AuditRecorder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Permissions\RoleHolders;
use Konventix\Platform\Users\UserDirectory;
use Konventix\Support\Actions\Concerns\ChecksEscalationOperator;
use Konventix\Support\Actions\Concerns\SerialisesEscalationEdits;
use Konventix\Support\Enums\Permission;
use Konventix\Support\Escalation\EscalationStage;
use Konventix\Support\Lookups\EscalationGroups;
use Konventix\Support\Lookups\EscalationStages;

/**
 * Replaces an operator's stage list as a whole, in one transaction (design
 * 2026-10-15 §6), the way `SyncEventSponsors` replaces a selection: the
 * position is the order of the list, so a reorder is a save.
 *
 * Stage 1's delay may be 0 (immediate) up to a week; later delays 5-10 080
 * minutes. A stage names people, escalation groups and roles (#495): every
 * account must be one the directory knows, every group one of the operator's
 * and every role key one of its brands' roles - the ids arrive from a
 * browser. All of that is checked inside the transaction, under the lock
 * `DeleteEscalationGroup` shares, so a group deleted a moment ago is a
 * validation error and never a foreign-key failure. A refusal leaves the
 * previous list untouched. Requests already in flight read the new list at their next tick (design
 * §4); nothing is migrated.
 */
final class SaveEscalationStages implements AuthorizesRows, AuthorizingAction
{
    use ChecksEscalationOperator;
    use SerialisesEscalationEdits;

    public const int MAX_STAGES = 10;

    public static function capability(): BackedEnum
    {
        return Permission::ManageEscalation;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $operatorId = $arguments['operatorId'] ?? $arguments[0] ?? null;

        return $this->mayActForOperator($actor, is_string($operatorId) ? $operatorId : null);
    }

    public function __construct(
        private readonly UserDirectory $directory,
        private readonly AuditRecorder $audit,
        private readonly EscalationStages $escalationStages,
        private readonly RoleHolders $roleHolders,
        private readonly EscalationGroups $groups,
    ) {}

    /**
     * @param  list<array{delayMinutes: int, pauseAtNight: bool, userIds: list<string>, groupIds: list<string>, roleKeys: list<string>}>  $stages
     */
    public function handle(string $operatorId, array $stages): void
    {
        if (count($stages) > self::MAX_STAGES) {
            throw ValidationException::withMessages(['stages' => __('At most :max stages.', ['max' => self::MAX_STAGES])]);
        }

        DB::transaction(function () use ($operatorId, $stages): void {
            $this->serialiseEscalation($operatorId);

            // Validated under the lock, before the first write: a group deleted
            // a moment ago is a validation error here, not a foreign-key 500.
            $errors = $this->errorsFor($operatorId, $stages);

            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            DB::table('support_escalation_stages')->where('operator_id', $operatorId)->delete();

            $now = now();

            foreach ($stages as $index => $stage) {
                $id = (string) Str::ulid();

                DB::table('support_escalation_stages')->insert([
                    'id' => $id,
                    'operator_id' => $operatorId,
                    'position' => $index + 1,
                    'delay_minutes' => $stage['delayMinutes'],
                    'pause_at_night' => $stage['pauseAtNight'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $this->link('support_escalation_stage_members', 'user_id', $id, $stage['userIds']);
                $this->link('support_escalation_stage_groups', 'group_id', $id, $stage['groupIds']);
                $this->link('support_escalation_stage_roles', 'role_key', $id, $stage['roleKeys']);
            }

            // Inside the transaction: a save that is not audited is rolled back.
            $this->audit->record(
                action: 'support.escalation.saved',
                subjectId: $operatorId,
                context: [
                    'stages' => count($stages),
                    'layout' => implode(' | ', array_map(
                        fn (array $stage): string => sprintf(
                            '%dm %dp %dg %dr',
                            $stage['delayMinutes'],
                            count($stage['userIds']),
                            count($stage['groupIds']),
                            count($stage['roleKeys']),
                        ),
                        $stages,
                    )),
                ],
            );
        });
    }

    /**
     * @param  list<array{delayMinutes: int, pauseAtNight: bool, userIds: list<string>, groupIds: list<string>, roleKeys: list<string>}>  $stages
     * @return array<string, string>
     */
    private function errorsFor(string $operatorId, array $stages): array
    {
        $known = $this->directory->namesFor(array_values(array_unique(array_merge([], ...array_column($stages, 'userIds')))));
        $groupIds = array_column($this->groups->forOperator($operatorId), 'id');
        $roleKeys = array_column($this->roleHolders->rolesForBrands($this->escalationStages->brandIdsOf($operatorId)), 'key');
        $errors = [];

        foreach ($stages as $index => $stage) {
            [$min, $max] = [$index === 0 ? EscalationStage::FIRST_MIN_DELAY : EscalationStage::MIN_DELAY, EscalationStage::MAX_DELAY];

            if ($stage['delayMinutes'] < $min || $stage['delayMinutes'] > $max) {
                $errors["stages.{$index}.delayMinutes"] = __('Choose between :min and :max minutes.', [
                    'min' => $min,
                    'max' => $max,
                ]);
            }

            if ($stage['userIds'] === [] && $stage['groupIds'] === [] && $stage['roleKeys'] === []) {
                $errors["stages.{$index}.targets"] = __('A stage needs at least one person, group or role.');
            }

            if (array_diff($stage['userIds'], array_keys($known)) !== []) {
                $errors["stages.{$index}.userIds"] = __('Pick existing accounts.');
            }

            if (array_diff($stage['groupIds'], $groupIds) !== []) {
                $errors["stages.{$index}.groupIds"] = __('Pick existing groups.');
            }

            if (array_diff($stage['roleKeys'], $roleKeys) !== []) {
                $errors["stages.{$index}.roleKeys"] = __('Pick existing roles.');
            }
        }

        return $errors;
    }

    /**
     * @param  list<string>  $values
     */
    private function link(string $table, string $column, string $stageId, array $values): void
    {
        $values = array_values(array_unique($values));

        if ($values === []) {
            return;
        }

        DB::table($table)->insert(array_map(fn (string $value): array => ['stage_id' => $stageId, $column => $value], $values));
    }
}
