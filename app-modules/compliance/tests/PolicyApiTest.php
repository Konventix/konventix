<?php

declare(strict_types=1);

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Konventix\Compliance\Actions\BindPolicy;
use Konventix\Compliance\Actions\CreatePolicy;
use Konventix\Compliance\Actions\DraftPolicyVersion;
use Konventix\Compliance\Actions\PublishPolicyVersion;
use Konventix\Compliance\Actions\ReplacePolicyBindings;
use Konventix\Compliance\Enums\Permission;
use Konventix\Compliance\Enums\PolicyBindingKind;
use Konventix\Compliance\Exceptions\PolicyVersionSupersededException;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Compliance\Models\Policy;
use Konventix\Compliance\Models\PolicyBinding;
use Konventix\Compliance\Models\PolicyVersion;
use Konventix\Extensibility\Http\Middleware\RestrictApiHost;
use Konventix\Extensibility\Models\ApiToken;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\ExternalReference;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Spatie\Permission\PermissionRegistrar;

function policyApiVersionBody(string $label, array $overrides = []): array
{
    return array_replace([
        'version' => $label, 'contentMarkdown' => "# AGB\n\nText.", 'requiresConsent' => false,
        'lawfulBasis' => 'contract', 'effectiveAt' => null,
    ], $overrides);
}

/** A token whose only role is brand-scoped (team = the brand), not operator-level. */
function policyApiBrandToken(Brand $brand, array $permissions): string
{
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($brand->getKey());

    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create(['name' => 'Brand API '.uniqid(), 'guard_name' => 'web', 'brand_id' => $brand->getKey()]);
    $role->givePermissionTo($permissions);
    $secret = ApiToken::newSecret();
    $token = ApiToken::factory()->withSecret($secret)->create(['operator_id' => $brand->operator_id]);
    $token->assignRole($role);
    $registrar->setPermissionsTeamId(null);
    RestrictApiHost::flush();

    return $secret;
}

it('creates the purchase AGB as its own text, drafts and publishes a Markdown version', function (): void {
    [, , $secret] = apiTokenFor(['compliance.manage-policies', 'compliance.publish-policy']);

    $this->postJson(apiUrl('policies'), ['slug' => 'terms', 'name' => 'Allgemeine Geschäftsbedingungen', 'brand' => null], apiHeaders($secret))->assertStatus(201);
    $versionId = $this->postJson(apiUrl('policies/slug:terms/versions'), policyApiVersionBody('eventula-2026-02-10', [
        'reference' => 'setting:purchase_terms_and_conditions@2026-02-10',
    ]), apiHeaders($secret))->assertStatus(201)->assertJsonPath('data.state', 'draft')->json('data.id');

    $this->postJson(apiUrl("policies/slug:terms/versions/{$versionId}:publish"), ['effectiveAt' => '2026-02-10T00:00:00+01:00'], apiHeaders($secret))
        ->assertOk()->assertJsonPath('data.state', 'published')->assertJsonPath('data.effectiveAt', '2026-02-09T23:00:00+00:00');

    expect(PolicyVersion::withoutGlobalScopes()->findOrFail($versionId)->state->value)->toBe('published')
        ->and(Policy::withoutGlobalScopes()->where('slug', 'terms')->sole()->brand_id)->toBeNull();
});

it('keeps publication behind its own capability', function (): void {
    [, , $secret] = apiTokenFor(['compliance.manage-policies']);
    $this->postJson(apiUrl('policies'), ['slug' => 'privacy', 'name' => 'Datenschutz', 'brand' => null], apiHeaders($secret));
    $versionId = $this->postJson(apiUrl('policies/slug:privacy/versions'), policyApiVersionBody('v1', ['lawfulBasis' => 'legitimate_interest']), apiHeaders($secret))->json('data.id');

    $this->postJson(apiUrl("policies/slug:privacy/versions/{$versionId}:publish"), ['effectiveAt' => '2026-01-01'], apiHeaders($secret))->assertStatus(403);
    expect(PolicyVersion::withoutGlobalScopes()->findOrFail($versionId)->state->value)->toBe('draft');
});

