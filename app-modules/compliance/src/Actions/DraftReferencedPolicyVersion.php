<?php

declare(strict_types=1);

namespace Konventix\Compliance\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Compliance\Actions\Concerns\ChecksComplianceScope;
use Konventix\Compliance\Data\PolicyVersionData;
use Konventix\Compliance\Enums\Permission;
use Konventix\Compliance\Models\Policy;
use Konventix\Compliance\Models\PolicyVersion;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Platform\ExternalReferences\ExternalReferenceConflict;
use Konventix\Platform\ExternalReferences\ExternalReferences;

/**
 * Drafts a policy version on behalf of an external system: the same draft
 * `DraftPolicyVersion` writes, registered under the caller's reference so a
 * repeat of the request answers the version already there instead of a
 * duplicate (token API). The reference and the draft commit together.
 *
 * A reference that already points at a version of **another** policy is a
 * conflict, never a silent hand-over.
 */
final class DraftReferencedPolicyVersion implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksComplianceScope;

    public const string ENTITY = 'compliance.policy-version';

    public static function capability(): BackedEnum
    {
        return Permission::ManagePolicies;
    }

    /** Step 5 (R60): operator-wide rows are written by operator users only. */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayWriteRows($actor, ...$arguments);
    }

    /**
     * @return array{0: PolicyVersion, 1: bool} the version and whether it was created now
     */
    public function __invoke(Policy $policy, PolicyVersionData $data, string $source, string $reference): array
    {
        return DB::transaction(function () use ($policy, $data, $source, $reference): array {
            $claim = app(ExternalReferences::class)->claim(
                $source, self::ENTITY, $reference, $policy->brand_id,
                fn (): string => (string) app(DraftPolicyVersion::class)($policy, $data)->getKey(),
            );

            /** @var PolicyVersion $version */
            $version = PolicyVersion::withoutBrandScope()->findOrFail($claim->id);

            if ($version->policy_id !== $policy->getKey()) {
                throw new ExternalReferenceConflict("{$source}/".self::ENTITY."/{$reference} belongs to another policy.");
            }

            return [$version, $claim->created];
        });
    }
}
