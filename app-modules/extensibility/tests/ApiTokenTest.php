<?php

declare(strict_types=1);

use Konventix\Extensibility\Models\ApiToken;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Spatie\Permission\PermissionRegistrar;

it('mints a prefixed secret and stores only its hash', function (): void {
    $secret = ApiToken::newSecret();

    expect($secret)->toMatch('/^kvx_[A-Za-z0-9]{48}$/')
        ->and(ApiToken::hashSecret($secret))->toHaveLength(64)
        ->and(ApiToken::hashSecret($secret))->not->toContain('kvx_');
});

it('is usable until it expires or is revoked, and forever without expiry', function (): void {
    $now = now();

    expect(ApiToken::factory()->make(['expires_at' => $now->copy()->addSecond()])->isUsableAt($now))->toBeTrue()
        ->and(ApiToken::factory()->make(['expires_at' => $now])->isUsableAt($now))->toBeFalse()
        ->and(ApiToken::factory()->make(['expires_at' => null])->isUsableAt($now->copy()->addYears(20)))->toBeTrue()
        ->and(ApiToken::factory()->make(['revoked_at' => $now->copy()->subMinute()])->isUsableAt($now))->toBeFalse();
});

it('holds operator-scope roles and answers as an api_token actor', function (): void {
    $operator = instanceOperator();
    app(PermissionRegistrar::class)->setPermissionsTeamId($operator->getKey());
    PermissionModel::query()->firstOrCreate(['name' => 'platform.view-brands', 'guard_name' => 'web']);
    $role = Role::query()->create(['name' => 'Automation', 'guard_name' => 'web', 'brand_id' => $operator->getKey()]);
    $role->givePermissionTo('platform.view-brands');

    $token = ApiToken::factory()->create(['operator_id' => $operator->getKey(), 'name' => 'eventula']);
    $token->assignRole($role);

    $actor = Actor::fromPrincipal($token->fresh());

    expect($actor->type)->toBe(ActorType::ApiToken)
        ->and($actor->label)->toBe('eventula')
        ->and($actor->can('platform.view-brands'))->toBeTrue()
        ->and($actor->onBehalfOfUserId())->toBe($token->issued_by_user_id);
});
