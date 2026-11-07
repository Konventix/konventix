<?php

declare(strict_types=1);

namespace Konventix\Compliance\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Konventix\Compliance\Actions\Concerns\ChecksComplianceScope;
use Konventix\Compliance\Data\PolicyVersionData;
use Konventix\Compliance\Enums\Permission;
use Konventix\Compliance\Enums\PolicyVersionState;
use Konventix\Compliance\Events\ComplianceActionRecorded;
use Konventix\Compliance\Models\Policy;
use Konventix\Compliance\Models\PolicyVersion;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Drafts a new version of a policy.
 *
 * Always a draft, never published: publication emits `PolicyPublished` and —
 * for a version that requires consent — invalidates everyone's existing
 * agreement, so it stays one deliberate act (`PublishPolicyVersion`) rather
 * than a side effect of saving text.
 *
 * The version label is unique per policy at the database level; this refuses
 * a duplicate with a readable message instead of a constraint violation.
 */
final class DraftPolicyVersion implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksComplianceScope;

    public static function capability(): BackedEnum
    {
        return Permission::ManagePolicies;
    }

    /** Step 5 (R60): operator-wide rows are written by operator users only. */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayWriteRows($actor, ...$arguments);
    }

    public function __invoke(Policy $policy, PolicyVersionData $data): PolicyVersion
    {
        return DB::transaction(function () use ($policy, $data): PolicyVersion {
            $exists = PolicyVersion::withoutBrandScope()
                ->where('policy_id', $policy->getKey())
                ->where('version', $data->version)
                ->exists();

            if ($exists) {
                throw new InvalidArgumentException(
                    "Version [{$data->version}] already exists for this policy.",
                );
            }

            $version = new PolicyVersion([
                'version' => $data->version,
                'content' => $data->content,
                'requires_consent' => $data->requiresConsent,
                'lawful_basis' => $data->lawfulBasis,
                'state' => PolicyVersionState::Draft,
                'effective_at' => $data->effectiveAtInstant(),
            ]);

            $version->forceFill([
                'brand_id' => $policy->brand_id,
                'policy_id' => $policy->getKey(),
            ])->save();
            AfterCommit::dispatch(new ComplianceActionRecorded('compliance.policy-version-drafted', (string) $version->getKey(), $policy->brand_id, ['policy_id' => (string) $policy->getKey(), 'version' => $version->version]));

            return $version;
        });
    }
}
