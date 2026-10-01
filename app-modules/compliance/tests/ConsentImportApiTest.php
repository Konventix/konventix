<?php

declare(strict_types=1);

use Illuminate\Testing\TestResponse;
use Konventix\Compliance\Actions\DraftReferencedPolicyVersion;
use Konventix\Compliance\Actions\Imports\ImportConsents;
use Konventix\Compliance\Models\Consent;
use Konventix\Compliance\Models\Policy;
use Konventix\Compliance\Models\PolicyVersion;
use Konventix\Compliance\Support\OutstandingConsentCounts;
use Konventix\Identity\Actions\Imports\ImportAccount;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\ExternalReferences\ExternalReferences;
use Konventix\Platform\Imports\ImportSummaryContributor;
use Konventix\Platform\Models\Brand;

/**
 * @return array{0: Brand, 1: string, 2: PolicyVersion, 3: list<User>}
 */
function consentImportFixture(array $permissions = ['platform.import-data', 'compliance.view-consents'], int $users = 3): array
{
    [$operator, , $secret] = apiTokenFor($permissions);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    Artisan::call('permissions:sync');

    $version = app(BrandContext::class)->withBrand($brand, fn (): PolicyVersion => PolicyVersion::factory()
        ->for(Policy::factory()->terms())->published()->create(['version' => 'terms-v1']));

    $created = [];

    foreach (range(1, $users) as $n) {
        $user = User::factory()->create();
        BrandMembership::factory()->create(['user_id' => $user->getKey(), 'brand_id' => $brand->getKey(), 'created_at' => '2026-09-22 17:00:00']);
        app(ExternalReferences::class)->record('eventula', 'identity.account', "user:{$n}", (string) $brand->getKey(), (string) $user->getKey());
        $created[] = $user;
    }

    return [$brand, $secret, $version, $created];
}

function importConsents(object $test, string $secret, array $items, string $query = 'source=eventula'): TestResponse
{
    return $test->postJson(apiUrl("brands/sxlan/imports/consents?{$query}"), ['items' => $items], apiHeaders($secret));
}

function consentItem(array $overrides = []): array
{
    return ['policy' => 'terms', 'version' => 'current', 'grantedAt' => '2026-10-20T10:00:00Z', 'accounts' => ['user:1', 'user:2'], ...$overrides];
}

it('grants a named version to exactly the listed accounts, never over a withdrawal', function (): void {
    [$brand, $secret, $version, [$buyer, $withdrawn, $nonBuyer]] = consentImportFixture();
    app(BrandContext::class)->withBrand($brand, fn () => Consent::factory()->withdrawn()->create(['subject_id' => $withdrawn->getKey(), 'policy_version_id' => $version->getKey()]));

    importConsents($this, $secret, [consentItem()])
        ->assertOk()->assertJsonPath('data.0.status', 'created')
        ->assertJsonPath('data.0.meta.granted', 1)->assertJsonPath('data.0.meta.skipped', 1)->assertJsonPath('data.0.meta.unknown', []);

    $row = Consent::withoutGlobalScopes()->where('subject_id', $buyer->getKey())->sole();
    expect($row->capture_context)->toBe('eventula')
        ->and($row->granted_at->toIso8601String())->toBe('2026-10-20T10:00:00+00:00')
        ->and($row->brand_id)->toBe((string) $brand->getKey())
        ->and(Consent::withoutGlobalScopes()->where('subject_id', $withdrawn->getKey())->sole()->withdrawn_at)->not->toBeNull()
        ->and(Consent::withoutGlobalScopes()->where('subject_id', $nonBuyer->getKey())->exists())->toBeFalse();
});

it('judges the current version at the real import time, not at the consent date', function (): void {
    [, $secret] = consentImportFixture();

    importConsents($this, $secret, [consentItem(['grantedAt' => '2001-01-01T00:00:00Z', 'accounts' => ['user:1']])])
        ->assertOk()->assertJsonPath('data.0.status', 'created');

    $row = Consent::withoutGlobalScopes()->sole();
    expect($row->granted_at->year)->toBe(2001)->and($row->created_at->year)->toBe((int) now()->year);
});

it('takes the version row lock before reading what is on record', function (): void {
    [, $secret] = consentImportFixture();
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = strtolower($query->sql);
    });

    importConsents($this, $secret, [consentItem(['accounts' => ['user:1']])])->assertOk();

    $lock = collect($queries)->search(fn (string $sql): bool => str_contains($sql, 'from "policy_versions"') && str_contains($sql, 'for update'));
    $read = collect($queries)->search(fn (string $sql): bool => str_contains($sql, 'from "consents"') && str_contains($sql, 'policy_version_id'));
    expect($lock)->not->toBeFalse()->and($read)->not->toBeFalse()->and($lock)->toBeLessThan($read);
});

