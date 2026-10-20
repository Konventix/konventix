<?php

declare(strict_types=1);

namespace Konventix\Compliance\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Compliance\Actions\Concerns\ChecksComplianceScope;
use Konventix\Compliance\Enums\Permission;
use Konventix\Compliance\Enums\PolicyBindingKind;
use Konventix\Compliance\Models\Policy;
use Konventix\Compliance\Models\PolicyBinding;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorContext;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Makes a policy's binding set exactly the listed one: what is not listed is
 * unbound, what is new is bound, what is already there stays untouched (API
 * `PUT /policies/{policy}/bindings`).
 *
 * One transaction, with the policy row locked: two concurrent replacements
 * of the same policy run one after the other, so the later one's diff is
 * computed against what the earlier one left. Each change goes through
 * `BindPolicy`/`UnbindPolicy`, so the audit trail and their guarantees are
 * the console's. A listed binding whose brand differs from the stored one is
 * re-bound (the brand is an attribute of the row, the identity is
 * policy + kind + target).
 *
 * Unbinding the last binding widens the policy back to the whole brand
 * (D-CPL-04); an empty list therefore is "applies everywhere", not "applies
 * nowhere".
 *
 * Only DB writes and in-transaction audited events: a dry run rolls back
 * cleanly.
 */
final class ReplacePolicyBindings implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksComplianceScope;

    public static function capability(): BackedEnum
    {
        return Permission::ManagePolicyBindings;
    }

    /** Step 5 (R60): operator-wide rows are written by operator users only. */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayWriteRows($actor, ...$arguments);
    }

    /**
     * @param  list<array{kind: PolicyBindingKind, targetKey: string, brandId: ?string}>  $bindings
     * @return list<PolicyBinding> the set as it stands afterwards
     */
    public function __invoke(Policy $policy, array $bindings): array
    {
        return DB::transaction(function () use ($policy, $bindings): array {
            Policy::withoutBrandScope()->whereKey($policy->getKey())->lockForUpdate()->firstOrFail();

            // Only a user is "the user who changed it"; a token's issuer is the
            // on-behalf-of, which AuditRecorder resolves from ActorContext.
            $actor = app(ActorContext::class)->current();
            $changedBy = $actor?->type === ActorType::User ? $actor->id : null;
            $wanted = [];

            foreach ($bindings as $binding) {
                $wanted[$binding['kind']->value."\0".$binding['targetKey']] = $binding;
            }

            $existing = PolicyBinding::withoutBrandScope()->where('policy_id', $policy->getKey())->get();

            foreach ($existing as $row) {
                $key = $row->kind->value."\0".$row->target_key;

                if (! isset($wanted[$key]) || $wanted[$key]['brandId'] !== $row->brand_id) {
                    app(UnbindPolicy::class)($row, $changedBy);
                }
            }

            return array_values(array_map(
                fn (array $binding): PolicyBinding => app(BindPolicy::class)($policy, $binding['kind'], $binding['targetKey'], $binding['brandId'], $changedBy),
                $wanted,
            ));
        });
    }
}
