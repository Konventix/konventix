<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Compliance\Enums\DataSubjectRequestState;
use Konventix\Compliance\Events\SubjectRequestRefused;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Compliance\Models\DataSubjectRequest;
use Konventix\Compliance\Models\PolicyVersion;
use Konventix\Compliance\Models\RetentionClock;
use Konventix\Compliance\Models\RetentionRule;
use Konventix\Extensibility\Http\Middleware\RestrictApiHost;
use Konventix\Extensibility\Models\ApiToken;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/** A token whose only role is brand-scoped, however its permissions were granted. */
function complianceExtApiBrandToken(Brand $brand, array $permissions): string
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

function complianceExtVersionBody(string $label, array $overrides = []): array
{
    return array_replace(['version' => $label, 'contentMarkdown' => "# Text\n\nBody.", 'requiresConsent' => false, 'lawfulBasis' => 'contract', 'effectiveAt' => null], $overrides);
}

function complianceExtRuleBody(array $overrides = []): array
{
    return array_replace(['dataCategory' => 'messaging.delivery-log', 'retentionMonths' => 12, 'clockStart' => 'record_age', 'description' => null, 'active' => true, 'brand' => null], $overrides);
}

it('lists and shows policies with versions and bindings, text only in one version', function (): void {
    [$operator, , $secret] = apiTokenFor(['compliance.manage-policies', 'compliance.view-policies', 'compliance.publish-policy']);
    Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    $this->postJson(apiUrl('policies'), ['slug' => 'terms', 'name' => 'AGB', 'brand' => null], apiHeaders($secret))->assertStatus(201);
    $this->postJson(apiUrl('policies'), ['slug' => 'rules', 'name' => 'Rules', 'brand' => 'sxlan'], apiHeaders($secret))->assertStatus(201);
    $versionId = $this->postJson(apiUrl('policies/slug:terms/versions'), complianceExtVersionBody('v1'), apiHeaders($secret))->json('data.id');
    $this->postJson(apiUrl("policies/slug:terms/versions/{$versionId}:publish"), ['effectiveAt' => '2026-02-01'], apiHeaders($secret))->assertOk();

    $list = $this->getJson(apiUrl('policies'), apiHeaders($secret))->assertOk()->assertJsonCount(2, 'data');
    expect(collect($list->json('data'))->firstWhere('slug', 'terms'))->toMatchArray(['brand' => null, 'publishedVersion' => 'v1'])
        ->and(collect($list->json('data'))->firstWhere('slug', 'terms')['versions'])->toBeNull();

    $this->getJson(apiUrl('policies?brand=sxlan'), apiHeaders($secret))->assertOk()->assertJsonCount(2, 'data');
    $this->getJson(apiUrl('policies?search=rul'), apiHeaders($secret))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.brand', 'sxlan');

    $show = $this->getJson(apiUrl('policies/slug:terms'), apiHeaders($secret))->assertOk()
        ->assertJsonPath('data.versions.0.version', 'v1')->assertJsonPath('data.versions.0.contentMarkdown', null);
    expect($show->json('data.bindings'))->toBe([]);

    $this->getJson(apiUrl("policies/slug:terms/versions/{$versionId}"), apiHeaders($secret))->assertOk()
        ->assertJsonPath('data.contentMarkdown', "# Text\n\nBody.");
    $this->getJson(apiUrl('policies/slug:nope'), apiHeaders($secret))->assertNotFound();
});

it('keeps another brand\'s policy and the operator\'s own text from a brand token, and refuses it without the capability', function (): void {
    [$operator, , $operatorSecret] = apiTokenFor(['compliance.manage-policies']);
    $mine = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'other']);
    $this->postJson(apiUrl('policies'), ['slug' => 'terms', 'name' => 'Operator', 'brand' => null], apiHeaders($operatorSecret));
    $this->postJson(apiUrl('policies'), ['slug' => 'terms', 'name' => 'Other', 'brand' => 'other'], apiHeaders($operatorSecret));
    $this->postJson(apiUrl('policies'), ['slug' => 'terms', 'name' => 'Mine', 'brand' => 'sxlan'], apiHeaders($operatorSecret));
    $brandSecret = complianceExtApiBrandToken($mine, ['compliance.view-policies', 'platform.access-admin']);

    $this->getJson(apiUrl('policies'), apiHeaders($brandSecret))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Mine');
    $this->getJson(apiUrl('policies/slug:terms?brand=other'), apiHeaders($brandSecret))->assertNotFound();
    $this->getJson(apiUrl('policies?brand=other'), apiHeaders($brandSecret))->assertNotFound();

    [, , $noCapability] = apiTokenFor(['compliance.manage-policies']);
    $this->getJson(apiUrl('policies'), apiHeaders($noCapability))->assertForbidden();
});

