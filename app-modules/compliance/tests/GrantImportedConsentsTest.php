<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Konventix\Compliance\Models\Consent;
use Konventix\Compliance\Models\Policy;
use Konventix\Compliance\Models\PolicyVersion;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;

/**
 * #350: the accounts the Eventula migration imported by hand never agreed to
 * the brand's required texts. `compliance:grant-imported-consents` records
 * that agreement once, dated to the import, and never over a consent that is
 * already on record — live or withdrawn.
 */

/**
 * Two required, published texts on the ambient brand.
 *
 * @return array{0: PolicyVersion, 1: PolicyVersion}
 */
function importedConsentRequiredVersions(): array
{
    return [
        PolicyVersion::factory()->for(Policy::factory()->terms())->published()->create(['version' => 'terms-v1']),
        PolicyVersion::factory()->for(Policy::factory()->privacy())->published()->create(['version' => 'privacy-v1']),
    ];
}

/**
 * Members whose membership row was written at `$joinedAt` — by default an
 * hour before the `--granted-at` most cases pass, the way step 1.3 of the
 * runbook writes them before 1.5 runs.
 *
 * @return list<string> the member ids, in creation order
 */
function importedConsentMembers(Brand $brand, int $count, ?CarbonImmutable $joinedAt = null): array
{
    $joinedAt ??= CarbonImmutable::parse('2026-09-22 17:00:00', 'UTC');
    $ids = [];

    for ($i = 0; $i < $count; $i++) {
        $user = User::factory()->create();
        BrandMembership::factory()->create(['user_id' => $user->getKey(), 'brand_id' => $brand->getKey(), 'created_at' => $joinedAt]);
        $ids[] = (string) $user->getKey();
    }

    return $ids;
}

it('grants every required version once to each member of the brand', function (): void {
    $a = $this->withBrand();
    importedConsentRequiredVersions();
    importedConsentMembers($a, 3);

    $this->artisan('compliance:grant-imported-consents', ['--brand' => $a->slug, '--granted-at' => '2026-09-22T18:00:00Z'])
        ->expectsOutputToContain('Granted 6 consent(s)')
        ->assertSuccessful();

    $rows = Consent::withoutBrandScope()->get();

    expect($rows)->toHaveCount(6)
        ->and($rows->every(fn (Consent $row): bool => $row->capture_context === 'eventula-import'))->toBeTrue()
        ->and($rows->every(fn (Consent $row): bool => $row->brand_id === $a->getKey()))->toBeTrue()
        ->and($rows->every(fn (Consent $row): bool => $row->granted_at->utc()->equalTo(CarbonImmutable::parse('2026-09-22 18:00:00', 'UTC'))))->toBeTrue();
});

it('writes nothing on a dry run', function (): void {
    $a = $this->withBrand();
    importedConsentRequiredVersions();
    importedConsentMembers($a, 3);

    $this->artisan('compliance:grant-imported-consents', ['--brand' => $a->slug, '--granted-at' => '2026-09-22T18:00:00Z', '--dry-run' => true])
        ->expectsOutputToContain('Would grant 6 consent(s)')
        ->assertSuccessful();

    expect(Consent::withoutBrandScope()->count())->toBe(0);
});

it('reports nothing to grant on a second run', function (): void {
    $a = $this->withBrand();
    importedConsentRequiredVersions();
    importedConsentMembers($a, 3);

    $options = ['--brand' => $a->slug, '--granted-at' => '2026-09-22T18:00:00Z'];

    $this->artisan('compliance:grant-imported-consents', $options)->assertSuccessful();

    $this->artisan('compliance:grant-imported-consents', $options)
        ->expectsOutputToContain('Granted 0 consent(s)')
        ->assertSuccessful();

    expect(Consent::withoutBrandScope()->count())->toBe(6);
});