it('locks the version in grant-imported too', function (): void {
    [, $secret] = consentImportFixture();
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = strtolower($query->sql);
    });

    $this->postJson(apiUrl('brands/sxlan/consents:grant-imported'), ['grantedAt' => '2026-09-22T18:00:00Z'], apiHeaders($secret))->assertOk();

    expect(collect($queries)->contains(fn (string $sql): bool => str_contains($sql, 'from "policy_versions"') && str_contains($sql, 'for update')))->toBeTrue();
});

it('refuses a future joinedBy and reports a fully repeated item as existing', function (): void {
    [, $secret] = consentImportFixture();
    $this->postJson(apiUrl('brands/sxlan/consents:grant-imported'), ['grantedAt' => '2026-09-22T18:00:00Z', 'joinedBy' => now()->addDay()->toIso8601String()], apiHeaders($secret))->assertStatus(422);

    importConsents($this, $secret, [consentItem(['accounts' => ['user:1']])])->assertJsonPath('data.0.status', 'created');
    importConsents($this, $secret, [consentItem(['accounts' => ['user:1']])])
        ->assertJsonPath('data.0.status', 'existing')->assertJsonPath('data.0.meta.skipped', 1);
});

it('keeps the account entity type in step with Identity', function (): void {
    expect(ImportConsents::ACCOUNT_ENTITY)->toBe(ImportAccount::ENTITY);
});

it('a repeat and a duplicate account in one batch grant nothing twice', function (): void {
    [, $secret] = consentImportFixture();

    importConsents($this, $secret, [consentItem(['accounts' => ['user:1', 'user:1']]), consentItem(['accounts' => ['user:1']])])
        ->assertOk()
        ->assertJsonPath('data.0.meta.granted', 1)->assertJsonPath('data.0.meta.skipped', 0)
        ->assertJsonPath('data.1.meta.granted', 0)->assertJsonPath('data.1.meta.skipped', 1);

    expect(Consent::withoutGlobalScopes()->count())->toBe(1);
});

it('a consent imported with a historical date leaves the member not outstanding', function (): void {
    [$brand, $secret] = consentImportFixture(users: 2);
    $counts = fn (): array => app(OutstandingConsentCounts::class)->for($brand);

    expect($counts())->toBe([['policy' => 'terms', 'version' => 'terms-v1', 'count' => 2]]);

    importConsents($this, $secret, [consentItem(['grantedAt' => '2021-12-14T21:57:56Z', 'accounts' => ['user:1']])])->assertOk();

    expect($counts())->toBe([['policy' => 'terms', 'version' => 'terms-v1', 'count' => 1]]);
    $this->getJson(apiUrl('brands/sxlan/consents/summary'), apiHeaders($secret))->assertOk()
        ->assertJsonPath('data', [['policy' => 'terms', 'version' => 'terms-v1', 'captureContext' => 'eventula', 'count' => 1]])
        ->assertJsonPath('outstanding', [['policy' => 'terms', 'version' => 'terms-v1', 'count' => 1]]);
});

it('accepts a published version by reference whatever its effective date', function (): void {
    [$brand, $secret, $version] = consentImportFixture();
    $version->forceFill(['effective_at' => now()->addYear()])->save();
    app(ExternalReferences::class)->record('eventula', DraftReferencedPolicyVersion::ENTITY, 'terms-2027', (string) $brand->getKey(), (string) $version->getKey());

    importConsents($this, $secret, [consentItem(['version' => 'terms-2027', 'accounts' => ['user:1']])])
        ->assertOk()->assertJsonPath('data.0.meta.granted', 1);
});

it('refuses a draft or unknown version and an unknown policy, per item', function (): void {
    [$brand, $secret, $version] = consentImportFixture();
    $draft = app(BrandContext::class)->withBrand($brand, fn () => PolicyVersion::factory()->create(['policy_id' => $version->policy_id, 'version' => 'draft']));
    app(ExternalReferences::class)->record('eventula', DraftReferencedPolicyVersion::ENTITY, 'draft', (string) $brand->getKey(), (string) $draft->getKey());

    importConsents($this, $secret, [consentItem(['version' => 'draft']), consentItem(['version' => 'nope']), consentItem(['policy' => 'missing']), consentItem(['accounts' => []])])
        ->assertOk()
        ->assertJsonPath('data.0.problem.code', 'validation_failed')
        ->assertJsonPath('data.1.problem.code', 'validation_failed')
        ->assertJsonPath('data.2.problem.code', 'validation_failed')
        ->assertJsonPath('data.3.problem.code', 'validation_failed');

    expect(Consent::withoutGlobalScopes()->count())->toBe(0);
});