it('edits a draft version and refuses a published one, audited with the token', function (): void {
    [, $token, $secret] = apiTokenFor(['compliance.manage-policies', 'compliance.publish-policy']);
    $this->postJson(apiUrl('policies'), ['slug' => 'terms', 'name' => 'AGB', 'brand' => null], apiHeaders($secret));
    $first = $this->postJson(apiUrl('policies/slug:terms/versions'), complianceExtVersionBody('v1'), apiHeaders($secret))->json('data.id');
    $second = $this->postJson(apiUrl('policies/slug:terms/versions'), complianceExtVersionBody('v2'), apiHeaders($secret))->json('data.id');

    $this->putJson(apiUrl("policies/slug:terms/versions/{$first}"), complianceExtVersionBody('v1b', ['contentMarkdown' => 'Changed', 'requiresConsent' => true]), apiHeaders($secret))
        ->assertOk()->assertJsonPath('data.version', 'v1b')->assertJsonPath('data.contentMarkdown', 'Changed')->assertJsonPath('data.requiresConsent', true);
    expect(PolicyVersion::withoutGlobalScopes()->findOrFail($first)->content)->toBe('Changed');

    $entry = AuditLogEntry::query()->where('action', 'compliance.policy-version-updated')->sole();
    expect($entry->actor_type)->toBe('api_token')->and($entry->actor_id)->toBe((string) $token->getKey())->and($entry->subject_id)->toBe($first)
        ->and(json_encode($entry->context))->not->toContain('Changed');

    // A label the policy has: 422; a published version stays as it is: 409.
    $this->putJson(apiUrl("policies/slug:terms/versions/{$first}"), complianceExtVersionBody('v2'), apiHeaders($secret))->assertStatus(422)->assertJsonValidationErrors(['version']);
    $this->postJson(apiUrl("policies/slug:terms/versions/{$second}:publish"), ['effectiveAt' => '2026-02-01'], apiHeaders($secret))->assertOk();
    $this->putJson(apiUrl("policies/slug:terms/versions/{$second}"), complianceExtVersionBody('v2', ['contentMarkdown' => 'Rewritten']), apiHeaders($secret))->assertStatus(409);
    expect(PolicyVersion::withoutGlobalScopes()->findOrFail($second)->content)->not->toBe('Rewritten');

    // A dry run keeps nothing, and records nothing.
    $before = AuditLogEntry::query()->where('action', 'compliance.policy-version-updated')->count();
    $this->putJson(apiUrl("policies/slug:terms/versions/{$first}?dryRun=true"), complianceExtVersionBody('v1c'), apiHeaders($secret))->assertOk();
    expect(PolicyVersion::withoutGlobalScopes()->findOrFail($first)->version)->toBe('v1b')
        ->and(AuditLogEntry::query()->where('action', 'compliance.policy-version-updated')->count())->toBe($before);

    [, , $viewOnly] = apiTokenFor(['compliance.view-policies']);
    $this->putJson(apiUrl("policies/slug:terms/versions/{$first}"), complianceExtVersionBody('x'), apiHeaders($viewOnly))->assertForbidden();
});