it('leaves a member who already agreed, or withdrew, alone', function (): void {
    $a = $this->withBrand();
    [$first] = importedConsentRequiredVersions();
    [$agreed, $withdrew] = importedConsentMembers($a, 3);

    Consent::factory()->create(['subject_id' => $agreed, 'policy_version_id' => $first->getKey(), 'capture_context' => 'signup']);
    Consent::factory()->withdrawn()->create(['subject_id' => $withdrew, 'policy_version_id' => $first->getKey()]);

    $this->artisan('compliance:grant-imported-consents', ['--brand' => $a->slug, '--granted-at' => '2026-09-22T18:00:00Z'])
        ->expectsOutputToContain('1 granted, 2 already on record')
        ->assertSuccessful();

    $agreedRows = Consent::withoutBrandScope()->where('subject_id', $agreed)->where('policy_version_id', $first->getKey())->get();
    $withdrewRows = Consent::withoutBrandScope()->where('subject_id', $withdrew)->where('policy_version_id', $first->getKey())->get();

    expect($agreedRows)->toHaveCount(1)
        ->and($agreedRows->first()->capture_context)->toBe('signup')
        ->and($withdrewRows)->toHaveCount(1)
        ->and($withdrewRows->first()->withdrawn_at)->not->toBeNull();
});

it('never touches the members of another brand', function (): void {
    $a = $this->withBrand();
    importedConsentRequiredVersions();
    importedConsentMembers($a, 2);

    $b = Brand::factory()->create();
    $this->withBrand($b);
    PolicyVersion::factory()->for(Policy::factory()->terms())->published()->create(['version' => 'b-terms-v1']);
    [$bMember] = importedConsentMembers($b, 1);

    $this->artisan('compliance:grant-imported-consents', ['--brand' => $a->slug, '--granted-at' => '2026-09-22T18:00:00Z'])
        ->expectsOutputToContain('Granted 4 consent(s)')
        ->assertSuccessful();

    expect(Consent::withoutBrandScope()->where('brand_id', $b->getKey())->count())->toBe(0)
        ->and(Consent::withoutBrandScope()->where('subject_id', $bMember)->count())->toBe(0);
});

it('refuses an unknown brand and a missing or future granted-at', function (): void {
    $a = $this->withBrand();
    importedConsentRequiredVersions();
    importedConsentMembers($a, 1);

    $this->artisan('compliance:grant-imported-consents', ['--brand' => 'no-such-brand', '--granted-at' => '2026-09-22T18:00:00Z'])
        ->assertFailed();

    $this->artisan('compliance:grant-imported-consents', ['--brand' => $a->slug])
        ->assertFailed();

    $this->artisan('compliance:grant-imported-consents', ['--brand' => $a->slug, '--granted-at' => now()->addDay()->toIso8601String()])
        ->assertFailed();

    $this->artisan('compliance:grant-imported-consents', ['--brand' => $a->slug, '--granted-at' => 'not-a-date'])
        ->assertFailed();

    $this->artisan('compliance:grant-imported-consents', ['--brand' => $a->slug, '--granted-at' => '2026-09-22T18:00:00Z', '--capture' => ''])
        ->assertFailed();

    $this->artisan('compliance:grant-imported-consents', ['--brand' => $a->slug, '--granted-at' => '2026-09-22T18:00:00Z', '--joined-by' => 'not-a-date'])
        ->assertFailed();

    $this->artisan('compliance:grant-imported-consents', ['--brand' => $a->slug, '--granted-at' => '2026-09-22T18:00:00Z', '--joined-by' => now()->addDay()->toIso8601String()])
        ->assertFailed();

    expect(Consent::withoutBrandScope()->count())->toBe(0);
});

it('warns when the import moment predates a version', function (): void {
    $a = $this->withBrand();
    $effectiveAt = now()->subHour();
    PolicyVersion::factory()->for(Policy::factory()->terms())->published()->create([
        'version' => 'terms-v1',
        'effective_at' => $effectiveAt,
    ]);
    importedConsentMembers($a, 1, CarbonImmutable::now()->subDays(3));

    $this->artisan('compliance:grant-imported-consents', ['--brand' => $a->slug, '--granted-at' => $effectiveAt->subDay()->toIso8601String()])
        ->expectsOutputToContain('predate the text')
        ->assertSuccessful();

    expect(Consent::withoutBrandScope()->count())->toBe(1);
});