it('resolves account references only inside the path brand', function (): void {
    [$brand, $secret] = consentImportFixture(users: 1);
    $other = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'other']);
    $stranger = User::factory()->create();
    app(ExternalReferences::class)->record('eventula', 'identity.account', 'user:99', (string) $other->getKey(), (string) $stranger->getKey());

    importConsents($this, $secret, [consentItem(['accounts' => ['user:1', 'user:99']])])
        ->assertOk()->assertJsonPath('data.0.meta.granted', 1)->assertJsonPath('data.0.meta.skipped', 1)->assertJsonPath('data.0.meta.unknown', ['user:99']);

    expect(Consent::withoutGlobalScopes()->where('subject_id', $stranger->getKey())->exists())->toBeFalse();
});

it('falls back to the operator-wide text when the brand has none', function (): void {
    [$brand, $secret] = consentImportFixture(users: 1);
    $wide = PolicyVersion::factory()->operatorWide()->for(Policy::factory()->state(['brand_id' => null, 'slug' => 'privacy']))->published()->create(['version' => 'privacy-v1']);

    importConsents($this, $secret, [consentItem(['policy' => 'privacy', 'accounts' => ['user:1']])])
        ->assertOk()->assertJsonPath('data.0.meta.granted', 1);

    expect(Consent::withoutGlobalScopes()->sole()->policy_version_id)->toBe((string) $wide->getKey());
});

it('writes nothing on a dry run and needs the import capability', function (): void {
    [, $secret] = consentImportFixture();

    importConsents($this, $secret, [consentItem()], 'source=eventula&dryRun=true')->assertOk()->assertHeader('Konventix-Dry-Run', 'true')
        ->assertJsonPath('data.0.meta.granted', 2);
    expect(Consent::withoutGlobalScopes()->count())->toBe(0);

    [, , $viewOnly] = apiTokenFor(['compliance.view-consents']);
    importConsents($this, $viewOnly, [consentItem()])->assertOk()->assertJsonPath('data.0.problem.code', 'forbidden');
});

it('grants the required versions to the brand members, dated and cut off, never over a withdrawal', function (): void {
    [$brand, $secret, $version, [$a, $b]] = consentImportFixture();
    app(BrandContext::class)->withBrand($brand, fn () => Consent::factory()->withdrawn()->create(['subject_id' => $b->getKey(), 'policy_version_id' => $version->getKey()]));

    $url = apiUrl('brands/sxlan/consents:grant-imported');
    $this->postJson($url, ['grantedAt' => '2026-09-22T18:00:00Z', 'dryRun' => true], apiHeaders($secret))
        ->assertOk()->assertJsonPath('data', ['members' => 3, 'granted' => 2, 'skipped' => 1]);
    expect(Consent::withoutGlobalScopes()->count())->toBe(1);

    $this->postJson($url, ['grantedAt' => '2026-09-22T18:00:00Z'], apiHeaders($secret))
        ->assertOk()->assertJsonPath('data', ['members' => 3, 'granted' => 2, 'skipped' => 1]);
    expect(Consent::withoutGlobalScopes()->where('subject_id', $a->getKey())->sole()->capture_context)->toBe('eventula-import');

    $this->postJson($url, ['grantedAt' => '2026-09-22T18:00:00Z'], apiHeaders($secret))->assertJsonPath('data.granted', 0);
    $this->postJson($url, [], apiHeaders($secret))->assertStatus(422);
});

it('summarises granted consents by version and capture context, behind its own capability', function (): void {
    [, $secret, $version] = consentImportFixture();
    importConsents($this, $secret, [consentItem()])->assertOk();

    $this->getJson(apiUrl('brands/sxlan/consents/summary'), apiHeaders($secret))->assertOk()
        ->assertJsonPath('data.0.count', 2)->assertJsonPath('outstanding.0.count', 1);

    [, , $noView] = apiTokenFor(['platform.import-data']);
    $this->getJson(apiUrl('brands/sxlan/consents/summary'), apiHeaders($noView))->assertForbidden();
});

it('reports consent counts through the import summary contributor', function (): void {
    [$brand, $secret] = consentImportFixture();
    importConsents($this, $secret, [consentItem()])->assertOk();

    $summary = collect(iterator_to_array(app()->tagged('konventix.import-summary')))
        ->first(fn (ImportSummaryContributor $c): bool => $c->key() === 'consents');

    expect($summary->summarize((string) $brand->getKey(), now()->subHour()))->toBe(['granted' => 2, 'grantedSince' => 2, 'outstanding' => 1]);
});
