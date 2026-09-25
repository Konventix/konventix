<?php

declare(strict_types=1);

namespace Konventix\Compliance\Console;

use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Console\Command;
use Konventix\Compliance\Actions\GrantConsent;
use Konventix\Compliance\Models\Consent;
use Konventix\Compliance\Models\PolicyVersion;
use Konventix\Compliance\Support\OutstandingConsents;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Brands\BrandMemberLookup;
use Konventix\Platform\Models\Brand;

/**
 * Records the brand's required policy versions for every member who holds no
 * consent to them yet (#350) — the accounts the Eventula migration imported
 * by hand, which never passed a signup form and so never agreed to anything.
 * One-off, run from the migration runbook (step 1.5); not scheduled.
 *
 * It lives in Compliance because everything it decides is consent semantics:
 * which versions are required (`OutstandingConsents::requiredForSignup()`),
 * what counts as already on record, the `capture_context` and the date.
 * Identity answers only "who is a member of this brand", through Platform's
 * `BrandMemberLookup`; Compliance never imports its models (ADR-0004).
 *
 * "On record" deliberately includes **withdrawn** rows. A withdrawal is the
 * person's own later decision, and an import must never overwrite it with a
 * fresh grant — `GrantConsent` alone would, because it only treats a *live*
 * row as the agreement already given.
 *
 * `--granted-at` is required rather than defaulted to now: the row is
 * evidence of *when*, and the runbook names the moment of the import. A
 * version that took effect after that moment is warned about, never
 * refused — how to date the agreement is the operator's legal call.
 *
 * Only memberships written at or before `--granted-at` are asked about. A
 * membership is also written on every signup and on an account's first
 * login under the brand (`RecordBrandMembership`), so "every member" would
 * include accounts that joined after the import — later signups, members of
 * another brand, the operator admin — and hand them an `eventula-import`
 * row dated before they existed. The cut-off is `--joined-by`, which
 * defaults to `--granted-at`: the runbook takes that value from the newest
 * membership write of the import, so "created at or before" it is exactly
 * the imported set, whether or not the brand is already open.
 *
 * The two options answer different questions. `--granted-at` is the legal
 * date of the consent; `--joined-by` is the membership cut-off. They
 * coincide for an import whose texts already existed. They diverge when the
 * texts were published after the import: then the consent is dated to the
 * texts' `effective_at`, while the cut-off stays at the import, so nobody
 * who joined in between is taken for an imported account.
 *
 * Every read and write runs inside `BrandContext::withBrand()`: `Consent` is
 * brand-scoped, so both the "already on record" query and the `brand_id`
 * stamp come from the brand set there. `GrantConsent` runs once per row,
 * outside any wrapping transaction, so a failure halfway keeps the rows
 * already written and a rerun picks up the rest. Each row fires
 * `ConsentGranted`, which the metrics listener counts under the `other`
 * surface.
 */
final class GrantImportedConsentsCommand extends Command
{
    protected $signature = 'compliance:grant-imported-consents
        {--brand= : The brand, by slug}
        {--capture=eventula-import : capture_context written on each row}
        {--granted-at= : When the accounts were imported, ISO 8601 (the consent\'s granted_at)}
        {--joined-by= : Memberships written at or before this moment count as imported, ISO 8601; defaults to --granted-at}
        {--dry-run : Count, write nothing}';

    protected $description = 'Grant the brand\'s required policy versions to every member who holds no consent to them yet (#350)';

    public function handle(): int
    {
        $slug = $this->option('brand');

        if (! is_string($slug) || $slug === '') {
            $this->components->error('Name a brand with --brand=<slug>.');

            return self::FAILURE;
        }

        $brand = Brand::query()->where('slug', $slug)->first();

        if ($brand === null) {
            $this->components->error("No brand has the slug [{$slug}].");

            return self::FAILURE;
        }

        $grantedAt = $this->moment('granted-at');

        if ($grantedAt === null) {
            return self::FAILURE;
        }

        // Earlier or later than --granted-at are both legitimate (see the
        // class docblock); only a missing value falls back to it.
        $joinedByValue = $this->option('joined-by');
        $joinedBy = is_string($joinedByValue) && $joinedByValue !== ''
            ? $this->moment('joined-by')
            : $grantedAt;

        if ($joinedBy === null) {
            return self::FAILURE;
        }

        $capture = $this->option('capture');

        if (! is_string($capture) || $capture === '') {
            $this->components->error('--capture must not be empty.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');

        return app(BrandContext::class)->withBrand(
            $brand,
            fn (): int => $this->grant($brand, $grantedAt, $joinedBy, $capture, $dryRun),
        );
    }

    /**
     * An ISO 8601 moment from `--granted-at` or `--joined-by`, in UTC, never
     * in the future; null after printing why not.
     */
    private function moment(string $option): ?CarbonImmutable
    {
        $value = $this->option($option);

        if (! is_string($value) || $value === '') {
            $this->components->error("Name the moment of the import with --{$option}=<ISO 8601>.");

            return null;
        }

        try {
            $moment = CarbonImmutable::parse($value)->utc();
        } catch (InvalidFormatException) {
            $this->components->error("--{$option} [{$value}] is not a date.");

            return null;
        }

        if ($moment->isFuture()) {
            $this->components->error("--{$option} [{$value}] lies in the future.");

            return null;
        }

        return $moment;
    }

    private function grant(Brand $brand, CarbonImmutable $grantedAt, CarbonImmutable $joinedBy, string $capture, bool $dryRun): int
    {
        $versions = app(OutstandingConsents::class)->requiredForSignup();

        if ($versions->isEmpty()) {
            $this->components->info("No required published policy version on {$brand->slug}; nothing to grant.");

            return self::SUCCESS;
        }

        $members = app(BrandMemberLookup::class)->userIdsOf($brand->getKey(), joinedBy: $joinedBy);
        $grantConsent = app(GrantConsent::class);
        $total = 0;

        foreach ($versions as $version) {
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

            $total += $granted;
            $label = "{$version->policy->slug} ({$version->version})";

            $this->components->twoColumnDetail(
                $label,
                sprintf('%d %s, %d already on record', $granted, $dryRun ? 'would grant' : 'granted', count($onRecord)),
            );

            if ($version->effective_at !== null && $version->effective_at->greaterThan($grantedAt)) {
                $this->components->warn("{$label} took effect after --granted-at; the consent row will predate the text.");
            }
        }

        $this->components->info(sprintf(
            '%s %d consent(s) to members of %s (%d member(s), %d required version(s)).',
            $dryRun ? 'Would grant' : 'Granted',
            $total,
            $brand->slug,
            count($members),
            $versions->count(),
        ));

        return self::SUCCESS;
    }

    /**
     * The members holding any row for this version, withdrawn ones included
     * (see the class docblock).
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
