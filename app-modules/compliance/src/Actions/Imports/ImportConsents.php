<?php

declare(strict_types=1);

namespace Konventix\Compliance\Actions\Imports;

use BackedEnum;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Konventix\Compliance\Actions\DraftReferencedPolicyVersion;
use Konventix\Compliance\Actions\GrantConsent;
use Konventix\Compliance\Enums\PolicyVersionState;
use Konventix\Compliance\Models\Consent;
use Konventix\Compliance\Models\Policy;
use Konventix\Compliance\Models\PolicyVersion;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\ExternalReferences\ExternalReferences;
use Konventix\Platform\Imports\BatchItemResult;
use Konventix\Platform\Models\Brand;

/**
 * One policy version granted to the listed accounts, dated `grantedAt`
 * (the consents of an imported member base, #350's gap): the brand's text
 * under the slug first, else the operator's (`Policy::resolveFor`).
 *
 * `version` is `current` (the published version in effect) or a reference
 * registered through the policy-version endpoint. Either way the version must
 * be **published** — and nothing more: an effective date in the past or the
 * future does not matter, because the point is that imported members hold a
 * row before the consent gate looks for one at their first login.
 *
 * Accounts are the references the account import recorded, resolved inside
 * the path brand only; one recorded under another brand is unknown. An
 * account holding any consent row for the version — live or withdrawn — is
 * skipped: a withdrawal is the person's own later decision, and an import
 * never overwrites it. Unknown and already-covered accounts both count as
 * `skipped`; the unknown references are listed too.
 *
 * The controller sets no ImportClock for it: `current` is judged at real
 * time, and `grantedAt` is the row's own date, not the clock's.
 *
 * DryRunSafe: it writes consent rows, and `ConsentGranted` goes out after
 * commit, which the dry run's rollback discards.
 */
final class ImportConsents implements AuthorizingAction, DryRunSafe
{
    /** Owned by Identity's ImportAccount; Compliance may not import it (ADR-0004). */
    public const string ACCOUNT_ENTITY = 'identity.account';

    public static function capability(): BackedEnum
    {
        return Permission::ImportData;
    }

    /**
     * @param  array<string, mixed>  $item
     */
    public function handle(Brand $brand, string $source, array $item, int $index): BatchItemResult
    {
        $data = Validator::make($item, [
            'reference' => ['nullable', 'string', 'max:255'],
            'policy' => ['required', 'string', 'max:255'],
            'version' => ['required', 'string', 'max:255'],
            'grantedAt' => ['required', 'date'],
            'accounts' => ['required', 'array', 'min:1'],
            'accounts.*' => ['required', 'string', 'max:255'],
        ])->validate();

        $grantedAt = CarbonImmutable::parse($data['grantedAt'])->utc();
        $reference = isset($data['reference']) ? (string) $data['reference'] : null;

        return app(BrandContext::class)->withBrand($brand, function () use ($brand, $source, $data, $grantedAt, $index, $reference): BatchItemResult {
            $version = $this->version($brand, $source, $data['policy'], $data['version']);
            $refs = array_values(array_unique($data['accounts']));
            $references = app(ExternalReferences::class);

            $users = [];
            $unknown = [];

            foreach ($refs as $ref) {
                $id = $references->find($source, self::ACCOUNT_ENTITY, $ref, (string) $brand->getKey());
                $id === null ? $unknown[] = $ref : $users[$id] = $ref;
            }

            // Serialises every grant to this version (imports, retries, the
            // grant-imported action): there is no unique index, because a
            // withdrawn row and a later re-grant legitimately coexist, so the
            // read-then-write below is only safe under this lock.
            PolicyVersion::withoutBrandScope()->whereKey($version->getKey())->lockForUpdate()->first();

            $onRecord = $users === [] ? [] : array_flip(array_map(strval(...), Consent::query()
                ->where('policy_version_id', $version->getKey())
                ->whereIn('subject_id', array_keys($users))
                ->pluck('subject_id')->all()));

            $grant = app(GrantConsent::class);
            $granted = 0;

            foreach (array_keys($users) as $userId) {
                if (isset($onRecord[$userId])) {
                    continue;
                }

                $grant((string) $userId, $version, $source, $grantedAt);
                $granted++;
            }

            $meta = ['granted' => $granted, 'skipped' => count($refs) - $granted, 'unknown' => $unknown];

            // A repeat that changed nothing is `existing`, like every other import.
            return $granted === 0 && $unknown === []
                ? BatchItemResult::existing($index, (string) $version->getKey(), $reference, $meta)
                : BatchItemResult::created($index, (string) $version->getKey(), $reference, $meta);
        });
    }

    private function version(Brand $brand, string $source, string $slug, string $label): PolicyVersion
    {
        $policy = Policy::resolveFor((string) $brand->getKey(), $slug)
            ?? throw ValidationException::withMessages(['policy' => "No policy [{$slug}] for this brand."]);

        if ($label === 'current') {
            return $policy->currentVersion()
                ?? throw ValidationException::withMessages(['version' => "Policy [{$slug}] has no published version in effect."]);
        }

        $id = app(ExternalReferences::class)->find($source, DraftReferencedPolicyVersion::ENTITY, $label, $policy->brand_id);
        $version = $id === null ? null : PolicyVersion::withoutBrandScope()->where('policy_id', $policy->getKey())->whereKey($id)->first();

        if ($version === null) {
            throw ValidationException::withMessages(['version' => "No version registered as [{$label}] on policy [{$slug}]."]);
        }

        if ($version->state !== PolicyVersionState::Published) {
            throw ValidationException::withMessages(['version' => "Version [{$label}] of policy [{$slug}] is not published."]);
        }

        return $version;
    }
}