it('creates a policy per brand slug and updates on a repeat', function (): void {
    [$operator, , $secret] = apiTokenFor(['compliance.manage-policies']);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);

    $this->postJson(apiUrl('policies'), ['slug' => 'house-rules', 'name' => 'Rules', 'brand' => 'sxlan'], apiHeaders($secret))
        ->assertStatus(201)->assertJsonPath('data.brand', 'sxlan');
    $this->postJson(apiUrl('policies'), ['slug' => 'house-rules', 'name' => 'House rules', 'brand' => 'sxlan'], apiHeaders($secret))
        ->assertOk()->assertJsonPath('data.name', 'House rules');
    // The operator's own text under the same slug is a different policy.
    $this->postJson(apiUrl('policies'), ['slug' => 'house-rules', 'name' => 'Operator rules', 'brand' => null], apiHeaders($secret))->assertStatus(201);

    expect(Policy::withoutGlobalScopes()->where('slug', 'house-rules')->count())->toBe(2)
        ->and(Policy::withoutGlobalScopes()->where('brand_id', $brand->getKey())->sole()->name)->toBe('House rules');
});

it('refuses an unknown brand slug with a 422 on the field', function (): void {
    [, , $secret] = apiTokenFor(['compliance.manage-policies']);

    $this->postJson(apiUrl('policies'), ['slug' => 'terms', 'name' => 'AGB', 'brand' => 'nope'], apiHeaders($secret))
        ->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors(['brand']);
    expect(Policy::withoutGlobalScopes()->count())->toBe(0);
});

it('answers a slug lookup operator-wide unless a brand is named', function (): void {
    [$operator, , $secret] = apiTokenFor(['compliance.manage-policies']);
    Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    $this->postJson(apiUrl('policies'), ['slug' => 'terms', 'name' => 'Operator', 'brand' => null], apiHeaders($secret))->assertStatus(201);
    $this->postJson(apiUrl('policies'), ['slug' => 'terms', 'name' => 'Brand', 'brand' => 'sxlan'], apiHeaders($secret))->assertStatus(201);
    $brandOnly = $this->postJson(apiUrl('policies'), ['slug' => 'only-brand', 'name' => 'B', 'brand' => 'sxlan'], apiHeaders($secret))->json('data.id');

    $operatorVersion = $this->postJson(apiUrl('policies/slug:terms/versions'), policyApiVersionBody('v1'), apiHeaders($secret))->assertStatus(201)->json('data.policyId');
    $brandVersion = $this->postJson(apiUrl('policies/slug:terms/versions?brand=sxlan'), policyApiVersionBody('v1'), apiHeaders($secret))->assertStatus(201)->json('data.policyId');

    expect(Policy::withoutGlobalScopes()->findOrFail($operatorVersion)->brand_id)->toBeNull()
        ->and(Policy::withoutGlobalScopes()->findOrFail($brandVersion)->name)->toBe('Brand');

    // Not guessed: a brand-only slug without ?brand is not found.
    $this->postJson(apiUrl('policies/slug:only-brand/versions'), policyApiVersionBody('v1'), apiHeaders($secret))->assertNotFound();
    $this->postJson(apiUrl("policies/{$brandOnly}/versions"), policyApiVersionBody('v1'), apiHeaders($secret))->assertStatus(201);
    $this->postJson(apiUrl('policies/slug:terms/versions?brand=nope'), policyApiVersionBody('v2'), apiHeaders($secret))->assertNotFound();
});

