<?php

declare(strict_types=1);

namespace Konventix\Messaging\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Compliance\Audit\AuditRecorder;
use Konventix\Messaging\Actions\Concerns\ChecksNoticeChainOperator;
use Konventix\Messaging\Actions\Concerns\SerialisesNoticeChainEdits;
use Konventix\Messaging\Enums\Permission;
use Konventix\Messaging\Notices\ChainLimits;
use Konventix\Messaging\Notices\ChainStages;
use Konventix\Messaging\Notices\NoticeDelivery;
use Konventix\Messaging\Notices\NoticeGroups;
use Konventix\Messaging\Notices\NoticeTypeRegistry;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Permissions\RoleHolders;
use Konventix\Platform\Users\UserDirectory;

/**
 * Replaces an operator's chain for one notice type as a whole, together with
 * its delivery mode, in one transaction (#649 AP3, D-NTF-03/-05; Support's
 * `SaveEscalationStages`, generalised): the position is the order of the
 * list, so a reorder is a save. An empty list hands the type back to its
 * default chain.
 *
 * Stage 1's delay may be 0 (immediate) up to a week; later delays 5-10 080
 * minutes (D-ESC-03). A stage names people, notice groups, roles and the
 * on-call roster, at least one of them; it may be limited to brands. Every
 * account must be one the directory knows, every group one of the operator's,
 * every role key one of its brands' roles and every brand one of its brands —
 * the ids arrive from a browser. All of that is checked inside the
 * transaction, under the lock `DeleteNoticeGroup` shares, so a group deleted a
 * moment ago is a validation error and never a foreign-key failure. A refusal
 * leaves the previous chain untouched. Notices in flight read the new chain at
 * their next tick (design 2026-10-15 §4).
 */
final class SaveNoticeChain implements AuthorizesRows, AuthorizingAction
{
    use ChecksNoticeChainOperator;
    use SerialisesNoticeChainEdits;

    public function __construct(
        private readonly NoticeTypeRegistry $types,
        private readonly UserDirectory $directory,
        private readonly AuditRecorder $audit,
        private readonly ChainStages $stages,
        private readonly RoleHolders $roleHolders,
        private readonly NoticeGroups $groups,
    ) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageNoticeChains;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $operatorId = $arguments['operatorId'] ?? $arguments[0] ?? null;

        return $this->mayActForOperator($actor, is_string($operatorId) ? $operatorId : null);
    }

    /**
     * @param  list<array{delayMinutes: int, pauseAtNight: bool, userIds: list<string>, groupIds: list<string>, roleKeys: list<string>, brandIds: list<string>|null, includesOnCall: bool}>  $stages
     */
    public function handle(string $operatorId, string $typeKey, NoticeDelivery $delivery, array $stages): void
    {
        if (! $this->types->has($typeKey)) {
            throw ValidationException::withMessages(['type' => __('Pick a notice type.')]);
        }

        if (count($stages) > ChainLimits::MAX_STAGES) {
            throw ValidationException::withMessages(['stages' => __('At most :max stages.', ['max' => ChainLimits::MAX_STAGES])]);
        }

        DB::transaction(function () use ($operatorId, $typeKey, $delivery, $stages): void {
            $this->serialiseNoticeChains($operatorId);

            // Validated under the lock, before the first write: a group deleted
            // a moment ago is a validation error here, not a foreign-key 500.
            $errors = $this->errorsFor($operatorId, $stages);

            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            DB::table('messaging_chain_stages')->where('operator_id', $operatorId)->where('notice_type', $typeKey)->delete();

            $now = now();

            foreach ($stages as $index => $stage) {
                $id = (string) Str::ulid();
                $brandIds = $stage['brandIds'] === null ? null : array_values(array_unique($stage['brandIds']));

                DB::table('messaging_chain_stages')->insert([
                    'id' => $id,
                    'operator_id' => $operatorId,
                    'notice_type' => $typeKey,
                    'position' => $index + 1,
                    'delay_minutes' => $stage['delayMinutes'],
                    'pause_at_night' => $stage['pauseAtNight'],
                    'brand_ids' => $brandIds === null ? null : json_encode($brandIds, JSON_THROW_ON_ERROR),
                    'includes_on_call' => $stage['includesOnCall'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $this->link('messaging_chain_stage_members', 'user_id', $id, $stage['userIds']);
                $this->link('messaging_chain_stage_groups', 'group_id', $id, $stage['groupIds']);
                $this->link('messaging_chain_stage_roles', 'role_key', $id, $stage['roleKeys']);
            }

            DB::table('messaging_notice_settings')->upsert([[
                'id' => (string) Str::ulid(),
                'operator_id' => $operatorId,
                'notice_type' => $typeKey,
                'delivery_mode' => $delivery->value,
                'created_at' => $now,
                'updated_at' => $now,
            ]], ['operator_id', 'notice_type'], ['delivery_mode', 'updated_at']);

            // Inside the transaction, on purpose (#483): a chain nobody can
            // trace must not stand, so a save that is not audited is rolled
            // back. `AuditRecorder`'s "never part of the caller's rollback"
            // is about recording an *attempt* (an export that is then
            // refused); this records a change that only exists if it commits.
            $this->audit->record(
                action: 'messaging.notice-chain.saved',
                subjectId: $operatorId,
                context: [
                    'type' => $typeKey,
                    'delivery' => $delivery->value,
                    'stages' => count($stages),
                    'layout' => implode(' | ', array_map(
                        fn (array $stage): string => sprintf(
                            '%dm %dp %dg %dr%s%s',
                            $stage['delayMinutes'],
                            count($stage['userIds']),
                            count($stage['groupIds']),
                            count($stage['roleKeys']),
                            $stage['includesOnCall'] ? ' oc' : '',
                            $stage['brandIds'] === null ? '' : sprintf(' %db', count($stage['brandIds'])),
                        ),
                        $stages,
                    )),
                ],
            );
        });
    }

    /**
     * @param  list<array{delayMinutes: int, pauseAtNight: bool, userIds: list<string>, groupIds: list<string>, roleKeys: list<string>, brandIds: list<string>|null, includesOnCall: bool}>  $stages
     * @return array<string, string>
     */
    private function errorsFor(string $operatorId, array $stages): array
    {
        $known = $this->directory->namesFor(array_values(array_unique(array_merge([], ...array_column($stages, 'userIds')))));
        $groupIds = array_column($this->groups->forOperator($operatorId), 'id');
        $brandIds = $this->stages->brandIdsOf($operatorId);
        $roleKeys = array_column($this->roleHolders->rolesForBrands($brandIds), 'key');
        $errors = [];

        foreach ($stages as $index => $stage) {
            [$min, $max] = [$index === 0 ? ChainLimits::FIRST_MIN_DELAY : ChainLimits::MIN_DELAY, ChainLimits::MAX_DELAY];

            if ($stage['delayMinutes'] < $min || $stage['delayMinutes'] > $max) {
                $errors["stages.{$index}.delayMinutes"] = __('Choose between :min and :max minutes.', ['min' => $min, 'max' => $max]);
            }

            if ($stage['userIds'] === [] && $stage['groupIds'] === [] && $stage['roleKeys'] === [] && ! $stage['includesOnCall']) {
                $errors["stages.{$index}.targets"] = __('A stage needs at least one person, group, role or the on-call roster.');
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

            if ($stage['brandIds'] !== null && ($stage['brandIds'] === [] || array_diff($stage['brandIds'], $brandIds) !== [])) {
                $errors["stages.{$index}.brandIds"] = __('Pick at least one of your brands, or all of them.');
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
