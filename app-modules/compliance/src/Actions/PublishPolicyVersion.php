<?php

declare(strict_types=1);

namespace Konventix\Compliance\Actions;

use BackedEnum;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Konventix\Compliance\Actions\Concerns\ChecksComplianceScope;
use Konventix\Compliance\Enums\Permission;
use Konventix\Compliance\Enums\PolicyVersionState;
use Konventix\Compliance\Events\PolicyPublished;
use Konventix\Compliance\Exceptions\PolicyVersionNeedsEffectiveDateException;
use Konventix\Compliance\Exceptions\PolicyVersionSupersededException;
use Konventix\Compliance\Models\Policy;
use Konventix\Compliance\Models\PolicyVersion;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Publishes a PolicyVersion and supersedes whichever version of the same
 * policy was previously published — the mechanism that guarantees only one
 * published version is ever effective per policy (TODO.md "Next").
 *
 * `effectiveAt` defaults to the version's own `effective_at` if it was set
 * ahead of publication; with neither, this refuses. The silent `now()` it used
 * to fall back to published texts nobody had dated — `effective_at` equal to
 * `published_at` to the second — and from when a text binds is a statement
 * someone makes, not one the system infers (GitLab #203).
 *
 * Every read here escapes `BrandScope` explicitly: publishing happens from
 * the operator console, where the scope hardens to zero rows (ADR-0029). A
 * scoped supersede-update would silently match nothing and leave two
 * published versions of the same policy standing, and a scoped relation load
 * would read a null policy (.ai/rules).
 */
final class PublishPolicyVersion implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksComplianceScope;

    public static function capability(): BackedEnum
    {
        return Permission::PublishPolicy;
    }

    /** Step 5 (R60): operator-wide rows are written by operator users only. */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayWriteRows($actor, ...$arguments);
    }

    public function __invoke(PolicyVersion $version, ?CarbonInterface $effectiveAt = null): PolicyVersion
    {
        // Normalised to UTC because `policy_versions.effective_at` is a
        // zone-less column and Eloquent writes a Carbon in whatever zone the
        // instance carries: an argument still holding the operator's `+02:00`
        // would be stored as its local digits and read back two hours wrong.
        $effectiveAt = ($effectiveAt ?? $version->effective_at) === null
            ? null
            : CarbonImmutable::instance($effectiveAt ?? $version->effective_at)->utc();

        if ($effectiveAt === null) {
            throw PolicyVersionNeedsEffectiveDateException::for($version);
        }

        return DB::transaction(function () use ($version, $effectiveAt): PolicyVersion {
            // Serialises publications of one policy: the state is decided on
            // what the lock holder sees, so two drafts cannot both end up
            // published and a version superseded meanwhile cannot return.
            Policy::withoutBrandScope()->whereKey($version->policy_id)->lockForUpdate()->firstOrFail();
            $version = PolicyVersion::withoutBrandScope()->whereKey($version->getKey())->firstOrFail();

            if ($version->state === PolicyVersionState::Published) {
                return $version;
            }

            if ($version->state === PolicyVersionState::Superseded) {
                throw new PolicyVersionSupersededException('A superseded version cannot be published again; draft a new one.');
            }

            // Bulk update, no model events: version state is read live
            // (BrandPolicies caches structure only), and the save() below
            // bumps the policies scope of this policy's brand(s).
            PolicyVersion::withoutBrandScope()
                ->where('policy_id', $version->policy_id)
                ->where('id', '!=', $version->id)
                ->where('state', PolicyVersionState::Published)
                ->update(['state' => PolicyVersionState::Superseded]);

            $version->forceFill([
                'state' => PolicyVersionState::Published,
                'effective_at' => $effectiveAt,
                'published_at' => now(),
            ])->save();

            $policy = Policy::withoutBrandScope()->findOrFail($version->policy_id);

            event(new PolicyPublished(
                policyId: $version->policy_id,
                versionId: $version->id,
                brandId: $version->brand_id,
                slug: $policy->slug,
                effectiveAt: $version->effective_at->toIso8601String(),
                requiresConsent: $version->requires_consent,
            ));

            return $version;
        });
    }
}