it('answers a repeated reference with the same version and refuses a duplicate label', function (): void {
    [, , $secret] = apiTokenFor(['compliance.manage-policies']);
    $this->postJson(apiUrl('policies'), ['slug' => 'terms', 'name' => 'AGB', 'brand' => null], apiHeaders($secret));
    $url = apiUrl('policies/slug:terms/versions');
    $body = policyApiVersionBody('v1', ['reference' => 'agb@1']);

    $first = $this->postJson($url, $body, apiHeaders($secret))->assertStatus(201)->json('data.id');
    $this->postJson($url, $body, apiHeaders($secret))->assertOk()->assertJsonPath('data.id', $first);
    $this->postJson($url, policyApiVersionBody('v1'), apiHeaders($secret))->assertStatus(422)->assertJsonValidationErrors(['version']);
    $this->postJson($url, policyApiVersionBody('v2', ['reference' => 'agb@1']), apiHeaders($secret))->assertOk()->assertJsonPath('data.id', $first);

    expect(PolicyVersion::withoutGlobalScopes()->count())->toBe(1);
    $row = ExternalReference::query()->sole();
    expect([$row->source, $row->entity_type, $row->reference, $row->entity_id])->toBe(['api', 'compliance.policy-version', 'agb@1', $first]);

    $this->postJson($url, policyApiVersionBody('v3', ['reference' => 'agb@3', 'source' => 'eventula']), apiHeaders($secret))->assertStatus(201);
    expect(ExternalReference::query()->where('source', 'eventula')->count())->toBe(1);
});

it('refuses a reference that belongs to a version of another policy', function (): void {
    [, , $secret] = apiTokenFor(['compliance.manage-policies']);
    $this->postJson(apiUrl('policies'), ['slug' => 'terms', 'name' => 'AGB', 'brand' => null], apiHeaders($secret));
    $this->postJson(apiUrl('policies'), ['slug' => 'privacy', 'name' => 'DS', 'brand' => null], apiHeaders($secret));
    $this->postJson(apiUrl('policies/slug:terms/versions'), policyApiVersionBody('v1', ['reference' => 'same']), apiHeaders($secret))->assertStatus(201);

    $this->postJson(apiUrl('policies/slug:privacy/versions'), policyApiVersionBody('v1', ['reference' => 'same']), apiHeaders($secret))
        ->assertStatus(409)->assertJsonPath('code', 'external_reference_conflict');
    expect(PolicyVersion::withoutGlobalScopes()->count())->toBe(1);
});

it('needs an effective date to publish and supersedes the previous version', function (): void {
    [, , $secret] = apiTokenFor(['compliance.manage-policies', 'compliance.publish-policy']);
    $this->postJson(apiUrl('policies'), ['slug' => 'terms', 'name' => 'AGB', 'brand' => null], apiHeaders($secret));
    $first = $this->postJson(apiUrl('policies/slug:terms/versions'), policyApiVersionBody('v1'), apiHeaders($secret))->json('data.id');
    $second = $this->postJson(apiUrl('policies/slug:terms/versions'), policyApiVersionBody('v2', ['effectiveAt' => '2026-03-01T00:00:00Z']), apiHeaders($secret))->json('data.id');

    $this->postJson(apiUrl("policies/slug:terms/versions/{$first}:publish"), [], apiHeaders($secret))->assertStatus(422)->assertJsonValidationErrors(['effectiveAt']);
    $this->postJson(apiUrl("policies/slug:terms/versions/{$first}:publish"), ['effectiveAt' => '2026-02-01'], apiHeaders($secret))->assertOk();
    $this->postJson(apiUrl("policies/slug:terms/versions/{$second}:publish"), [], apiHeaders($secret))->assertOk();
    // A retry is a no-op; a superseded version cannot return.
    $this->postJson(apiUrl("policies/slug:terms/versions/{$second}:publish"), [], apiHeaders($secret))->assertOk();
    $this->postJson(apiUrl("policies/slug:terms/versions/{$first}:publish"), ['effectiveAt' => '2026-02-01'], apiHeaders($secret))->assertStatus(409);

    expect(PolicyVersion::withoutGlobalScopes()->findOrFail($first)->state->value)->toBe('superseded')
        ->and(PolicyVersion::withoutGlobalScopes()->findOrFail($second)->state->value)->toBe('published');
});