it('creates, lists and replaces retention rules on the registry\'s categories, audited', function (): void {
    [$operator, $token, $secret] = apiTokenFor(['compliance.manage-retention-rules']);
    Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    RetentionRule::query()->delete();

    $this->getJson(apiUrl('retention-rules/categories'), apiHeaders($secret))->assertOk()
        ->assertJsonFragment(['category' => 'messaging.delivery-log', 'clockStart' => 'record_age']);

    $id = $this->postJson(apiUrl('retention-rules'), complianceExtRuleBody(), apiHeaders($secret))->assertStatus(201)
        ->assertJsonPath('data.dataCategory', 'messaging.delivery-log')->assertJsonPath('data.brand', null)->json('data.id');
    $this->postJson(apiUrl('retention-rules'), complianceExtRuleBody(), apiHeaders($secret))->assertStatus(409);
    $this->postJson(apiUrl('retention-rules'), complianceExtRuleBody(['brand' => 'sxlan', 'retentionMonths' => 6]), apiHeaders($secret))->assertStatus(201)->assertJsonPath('data.brand', 'sxlan');

    // #698: a category nobody discharges, the wrong clock, a zero period.
    $this->postJson(apiUrl('retention-rules'), complianceExtRuleBody(['dataCategory' => 'made.up']), apiHeaders($secret))->assertStatus(422)->assertJsonValidationErrors(['dataCategory']);
    $this->postJson(apiUrl('retention-rules'), complianceExtRuleBody(['brand' => 'sxlan', 'dataCategory' => 'messaging.delivery-log', 'clockStart' => 'event_concluded']), apiHeaders($secret))->assertStatus(422)->assertJsonValidationErrors(['clockStart']);
    $this->postJson(apiUrl('retention-rules'), complianceExtRuleBody(['retentionMonths' => 0]), apiHeaders($secret))->assertStatus(422)->assertJsonValidationErrors(['retentionMonths']);

    $this->getJson(apiUrl('retention-rules'), apiHeaders($secret))->assertOk()->assertJsonCount(2, 'data');
    $this->getJson(apiUrl('retention-rules?brand=sxlan'), apiHeaders($secret))->assertOk()->assertJsonCount(2, 'data');

    $this->putJson(apiUrl("retention-rules/{$id}"), complianceExtRuleBody(['retentionMonths' => 24, 'active' => false]), apiHeaders($secret))
        ->assertOk()->assertJsonPath('data.retentionMonths', 24)->assertJsonPath('data.active', false);
    $this->putJson(apiUrl('retention-rules/'.Str::ulid()), complianceExtRuleBody(), apiHeaders($secret))->assertNotFound();

    $entry = AuditLogEntry::query()->where('action', 'compliance.retention-rule-updated')->sole();
    expect($entry->actor_id)->toBe((string) $token->getKey())->and($entry->context)->toMatchArray(['retention_months' => 24, 'active' => false])
        ->and(AuditLogEntry::query()->where('action', 'compliance.retention-rule-created')->count())->toBe(2);

    $before = RetentionRule::query()->count();
    $this->postJson(apiUrl('retention-rules?dryRun=true'), complianceExtRuleBody(['brand' => 'sxlan', 'dataCategory' => 'messaging.delivery-log']), apiHeaders($secret))->assertStatus(409);
    $this->putJson(apiUrl("retention-rules/{$id}?dryRun=true"), complianceExtRuleBody(['retentionMonths' => 1]), apiHeaders($secret))->assertOk();
    expect(RetentionRule::query()->count())->toBe($before)->and(RetentionRule::query()->findOrFail($id)->retention_months)->toBe(24);
});

it('keeps retention rules to the token\'s brands and refuses an operator-wide write to a brand token', function (): void {
    [$operator, , $operatorSecret] = apiTokenFor(['compliance.manage-retention-rules']);
    $mine = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'other']);
    RetentionRule::query()->delete();
    $this->postJson(apiUrl('retention-rules'), complianceExtRuleBody(['brand' => 'other']), apiHeaders($operatorSecret))->assertStatus(201);
    $mineId = $this->postJson(apiUrl('retention-rules'), complianceExtRuleBody(['brand' => 'sxlan']), apiHeaders($operatorSecret))->json('data.id');
    $otherId = RetentionRule::query()->where('brand_id', '!=', $mine->getKey())->value('id');

    // Another operator's brand rule does not exist for this operator's operator-level token.
    $stranger = Brand::factory()->create(['operator_id' => Operator::factory()->create()->getKey()]);
    $strangerRule = RetentionRule::query()->create(['brand_id' => $stranger->getKey(), 'data_category' => 'messaging.delivery-log', 'retention_months' => 3, 'clock_start' => 'record_age', 'active' => true]);
    $this->getJson(apiUrl('retention-rules'), apiHeaders($operatorSecret))->assertOk()->assertJsonCount(2, 'data');
    $this->putJson(apiUrl("retention-rules/{$strangerRule->getKey()}"), complianceExtRuleBody(), apiHeaders($operatorSecret))->assertNotFound();

    $brandSecret = complianceExtApiBrandToken($mine, ['compliance.manage-retention-rules', 'platform.access-admin']);
    $this->putJson(apiUrl("retention-rules/{$mineId}"), complianceExtRuleBody(['brand' => 'sxlan', 'retentionMonths' => 9]), apiHeaders($brandSecret))->assertOk();
    $this->putJson(apiUrl("retention-rules/{$otherId}"), complianceExtRuleBody(['brand' => 'other']), apiHeaders($brandSecret))->assertNotFound();
    $this->postJson(apiUrl('retention-rules'), complianceExtRuleBody(['brand' => null, 'dataCategory' => 'messaging.delivery-log']), apiHeaders($brandSecret))->assertForbidden();
    $this->postJson(apiUrl('retention-rules'), complianceExtRuleBody(['brand' => 'other']), apiHeaders($brandSecret))->assertStatus(422);
    $this->putJson(apiUrl("retention-rules/{$mineId}"), complianceExtRuleBody(['brand' => null]), apiHeaders($brandSecret))->assertForbidden();

    [, , $viewer] = apiTokenFor(['compliance.view-policies']);
    $this->getJson(apiUrl('retention-rules'), apiHeaders($viewer))->assertForbidden();
});