it('stores an offset granted-at as UTC', function (): void {
    $a = $this->withBrand();
    PolicyVersion::factory()->for(Policy::factory()->terms())->published()->create(['version' => 'terms-v1']);
    importedConsentMembers($a, 1);

    $this->artisan('compliance:grant-imported-consents', ['--brand' => $a->slug, '--granted-at' => '2026-09-22T20:00:00+02:00'])
        ->assertSuccessful();

    $row = Consent::withoutBrandScope()->sole();

    expect($row->granted_at->utc()->format('Y-m-d H:i:s'))->toBe('2026-09-22 18:00:00');
});

it('grants an operator-wide version under the brand even when the member agreed to it under another brand', function (): void {
    $a = $this->withBrand();
    $version = PolicyVersion::factory()
        ->for(Policy::factory()->terms()->operatorWide())
        ->operatorWide()
        ->published()
        ->create(['version' => 'operator-terms-v1']);
    [$member] = importedConsentMembers($a, 1);

    $b = Brand::factory()->create();
    $this->withBrand($b);
    Consent::factory()->create(['subject_id' => $member, 'policy_version_id' => $version->getKey(), 'capture_context' => 'signup']);

    $this->artisan('compliance:grant-imported-consents', ['--brand' => $a->slug, '--granted-at' => '2026-09-22T18:00:00Z'])
        ->expectsOutputToContain('Granted 1 consent(s)')
        ->assertSuccessful();

    $underA = Consent::withoutBrandScope()->where('brand_id', $a->getKey())->where('subject_id', $member)->get();

    expect($underA)->toHaveCount(1)
        ->and($underA->first()->capture_context)->toBe('eventula-import')
        ->and(Consent::withoutBrandScope()->where('brand_id', $b->getKey())->where('subject_id', $member)->sole()->capture_context)->toBe('signup');
});

// Without --joined-by the cut-off is --granted-at; this case pins that default.
it('leaves alone a member whose membership was written after granted-at', function (): void {
    $a = $this->withBrand();
    PolicyVersion::factory()->for(Policy::factory()->terms())->published()->create(['version' => 'terms-v1']);
    [$imported] = importedConsentMembers($a, 1);
    // A later signup, a first login from another brand, the operator admin:
    // RecordBrandMembership writes their row with the time it happened.
    [$later] = importedConsentMembers($a, 1, CarbonImmutable::parse('2026-09-22 19:00:00', 'UTC'));

    $this->artisan('compliance:grant-imported-consents', ['--brand' => $a->slug, '--granted-at' => '2026-09-22T18:00:00Z'])
        ->expectsOutputToContain('Granted 1 consent(s) to members of '.$a->slug.' (1 member(s)')
        ->assertSuccessful();

    expect(Consent::withoutBrandScope()->where('subject_id', $imported)->count())->toBe(1)
        ->and(Consent::withoutBrandScope()->where('subject_id', $later)->count())->toBe(0);
});

it('dates the rows to granted-at but cuts the members off at joined-by when the texts came after the import', function (): void {
    $a = $this->withBrand();
    $import = CarbonImmutable::now()->subDays(10)->startOfSecond();
    $effectiveAt = CarbonImmutable::now()->subDays(2)->startOfSecond();
    PolicyVersion::factory()->for(Policy::factory()->terms())->published()->create([
        'version' => 'terms-v1',
        'effective_at' => $effectiveAt,
    ]);
    [$imported] = importedConsentMembers($a, 1, $import->subHour());
    [$between] = importedConsentMembers($a, 1, $import->addDays(3));

    $this->artisan('compliance:grant-imported-consents', [
        '--brand' => $a->slug,
        '--granted-at' => $effectiveAt->toIso8601String(),
        '--joined-by' => $import->toIso8601String(),
    ])
        ->expectsOutputToContain('Granted 1 consent(s)')
        ->assertSuccessful();

    $row = Consent::withoutBrandScope()->where('subject_id', $imported)->sole();

    expect($row->granted_at->utc()->equalTo($effectiveAt))->toBeTrue()
        ->and(Consent::withoutBrandScope()->where('subject_id', $between)->count())->toBe(0);
});