it('404s a version that belongs to another policy', function (): void {
    [, , $secret] = apiTokenFor(['compliance.manage-policies', 'compliance.publish-policy']);
    $this->postJson(apiUrl('policies'), ['slug' => 'terms', 'name' => 'AGB', 'brand' => null], apiHeaders($secret));
    $this->postJson(apiUrl('policies'), ['slug' => 'privacy', 'name' => 'DS', 'brand' => null], apiHeaders($secret));
    $version = $this->postJson(apiUrl('policies/slug:terms/versions'), policyApiVersionBody('v1'), apiHeaders($secret))->json('data.id');

    $this->postJson(apiUrl("policies/slug:privacy/versions/{$version}:publish"), ['effectiveAt' => '2026-02-01'], apiHeaders($secret))->assertNotFound();
});

it('replaces the binding set: unbinds the unlisted, keeps the kept, binds the new', function (): void {
    [$operator, , $secret] = apiTokenFor(['compliance.manage-policies', 'compliance.manage-policy-bindings']);
    Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    $this->postJson(apiUrl('policies'), ['slug' => 'terms', 'name' => 'AGB', 'brand' => null], apiHeaders($secret));
    $url = apiUrl('policies/slug:terms/bindings');
    [$a, $b, $c] = [(string) Str::ulid(), (string) Str::ulid(), (string) Str::ulid()];

    $first = $this->putJson($url, ['bindings' => [
        ['kind' => 'event', 'targetKey' => $a, 'brand' => null],
        ['kind' => 'event', 'targetKey' => $b, 'brand' => null],
        ['kind' => 'settlement_provider', 'targetKey' => 'stripe'],
    ]], apiHeaders($secret))->assertOk()->assertJsonCount(3, 'data')->json('data');
    $keptId = collect($first)->firstWhere('targetKey', $a)['id'];

    $this->putJson($url, ['bindings' => [
        ['kind' => 'event', 'targetKey' => $a, 'brand' => null],
        ['kind' => 'event', 'targetKey' => $c, 'brand' => 'sxlan'],
    ]], apiHeaders($secret))->assertOk()->assertJsonCount(2, 'data');

    $rows = PolicyBinding::withoutGlobalScopes()->orderBy('target_key')->get();
    expect($rows->pluck('target_key')->sort()->values()->all())->toBe(collect([$a, $c])->sort()->values()->all())
        ->and($rows->firstWhere('target_key', $a)->getKey())->toBe($keptId)
        ->and($rows->firstWhere('target_key', $c)->brand_id)->not->toBeNull();

    $this->putJson($url, ['bindings' => []], apiHeaders($secret))->assertOk()->assertJsonCount(0, 'data');
    expect(PolicyBinding::withoutGlobalScopes()->count())->toBe(0);
});

it('validates binding kind and target like the console', function (): void {
    [, , $secret] = apiTokenFor(['compliance.manage-policy-bindings', 'compliance.manage-policies']);
    $this->postJson(apiUrl('policies'), ['slug' => 'terms', 'name' => 'AGB', 'brand' => null], apiHeaders($secret));
    $url = apiUrl('policies/slug:terms/bindings');

    $this->putJson($url, ['bindings' => [['kind' => 'galaxy', 'targetKey' => 'x']]], apiHeaders($secret))->assertStatus(422)->assertJsonValidationErrors(['bindings.0.kind']);
    $this->putJson($url, ['bindings' => [['kind' => 'event', 'targetKey' => 'not-a-ulid']]], apiHeaders($secret))->assertStatus(422)->assertJsonValidationErrors(['bindings.0.targetKey']);
    $this->putJson($url, ['bindings' => [['kind' => 'event', 'targetKey' => (string) Str::ulid(), 'brand' => 'nope']]], apiHeaders($secret))->assertStatus(422)->assertJsonValidationErrors(['bindings.0.brand']);
    $this->putJson($url, [], apiHeaders($secret))->assertStatus(422);
});