it('lists the running retention clocks of the token\'s brands only', function (): void {
    [$operator, , $secret] = apiTokenFor(['compliance.manage-retention-rules']);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    $stranger = Brand::factory()->create(['operator_id' => Operator::factory()->create()->getKey()]);
    $event = (string) Str::ulid();
    RetentionClock::query()->create(['brand_id' => $brand->getKey(), 'event_id' => $event, 'concluded_at' => now()]);
    RetentionClock::query()->create(['brand_id' => $stranger->getKey(), 'event_id' => (string) Str::ulid(), 'concluded_at' => now()]);

    $this->getJson(apiUrl('retention-clocks'), apiHeaders($secret))->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.eventId', $event)->assertJsonPath('data.0.brand', 'sxlan');
});

it('lists and shows data subject requests, and records the read as personal data', function (): void {
    [$operator, $token, $secret] = apiTokenFor(['compliance.view-subject-requests']);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    $stranger = Brand::factory()->create(['operator_id' => Operator::factory()->create()->getKey()]);
    $mine = DataSubjectRequest::factory()->forEmail('person@example.de')->create(['filed_on_brand_id' => $brand->getKey()]);
    $theirs = DataSubjectRequest::factory()->forEmail('stranger@example.de')->create(['filed_on_brand_id' => $stranger->getKey()]);

    $this->getJson(apiUrl('subject-requests'), apiHeaders($secret))->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $mine->getKey())->assertJsonPath('data.0.subjectEmail', 'person@example.de')->assertJsonPath('data.0.brand', 'sxlan')
        ->assertJsonPath('data.0.type', 'export')->assertJsonMissingPath('data.0.archiveToken');
    $this->getJson(apiUrl('subject-requests?state=fulfilled'), apiHeaders($secret))->assertOk()->assertJsonCount(0, 'data');
    $this->getJson(apiUrl('subject-requests?search=person'), apiHeaders($secret))->assertOk()->assertJsonCount(1, 'data');
    $this->getJson(apiUrl("subject-requests/{$mine->getKey()}"), apiHeaders($secret))->assertOk()->assertJsonPath('data.state', 'received')->assertJsonStructure(['data' => ['responses', 'missingModules']]);
    $this->getJson(apiUrl("subject-requests/{$theirs->getKey()}"), apiHeaders($secret))->assertNotFound();

    $reads = AuditLogEntry::query()->where('action', 'extensibility.api.personal-data-read')->get();
    expect($reads)->toHaveCount(4)->and($reads->first()->actor_id)->toBe((string) $token->getKey());
});

it('refuses the request queue and the audit trail to a brand-scoped token, however its role was granted', function (): void {
    [$operator] = apiTokenFor(['compliance.view-policies']);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    $request = DataSubjectRequest::factory()->forEmail('person@example.de')->create(['filed_on_brand_id' => $brand->getKey()]);
    $secret = complianceExtApiBrandToken($brand, ['compliance.view-subject-requests', 'compliance.handle-subject-requests', 'compliance.view-audit-log', 'platform.access-admin']);

    $this->getJson(apiUrl('subject-requests'), apiHeaders($secret))->assertForbidden();
    $this->getJson(apiUrl("subject-requests/{$request->getKey()}"), apiHeaders($secret))->assertForbidden();
    $this->postJson(apiUrl("subject-requests/{$request->getKey()}:refuse"), ['reasonCode' => 'manifestly-unfounded'], apiHeaders($secret))->assertForbidden();
    $this->getJson(apiUrl('audit-log'), apiHeaders($secret))->assertForbidden();

    [, , $none] = apiTokenFor(['compliance.view-policies']);
    $this->getJson(apiUrl('subject-requests'), apiHeaders($none))->assertForbidden();
    $this->getJson(apiUrl('audit-log'), apiHeaders($none))->assertForbidden();
    expect($request->refresh()->state)->toBe(DataSubjectRequestState::Received);
});

