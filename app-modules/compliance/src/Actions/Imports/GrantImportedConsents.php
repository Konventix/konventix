<?php

declare(strict_types=1);

namespace Konventix\Compliance\Actions\Imports;

use BackedEnum;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Konventix\Compliance\Actions\GrantConsent;
use Konventix\Compliance\Models\Consent;
use Konventix\Compliance\Models\PolicyVersion;
use Konventix\Compliance\Support\OutstandingConsents;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Brands\BrandMemberLookup;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Models\Brand;

/**
 * Records the brand's required policy versions for every member who holds no
 * consent to them yet (#350) — the accounts the Eventula migration imported
 * by hand, which never passed a signup form and so never agreed to anything.
 * The logic of `compliance:grant-imported-consents` and of
 * `POST /v1/brands/{brand}/consents:grant-imported`; both dispatch it.
 *
 * "On record" deliberately includes **withdrawn** rows. A withdrawal is the
 * person's own later decision, and an import must never overwrite it with a
 * fresh grant — `GrantConsent` alone would, because it only treats a *live*
 * row as the agreement already given.
 *
 * Only memberships written at or before `$joinedBy` are asked about (a
 * membership is also written on every later signup and first login, so
 * "every member" would hand later accounts a row dated before they existed).
 * `$grantedAt` is the legal date of the consent, `$joinedBy` the membership
 * cut-off; the caller passes `$grantedAt` for both when they coincide.
 *
 * DryRunSafe: it writes only consent rows, and `ConsentGranted` goes out
 * after commit, which a dry run's rollback discards. It deliberately runs
 * without one transaction around everything — each version is granted in its
 * own transaction under the version's lock, so a failure keeps the versions
 * already done and a rerun picks up the rest; the API's own dry run wraps it.
 *
 * Every read and write runs inside `BrandContext::withBrand()`: `Consent` is
 * brand-scoped, so both the "already on record" query and the `brand_id`
 * stamp come from the brand set there.
 */
final class GrantImportedConsents implements AuthorizingAction, DryRunSafe
{
    public static function capability(): BackedEnum
    {
        return Permission::ImportData;
    }

    /**
     * @return array{members: int, granted: int, skipped: int, versions: list<array{label: string, granted: int, onRecord: int, predates: bool}>}
     */
    public function handle(Brand $brand, CarbonInterface $grantedAt, ?CarbonInterface $joinedBy, bool $dryRun, string $capture = 'eventula-import'): array
    {
        return app(BrandContext::class)->withBrand($brand, fn (): array => $this->grant($brand, $grantedAt, $joinedBy ?? $grantedAt, $dryRun, $capture));
    }

    /**
     * @return array{members: int, granted: int, skipped: int, versions: list<array{label: string, granted: int, onRecord: int, predates: bool}>}
     */
    private function grant(Brand $brand, CarbonInterface $grantedAt, CarbonInterface $joinedBy, bool $dryRun, string $capture): array
    {
        $versions = app(OutstandingConsents::class)->requiredForSignup();
        $members = $versions->isEmpty() ? [] : app(BrandMemberLookup::class)->userIdsOf($brand->getKey(), joinedBy: $joinedBy);
        $grantConsent = app(GrantConsent::class);
        $report = ['members' => count($members), 'granted' => 0, 'skipped' => 0, 'versions' => []];

        foreach ($versions as $version) {
            // One transaction per version, holding the version's row lock:
            // the same lock ImportConsents takes, so the "on record" read and
            // the writes cannot interleave with another grant.
            [$onRecord, $granted] = DB::transaction(function () use ($version, $members, $dryRun, $grantConsent, $grantedAt, $capture): array {
                PolicyVersion::withoutBrandScope()->whereKey($version->getKey())->lockForUpdate()->first();

                $onRecord = $this->onRecord($version, $members);
                $granted = 0;

                foreach ($members as $subjectId) {
                    if (isset($onRecord[$subjectId])) {
                        continue;
                    }

                    if (! $dryRun) {
                        $grantConsent($subjectId, $version, $capture, $grantedAt);
                    }

                    $granted++;
                }

                return [$onRecord, $granted];
            });

            $report['granted'] += $granted;
            $report['skipped'] += count($onRecord);
            $report['versions'][] = [
                'label' => "{$version->policy->slug} ({$version->version})",
                'granted' => $granted,
                'onRecord' => count($onRecord),
                'predates' => $version->effective_at !== null && $version->effective_at->greaterThan($grantedAt),
            ];
        }

        return $report;
    }

    /**
     * The members holding any row for this version, withdrawn ones included.
     *
     * @param  list<string>  $members
     * @return array<string, true>
     */
    private function onRecord(PolicyVersion $version, array $members): array
    {
        $onRecord = [];

        foreach (array_chunk($members, 1000) as $chunk) {
            Consent::query()
                ->where('policy_version_id', $version->getKey())
                ->whereIn('subject_id', $chunk)
                ->pluck('subject_id')
                ->each(function (mixed $subjectId) use (&$onRecord): void {
                    $onRecord[(string) $subjectId] = true;
                });
        }

        return $onRecord;
    }
}