it('keeps a failed replacement atomic', function (): void {
    [, , $secret] = apiTokenFor(['compliance.manage-policy-bindings']);
    $policy = Policy::factory()->create(['brand_id' => null, 'slug' => 'terms']);
    $keep = (string) Str::ulid();
    app(BindPolicy::class)($policy, PolicyBindingKind::Event, $keep, null);

    $this->app->bind(BindPolicy::class, fn () => new class
    {
        public function __invoke(): never
        {
            throw new RuntimeException('boom');
        }
    });

    $this->putJson(apiUrl('policies/slug:terms/bindings'), ['bindings' => [['kind' => 'event', 'targetKey' => (string) Str::ulid()]]], apiHeaders($secret))->assertStatus(500);
    expect(PolicyBinding::withoutGlobalScopes()->pluck('target_key')->all())->toBe([$keep]);
});

it('keeps binding changes behind their own capability', function (): void {
    [, , $secret] = apiTokenFor(['compliance.manage-policies']);
    $this->postJson(apiUrl('policies'), ['slug' => 'terms', 'name' => 'AGB', 'brand' => null], apiHeaders($secret));

    $this->putJson(apiUrl('policies/slug:terms/bindings'), ['bindings' => []], apiHeaders($secret))->assertStatus(403);
});

it('lets a brand-scoped token write its own brand only, never the operator\'s texts', function (): void {
    [$operator, , $operatorSecret] = apiTokenFor(['compliance.manage-policies']);
    $mine = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'other']);
    $this->postJson(apiUrl('policies'), ['slug' => 'terms', 'name' => 'Operator', 'brand' => null], apiHeaders($operatorSecret))->assertStatus(201);
    $this->postJson(apiUrl('policies'), ['slug' => 'terms', 'name' => 'Other', 'brand' => 'other'], apiHeaders($operatorSecret))->assertStatus(201);
    $secret = policyApiBrandToken($mine, ['compliance.manage-policies', 'platform.access-admin']);

    $this->postJson(apiUrl('policies'), ['slug' => 'terms', 'name' => 'Mine', 'brand' => 'sxlan'], apiHeaders($secret))->assertStatus(201);
    $this->postJson(apiUrl('policies'), ['slug' => 'terms', 'name' => 'X', 'brand' => null], apiHeaders($secret))->assertStatus(403);
    $this->postJson(apiUrl('policies'), ['slug' => 'terms', 'name' => 'X', 'brand' => 'other'], apiHeaders($secret))->assertStatus(422)->assertJsonValidationErrors(['brand']);
    // Operator-wide and other brands' policies do not exist for it.
    $this->postJson(apiUrl('policies/slug:terms/versions'), policyApiVersionBody('v1'), apiHeaders($secret))->assertNotFound();
    $this->postJson(apiUrl('policies/slug:terms/versions?brand=other'), policyApiVersionBody('v1'), apiHeaders($secret))->assertNotFound();
    $this->postJson(apiUrl('policies/slug:terms/versions?brand=sxlan'), policyApiVersionBody('v1'), apiHeaders($secret))->assertStatus(201);
});

