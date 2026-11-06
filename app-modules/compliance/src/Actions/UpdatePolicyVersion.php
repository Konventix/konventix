<?php

declare(strict_types=1);

namespace Konventix\Compliance\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Compliance\Actions\Concerns\ChecksComplianceScope;
use Konventix\Compliance\Data\PolicyVersionData;
use Konventix\Compliance\Enums\Permission;
use Konventix\Compliance\Enums\PolicyVersionState;
use Konventix\Compliance\Events\ComplianceActionRecorded;
use Konventix\Compliance\Exceptions\PublishedPolicyVersionIsImmutableException;
use Konventix\Compliance\Models\PolicyVersion;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Edits a **draft** version's text and terms.
 *
 * A published version is immutable, and this is the module's central
 * invariant rather than a nicety: a Consent row points at a version id and
 * means "this person agreed to *this text*". Editing the text under a
 * published version would silently rewrite what thousands of people agreed
 * to, retroactively and unprovably. The intended path is a new version,
 * which is why drafting one is cheap.
 *
 * A superseded version is equally frozen — it is the answer to "what did
 * they agree to back then".
 *
 * Authorizing since 0.32.0 (#385): the console edits a draft through the dispatcher.
 */
final class UpdatePolicyVersion implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksComplianceScope;

    public static function capability(): BackedEnum
    {
        return Permission::ManagePolicies;
    }

    /** Step 5 (R60, R61/#385): the draft of an operator-wide text is written by operator users only. */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayWriteRows($actor, ...$arguments);
    }

    public function __invoke(PolicyVersion $version, PolicyVersionData $data): PolicyVersion
    {
        return DB::transaction(function () use ($version, $data): PolicyVersion {
            if ($version->state !== PolicyVersionState::Draft) {
                throw PublishedPolicyVersionIsImmutableException::for($version);
            }

            $version->forceFill([
                'version' => $data->version,
                'content' => $data->content,
                'requires_consent' => $data->requiresConsent,
                'lawful_basis' => $data->lawfulBasis,
                'effective_at' => $data->effectiveAtInstant(),
            ])->save();
            AfterCommit::dispatch(new ComplianceActionRecorded('compliance.policy-version-updated', (string) $version->getKey(), $version->brand_id, ['policy_id' => (string) $version->policy_id, 'version' => $version->version]));

            return $version->refresh();
        });
    }
}