it('refuses a request on a ground, names the token in the trail, and not another operator\'s', function (): void {
    Event::fake([SubjectRequestRefused::class]);
    [$operator, , $secret] = apiTokenFor(['compliance.view-subject-requests', 'compliance.handle-subject-requests']);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    $stranger = Brand::factory()->create(['operator_id' => Operator::factory()->create()->getKey()]);
    $mine = DataSubjectRequest::factory()->forEmail('person@example.de')->create(['filed_on_brand_id' => $brand->getKey()]);
    $theirs = DataSubjectRequest::factory()->forEmail('stranger@example.de')->create(['filed_on_brand_id' => $stranger->getKey()]);

    $this->postJson(apiUrl("subject-requests/{$theirs->getKey()}:refuse"), ['reasonCode' => 'x'], apiHeaders($secret))->assertNotFound();
    $this->postJson(apiUrl("subject-requests/{$mine->getKey()}:refuse"), [], apiHeaders($secret))->assertStatus(422)->assertJsonValidationErrors(['reasonCode']);
    $this->postJson(apiUrl("subject-requests/{$mine->getKey()}:refuse"), ['reasonCode' => 'manifestly-unfounded'], apiHeaders($secret))
        ->assertOk()->assertJsonPath('data.state', 'refused')->assertJsonPath('data.reasonCode', 'manifestly-unfounded');
    Event::assertDispatched(SubjectRequestRefused::class);
    $this->postJson(apiUrl("subject-requests/{$mine->getKey()}:refuse"), ['reasonCode' => 'again'], apiHeaders($secret))->assertOk();

    $fulfilled = DataSubjectRequest::factory()->forEmail('done@example.de')->create(['filed_on_brand_id' => $brand->getKey(), 'state' => DataSubjectRequestState::Fulfilled]);
    $this->postJson(apiUrl("subject-requests/{$fulfilled->getKey()}:refuse"), ['reasonCode' => 'late'], apiHeaders($secret))->assertStatus(409);
    expect($theirs->refresh()->state)->toBe(DataSubjectRequestState::Received)->and($fulfilled->refresh()->state)->toBe(DataSubjectRequestState::Fulfilled);

    [, , $viewOnly] = apiTokenFor(['compliance.view-subject-requests']);
    $other = DataSubjectRequest::factory()->forEmail('o@example.de')->create(['filed_on_brand_id' => $brand->getKey()]);
    $this->postJson(apiUrl("subject-requests/{$other->getKey()}:refuse"), ['reasonCode' => 'x'], apiHeaders($viewOnly))->assertForbidden();
    expect($other->refresh()->state)->toBe(DataSubjectRequestState::Received);
});

it('reads the audit trail newest first for the token\'s operator, as a personal-data read', function (): void {
    [$operator, $token, $secret] = apiTokenFor(['compliance.view-audit-log']);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    $stranger = Brand::factory()->create(['operator_id' => Operator::factory()->create()->getKey()]);
    AuditLogEntry::factory()->create(['action' => 'x.mine', 'brand_id' => $brand->getKey(), 'occurred_at' => now()->subHour()]);
    AuditLogEntry::factory()->create(['action' => 'x.operator-host', 'brand_id' => null, 'occurred_at' => now()->subMinutes(30)]);
    AuditLogEntry::factory()->create(['action' => 'x.stranger', 'brand_id' => $stranger->getKey(), 'occurred_at' => now()]);

    $answer = $this->getJson(apiUrl('audit-log'), apiHeaders($secret))->assertOk()->assertJsonCount(2, 'data');
    expect($answer->json('data.0.action'))->toBe('x.operator-host')->and($answer->json('data.1.brand'))->toBe('sxlan');
    $this->getJson(apiUrl('audit-log?action=x.mine'), apiHeaders($secret))->assertOk()->assertJsonCount(1, 'data');
    $this->getJson(apiUrl('audit-log?brand=sxlan'), apiHeaders($secret))->assertOk()->assertJsonCount(1, 'data');

    $read = AuditLogEntry::query()->where('action', 'extensibility.api.personal-data-read')->first();
    expect($read)->not->toBeNull()->and($read->actor_id)->toBe((string) $token->getKey());
});