it('dry-runs every policy write without keeping anything', function (): void {
    [, , $secret] = apiTokenFor(['compliance.manage-policies', 'compliance.publish-policy', 'compliance.manage-policy-bindings']);

    $this->postJson(apiUrl('policies?dryRun=true'), ['slug' => 'terms', 'name' => 'AGB', 'brand' => null], apiHeaders($secret))->assertStatus(201);
    expect(Policy::withoutGlobalScopes()->count())->toBe(0);

    $this->postJson(apiUrl('policies'), ['slug' => 'terms', 'name' => 'AGB', 'brand' => null], apiHeaders($secret));
    $this->postJson(apiUrl('policies/slug:terms/versions?dryRun=true'), policyApiVersionBody('v1', ['reference' => 'r1']), apiHeaders($secret))->assertStatus(201);
    expect(PolicyVersion::withoutGlobalScopes()->count())->toBe(0)->and(ExternalReference::query()->count())->toBe(0);

    $id = $this->postJson(apiUrl('policies/slug:terms/versions'), policyApiVersionBody('v1'), apiHeaders($secret))->json('data.id');
    $this->postJson(apiUrl("policies/slug:terms/versions/{$id}:publish?dryRun=true"), ['effectiveAt' => '2026-01-01'], apiHeaders($secret))->assertOk();
    expect(PolicyVersion::withoutGlobalScopes()->findOrFail($id)->state->value)->toBe('draft');

    $this->putJson(apiUrl('policies/slug:terms/bindings?dryRun=true'), ['bindings' => [['kind' => 'settlement_provider', 'targetKey' => 'stripe']]], apiHeaders($secret))->assertOk();
    expect(PolicyBinding::withoutGlobalScopes()->count())->toBe(0);
});

it('marks the Actions dry-run safe because their events are audited inside the transaction', function (): void {
    foreach ([CreatePolicy::class, DraftPolicyVersion::class, PublishPolicyVersion::class, ReplacePolicyBindings::class] as $action) {
        expect($action)->toImplement(DryRunSafe::class);
    }
});

it('answers a concurrent duplicate slug with a 409 problem, not a 500', function (): void {
    [, , $secret] = apiTokenFor(['compliance.manage-policies']);
    $this->app->bind(CreatePolicy::class, fn () => new class
    {
        public static function capability(): BackedEnum
        {
            return Permission::ManagePolicies;
        }

        public function __invoke(): never
        {
            throw new UniqueConstraintViolationException('pgsql', 'insert', [], new PDOException('duplicate'));
        }
    });

    $this->postJson(apiUrl('policies'), ['slug' => 'terms', 'name' => 'AGB', 'brand' => null], apiHeaders($secret))->assertStatus(409);
});

it('rejects duplicate bindings in one request', function (): void {
    [, , $secret] = apiTokenFor(['compliance.manage-policy-bindings', 'compliance.manage-policies']);
    $this->postJson(apiUrl('policies'), ['slug' => 'terms', 'name' => 'AGB', 'brand' => null], apiHeaders($secret));
    $a = (string) Str::ulid();

    $this->putJson(apiUrl('policies/slug:terms/bindings'), ['bindings' => [
        ['kind' => 'event', 'targetKey' => $a], ['kind' => 'event', 'targetKey' => $a],
    ]], apiHeaders($secret))->assertStatus(422)->assertJsonPath('code', 'validation_failed');
    expect(PolicyBinding::withoutGlobalScopes()->count())->toBe(0);
});

it('leaves another policy\'s bindings alone when replacing', function (): void {
    [, , $secret] = apiTokenFor(['compliance.manage-policy-bindings', 'compliance.manage-policies']);
    $this->postJson(apiUrl('policies'), ['slug' => 'terms', 'name' => 'AGB', 'brand' => null], apiHeaders($secret));
    $other = Policy::factory()->create(['brand_id' => null, 'slug' => 'privacy']);
    app(BindPolicy::class)($other, PolicyBindingKind::SettlementProvider, 'stripe', null);

    $this->putJson(apiUrl('policies/slug:terms/bindings'), ['bindings' => []], apiHeaders($secret))->assertOk();
    expect(PolicyBinding::withoutGlobalScopes()->where('policy_id', $other->getKey())->count())->toBe(1);
});

