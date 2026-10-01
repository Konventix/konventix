<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Extensibility\Actions\ChangeApiTokenRoles;
use Konventix\Extensibility\Actions\IssueApiToken;
use Konventix\Extensibility\Actions\RevokeApiToken;
use Konventix\Extensibility\Data\IssueApiTokenData;
use Konventix\Extensibility\Gdpr\ExtensibilityGdprHandler;
use Konventix\Extensibility\Models\ApiToken;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * @return array{0: User, 1: Role, 2: Role} the admin, a role the admin holds, a role the admin does not hold
 */
function tokenAdmin(): array
{
    $operator = instanceOperator();
    app(PermissionRegistrar::class)->setPermissionsTeamId($operator->getKey());

    foreach (['extensibility.manage-api-tokens', 'platform.view-brands'] as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $held = Role::query()->create(['name' => 'Held', 'guard_name' => 'web', 'brand_id' => $operator->getKey()]);
    $held->givePermissionTo(['extensibility.manage-api-tokens', 'platform.view-brands']);
    $other = Role::query()->create(['name' => 'Other', 'guard_name' => 'web', 'brand_id' => $operator->getKey()]);

    $admin = User::factory()->create();
    $admin->assignRole($held);

    return [$admin, $held, $other];
}

it('issues a token with the default 30-day expiry and the issuer recorded', function (): void {
    [$admin, $held] = tokenAdmin();
    $this->actingAs($admin);
    $this->travelTo('2026-10-01 12:00:00');

    $issued = app(ActionDispatcher::class)->dispatch(IssueApiToken::class, instanceOperator()->getKey(),
        new IssueApiTokenData(name: 'eventula', roleIds: [$held->getKey()], expiresAt: null));

    expect($issued->secret)->toStartWith('kvx_')
        ->and($issued->token->expires_at->toDateTimeString())->toBe('2026-10-31 12:00:00')
        ->and($issued->token->issued_by_user_id)->toBe((string) $admin->getKey())
        ->and($issued->token->token_hash)->toBe(ApiToken::hashSecret($issued->secret))
        ->and($issued->token->hasRole($held))->toBeTrue();
});

it('issues a token that never expires when asked explicitly', function (): void {
    [$admin, $held] = tokenAdmin();
    $this->actingAs($admin);

    $issued = app(ActionDispatcher::class)->dispatch(IssueApiToken::class, instanceOperator()->getKey(),
        new IssueApiTokenData(name: 'forever', roleIds: [$held->getKey()], expiresAt: null, neverExpires: true));

    expect($issued->token->expires_at)->toBeNull();
});

it('refuses a role the issuer does not hold', function (): void {
    [$admin, , $other] = tokenAdmin();
    $this->actingAs($admin);

    app(ActionDispatcher::class)->dispatch(IssueApiToken::class, instanceOperator()->getKey(),
        new IssueApiTokenData(name: 'x', roleIds: [$other->getKey()], expiresAt: null));
})->throws(AuthorizationDenied::class);

it('audits issue, role change and revoke; revoking twice is harmless', function (): void {
    [$admin, $held] = tokenAdmin();
    $this->actingAs($admin);
    $dispatcher = app(ActionDispatcher::class);

    $issued = $dispatcher->dispatch(IssueApiToken::class, instanceOperator()->getKey(),
        new IssueApiTokenData(name: 'audit', roleIds: [$held->getKey()], expiresAt: null));
    $dispatcher->dispatch(ChangeApiTokenRoles::class, $issued->token, []);
    $dispatcher->dispatch(RevokeApiToken::class, $issued->token);
    $dispatcher->dispatch(RevokeApiToken::class, $issued->token->fresh());

    expect(AuditLogEntry::query()->where('subject_id', $issued->token->getKey())->pluck('action')->all())
        ->toBe(['extensibility.api-token.issued', 'extensibility.api-token.roles-changed', 'extensibility.api-token.revoked'])
        ->and($issued->token->fresh()->revoked_at)->not->toBeNull();
});

it('keeps the token when its issuer is erased and forgets who issued it', function (): void {
    $token = ApiToken::factory()->create();
    $issuerId = $token->issued_by_user_id;

    (new ExtensibilityGdprHandler)->delete(SubjectRef::forUser($issuerId), DeletionMode::Erase);

    expect($token->fresh())->not->toBeNull()->and($token->fresh()->issued_by_user_id)->toBeNull();
});

it('exports the tokens a user issued without secret or hash', function (): void {
    $token = ApiToken::factory()->create();

    $export = (new ExtensibilityGdprHandler)->exportFor(SubjectRef::forUser($token->issued_by_user_id));

    expect($export['api_tokens'])->toHaveCount(1)
        ->and($export['api_tokens'][0]['name'])->toBe($token->name)
        ->and(json_encode($export))->not->toContain($token->token_hash ?? 'no-hash-sentinel');
});

it('records the signed-in user as the audit actor', function (): void {
    [$admin, $held] = tokenAdmin();
    $this->actingAs($admin);

    $issued = app(ActionDispatcher::class)->dispatch(IssueApiToken::class, instanceOperator()->getKey(),
        new IssueApiTokenData(name: 'actor', roleIds: [$held->getKey()], expiresAt: null));

    $entry = AuditLogEntry::query()->where('subject_id', $issued->token->getKey())->firstOrFail();
    expect($entry->actor_type)->toBe('user')->and($entry->actor_id)->toBe((string) $admin->getKey());
});

it('records a system actor in the audit row even inside an outer transaction', function (): void {
    [, $held] = tokenAdmin();
    $operatorId = instanceOperator()->getKey();
    $data = new IssueApiTokenData(name: 'sys', roleIds: [$held->getKey()], expiresAt: null);

    $issued = DB::transaction(fn () => DB::transaction(
        fn () => app(ActionDispatcher::class)->as(Actor::system('test'))->dispatch(IssueApiToken::class, $operatorId, $data)
    ));

    $entry = AuditLogEntry::query()->where('subject_id', $issued->token->getKey())->firstOrFail();
    expect($entry->actor_type)->toBe('system')->and($entry->actor_id)->toBe('test');
});

it('refuses to change a token to a role the actor does not hold', function (): void {
    [$admin, $held, $other] = tokenAdmin();
    $this->actingAs($admin);
    $dispatcher = app(ActionDispatcher::class);
    $issued = $dispatcher->dispatch(IssueApiToken::class, instanceOperator()->getKey(),
        new IssueApiTokenData(name: 'c', roleIds: [$held->getKey()], expiresAt: null));

    $dispatcher->dispatch(ChangeApiTokenRoles::class, $issued->token, [$other->getKey()]);
})->throws(AuthorizationDenied::class);

it('records who revoked a token', function (): void {
    [$admin, $held] = tokenAdmin();
    $this->actingAs($admin);
    $dispatcher = app(ActionDispatcher::class);
    $issued = $dispatcher->dispatch(IssueApiToken::class, instanceOperator()->getKey(),
        new IssueApiTokenData(name: 'r', roleIds: [$held->getKey()], expiresAt: null));

    $dispatcher->dispatch(RevokeApiToken::class, $issued->token);

    expect($issued->token->fresh()->revoked_by_user_id)->toBe((string) $admin->getKey());
});