it('answers 403 before validating when publication is not permitted', function (): void {
    [, , $secret] = apiTokenFor(['compliance.manage-policies']);
    $this->postJson(apiUrl('policies'), ['slug' => 'terms', 'name' => 'AGB', 'brand' => null], apiHeaders($secret));
    $id = $this->postJson(apiUrl('policies/slug:terms/versions'), policyApiVersionBody('v1'), apiHeaders($secret))->json('data.id');

    $this->postJson(apiUrl("policies/slug:terms/versions/{$id}:publish"), [], apiHeaders($secret))->assertStatus(403);
});

it('decides publication on the locked state: a version superseded meanwhile cannot return', function (): void {
    [, , $secret] = apiTokenFor(['compliance.manage-policies', 'compliance.publish-policy']);
    $this->postJson(apiUrl('policies'), ['slug' => 'terms', 'name' => 'AGB', 'brand' => null], apiHeaders($secret));
    $first = $this->postJson(apiUrl('policies/slug:terms/versions'), policyApiVersionBody('v1', ['effectiveAt' => '2026-01-01T00:00:00Z']), apiHeaders($secret))->json('data.id');
    $second = $this->postJson(apiUrl('policies/slug:terms/versions'), policyApiVersionBody('v2', ['effectiveAt' => '2026-02-01T00:00:00Z']), apiHeaders($secret))->json('data.id');
    $stale = PolicyVersion::withoutGlobalScopes()->findOrFail($first); // read as a draft, before the other publish
    $this->postJson(apiUrl("policies/slug:terms/versions/{$first}:publish"), [], apiHeaders($secret))->assertOk();
    $this->postJson(apiUrl("policies/slug:terms/versions/{$second}:publish"), [], apiHeaders($secret))->assertOk();

    expect(fn () => (new PublishPolicyVersion)($stale))->toThrow(PolicyVersionSupersededException::class)
        ->and(PolicyVersion::withoutGlobalScopes()->where('state', 'published')->count())->toBe(1);
});

it('audits token-driven binding changes as the token, on behalf of its issuer', function (): void {
    [, $token, $secret] = apiTokenFor(['compliance.manage-policies', 'compliance.manage-policy-bindings']);
    $this->postJson(apiUrl('policies'), ['slug' => 'terms', 'name' => 'AGB', 'brand' => null], apiHeaders($secret));
    $before = AuditLogEntry::query()->count();

    $this->putJson(apiUrl('policies/slug:terms/bindings'), ['bindings' => [
        ['kind' => 'settlement_provider', 'targetKey' => 'stripe'],
    ]], apiHeaders($secret))->assertOk();
    $this->putJson(apiUrl('policies/slug:terms/bindings'), ['bindings' => []], apiHeaders($secret))->assertOk();

    $rows = AuditLogEntry::query()->whereIn('action', ['compliance.policy.bound', 'compliance.policy.unbound'])->get();
    expect($rows)->not->toBeEmpty()
        ->and(AuditLogEntry::query()->count())->toBeGreaterThan($before);

    foreach ($rows as $row) {
        expect($row->actor_type)->toBe('api_token')
            ->and($row->actor_id)->toBe((string) $token->getKey())
            ->and($row->actor_user_id)->toBeNull()
            ->and($row->on_behalf_of_user_id)->toBe($token->issued_by_user_id);
    }
});

it('answers 403 before 404 for a token without the route\'s capability (step 5, §7 #4)', function (): void {
    [, , $secret] = apiTokenFor(['compliance.view-policies']);
    $unknown = '01JZZZZZZZZZZZZZZZZZZZZZZZ';

    $this->postJson(apiUrl("policies/{$unknown}/versions"), policyApiVersionBody('v1'), apiHeaders($secret))->assertStatus(403);
    $this->postJson(apiUrl("policies/{$unknown}/versions/{$unknown}:publish"), ['effectiveAt' => '2026-01-01'], apiHeaders($secret))->assertStatus(403);
    $this->putJson(apiUrl("policies/{$unknown}/bindings"), ['bindings' => []], apiHeaders($secret))->assertStatus(403);
});
