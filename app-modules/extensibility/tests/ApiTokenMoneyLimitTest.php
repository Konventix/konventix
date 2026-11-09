<?php

declare(strict_types=1);

use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Extensibility\Actions\IssueApiToken;
use Konventix\Extensibility\Actions\ResolveApiTokenMoneyMovement;
use Konventix\Extensibility\Actions\SetApiTokenMoneyLimit;
use Konventix\Extensibility\Data\IssueApiTokenData;
use Konventix\Extensibility\Models\ApiToken;
use Konventix\Extensibility\Models\ApiTokenMoneyMovement;
use Konventix\Extensibility\Money\ApiTokenMoneyLimit;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActingClient;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Money\MoneyActor;
use Konventix\Platform\Money\MoneyLimit;
use Konventix\Platform\Money\MoneyMovement;
use Konventix\Platform\Money\MoneyMovementUnclear;
use Konventix\Platform\Money\MoneyReservation;
use Spatie\Permission\PermissionRegistrar;

/**
 * #743: the money limit of a token is set by a person in the console and by
 * nobody else. Helpers are prefixed `moneyLimitConsole` (Pest helpers are process-global).
 *
 * @return array{0: Operator, 1: User, 2: Role}
 */
function moneyLimitConsoleAdmin(): array
{
    $operator = instanceOperator();
    $operator->forceFill(['admin_host' => 'admin.limits.test'])->save();
    app(PermissionRegistrar::class)->setPermissionsTeamId($operator->getKey());

    foreach (['platform.access-admin', 'extensibility.manage-api-tokens'] as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create(['name' => 'Operator Admin', 'guard_name' => 'web', 'brand_id' => $operator->getKey()]);
    $role->givePermissionTo(['platform.access-admin', 'extensibility.manage-api-tokens']);
    $admin = User::factory()->create();
    $admin->assignRole($role);
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);

    return [$operator, $admin, $role];
}

/** A token holding the very capability that manages tokens: the worst case for "a token can never raise a limit". */
function moneyLimitConsoleTokenWithManageRole(Operator $operator, Role $role): ApiToken
{
    $token = ApiToken::factory()->create(['operator_id' => $operator->getKey()]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($operator->getKey());
    $token->assignRole($role);

    return $token;
}

it('issues a token with limit 0 unless a person sets one', function (): void {
    [, $admin, $role] = moneyLimitConsoleAdmin();

    $this->actingAs($admin)
        ->post('https://admin.limits.test/admin/settings/api-tokens', ['name' => 'plain', 'roleIds' => [$role->getKey()], 'expiresAt' => null])
        ->assertRedirect();
    $this->actingAs($admin)
        ->post('https://admin.limits.test/admin/settings/api-tokens', ['name' => 'funded', 'roleIds' => [$role->getKey()], 'expiresAt' => null, 'moneyLimit' => '25,50'])
        ->assertRedirect();

    expect(ApiToken::query()->where('name', 'plain')->value('money_limit_cents'))->toBe(0)
        ->and(ApiToken::query()->where('name', 'funded')->value('money_limit_cents'))->toBe(2550);

    $audit = AuditLogEntry::query()->where('action', 'extensibility.api-token.issued')->get()
        ->first(fn (AuditLogEntry $e): bool => $e->context['name'] === 'funded');

    expect($audit->context['money_limit_cents'])->toBe(2550);
});

it('changes the limit as a person, audits old and new, and shows the amount used in the window', function (): void {
    [$operator, $admin] = moneyLimitConsoleAdmin();
    $token = ApiToken::factory()->create(['operator_id' => $operator->getKey(), 'money_limit_cents' => 1000]);
    ApiTokenMoneyMovement::query()->create([
        'api_token_id' => $token->id, 'movement_key' => 'a', 'action' => 'commerce.refund', 'subject_kind' => 'order',
        'subject_ref' => 'x', 'amount_cents' => 1234, 'currency' => 'EUR', 'status' => 'confirmed',
    ]);
    // Outside the window and released: neither counts.
    ApiTokenMoneyMovement::query()->create([
        'api_token_id' => $token->id, 'movement_key' => 'b', 'action' => 'commerce.refund', 'subject_kind' => 'order',
        'subject_ref' => 'y', 'amount_cents' => 5000, 'currency' => 'EUR', 'status' => 'confirmed', 'created_at' => now()->subHours(30),
    ]);
    ApiTokenMoneyMovement::query()->create([
        'api_token_id' => $token->id, 'movement_key' => 'c', 'action' => 'commerce.refund', 'subject_kind' => 'order',
        'subject_ref' => 'z', 'amount_cents' => 700, 'currency' => 'EUR', 'status' => 'released',
    ]);

    $this->actingAs($admin)
        ->put('https://admin.limits.test/admin/settings/api-tokens/'.$token->id.'/money-limit', ['moneyLimit' => '75.5'])
        ->assertRedirect();

    expect($token->fresh()->money_limit_cents)->toBe(7550);

    $audit = AuditLogEntry::query()->where('action', 'extensibility.api-token.money-limit-changed')->sole();

    expect($audit->subject_id)->toBe($token->id)
        ->and($audit->context)->toMatchArray(['before_cents' => 1000, 'after_cents' => 7550])
        ->and($audit->actor_id)->toBe($admin->id);

    $this->actingAs($admin)->get('https://admin.limits.test/admin/settings/api-tokens')
        ->assertInertia(fn ($page) => $page
            ->where('tokens.0.moneyLimit', '75.50')
            ->where('tokens.0.moneyUsed', '12.34')
            ->where('tokens.0.moneyWindowHours', 24));
});

it('refuses a malformed limit and leaves the old one', function (string $value): void {
    [$operator, $admin] = moneyLimitConsoleAdmin();
    $token = ApiToken::factory()->create(['operator_id' => $operator->getKey(), 'money_limit_cents' => 1000]);

    $this->actingAs($admin)
        ->put('https://admin.limits.test/admin/settings/api-tokens/'.$token->id.'/money-limit', ['moneyLimit' => $value])
        ->assertSessionHasErrors('moneyLimit');

    expect($token->fresh()->money_limit_cents)->toBe(1000);
})->with(['-5', 'abc', '1.234', '99999999']);

it('answers 404 for a token of another operator', function (): void {
    [, $admin] = moneyLimitConsoleAdmin();
    $foreign = ApiToken::factory()->create(['operator_id' => Operator::factory()->create()->getKey()]);

    $this->actingAs($admin)
        ->put('https://admin.limits.test/admin/settings/api-tokens/'.$foreign->id.'/money-limit', ['moneyLimit' => '10'])
        ->assertNotFound();

    expect($foreign->fresh()->money_limit_cents)->toBe(0);
});

it('never lets a token change a limit: not its own, not another\'s, even holding the token capability', function (): void {
    [$operator, , $role] = moneyLimitConsoleAdmin();
    $actor = moneyLimitConsoleTokenWithManageRole($operator, $role);
    $other = ApiToken::factory()->create(['operator_id' => $operator->getKey()]);
    $dispatcher = app(ActionDispatcher::class)->as(Actor::fromPrincipal($actor));

    // The capability alone would pass; the Action refuses the actor type.
    expect($dispatcher->can(SetApiTokenMoneyLimit::class, $actor, 100))->toBeFalse();

    expect(fn () => $dispatcher->dispatch(SetApiTokenMoneyLimit::class, $actor, 9_999_999))->toThrow(AuthorizationDenied::class)
        ->and(fn () => $dispatcher->dispatch(SetApiTokenMoneyLimit::class, $other, 9_999_999))->toThrow(AuthorizationDenied::class);

    expect($actor->fresh()->money_limit_cents)->toBe(0)
        ->and($other->fresh()->money_limit_cents)->toBe(0)
        ->and(AuditLogEntry::query()->where('action', 'extensibility.api-token.money-limit-changed')->count())->toBe(0)
        ->and(AuditLogEntry::query()->where('action', 'authorization.denied')->where('actor_type', 'api_token')->count())->toBe(2);
});

it('does not let a person acting through an AI client change a limit either', function (): void {
    [$operator, $admin] = moneyLimitConsoleAdmin();
    $token = ApiToken::factory()->create(['operator_id' => $operator->getKey()]);
    app(ActingClient::class)->set('mcp', 'client-1');

    expect(fn () => app(ActionDispatcher::class)->as(Actor::fromPrincipal($admin))->dispatch(SetApiTokenMoneyLimit::class, $token, 500))
        ->toThrow(AuthorizationDenied::class);

    expect($token->fresh()->money_limit_cents)->toBe(0);
});

it('does not let a token issue a token with a limit', function (): void {
    [$operator, , $role] = moneyLimitConsoleAdmin();
    $actor = moneyLimitConsoleTokenWithManageRole($operator, $role);
    $data = IssueApiTokenData::from(['name' => 'sneaky', 'roleIds' => [], 'expiresAt' => null, 'moneyLimit' => '500']);

    expect(fn () => app(ActionDispatcher::class)->as(Actor::fromPrincipal($actor))->dispatch(IssueApiToken::class, (string) $operator->getKey(), $data))
        ->toThrow(AuthorizationDenied::class);

    expect(ApiToken::query()->where('name', 'sneaky')->exists())->toBeFalse();
});

function moneyLimitConsoleUnclear(ApiToken $token, string $key = 'k', string $status = 'reserved', int $ageMinutes = 30): ApiTokenMoneyMovement
{
    return ApiTokenMoneyMovement::query()->forceCreate([
        'api_token_id' => $token->id, 'movement_key' => $key, 'action' => 'commerce.refund', 'subject_kind' => 'order',
        'subject_ref' => 'ord-1', 'amount_cents' => 5000, 'currency' => 'EUR', 'status' => $status,
        'created_at' => now()->subMinutes($ageMinutes), 'updated_at' => now()->subMinutes($ageMinutes),
    ]);
}

it('lists an old unresolved movement on the token page, but not a young one or a settled one (#749)', function (): void {
    [$operator, $admin] = moneyLimitConsoleAdmin();
    $token = ApiToken::factory()->create(['operator_id' => $operator->getKey(), 'money_limit_cents' => 10000]);
    $old = moneyLimitConsoleUnclear($token, 'old');
    moneyLimitConsoleUnclear($token, 'young', ageMinutes: 1);
    moneyLimitConsoleUnclear($token, 'done', 'confirmed');

    $this->actingAs($admin)->get('https://admin.limits.test/admin/settings/api-tokens')
        ->assertInertia(fn ($page) => $page
            ->has('tokens.0.unclearMovements', 1)
            ->where('tokens.0.unclearMovements.0.id', $old->id)
            ->where('tokens.0.unclearMovements.0.amount', '50.00'));
});

it('settles an unclear movement as not paid: the room comes back and the token may try again (#749)', function (): void {
    [$operator, $admin] = moneyLimitConsoleAdmin();
    $token = ApiToken::factory()->create(['operator_id' => $operator->getKey(), 'money_limit_cents' => 5000]);
    $row = moneyLimitConsoleUnclear($token);

    expect(ApiTokenMoneyLimit::usedInWindow([$token->id])[$token->id])->toBe(5000);

    $this->actingAs($admin)
        ->post('https://admin.limits.test/admin/settings/api-tokens/'.$token->id.'/money-movements/'.$row->id.'/resolve', ['outcome' => 'not_paid'])
        ->assertRedirect();

    expect($row->fresh()->status)->toBe('released')
        ->and(ApiTokenMoneyLimit::usedInWindow([$token->id]))->toBe([]);

    $audit = AuditLogEntry::query()->where('action', 'extensibility.api-token.money-movement-resolved')->sole();

    expect($audit->subject_id)->toBe($token->id)
        ->and($audit->context)->toMatchArray(['movement_id' => $row->id, 'outcome' => 'not_paid', 'amount_cents' => 5000])
        ->and($audit->actor_id)->toBe($admin->id);

    // The same key is taken up again by a retry, and checked again.
    $reservation = app(MoneyLimit::class)->reserve(new MoneyMovement(MoneyActor::token($token->id), 5000, 'EUR', 'commerce.refund', 'order', 'ord-1', 'k'));

    expect($reservation)->toBeInstanceOf(MoneyReservation::class);
});

it('settles an unclear movement as paid: it keeps counting and the same movement is still refused (#749)', function (): void {
    [$operator, $admin] = moneyLimitConsoleAdmin();
    $token = ApiToken::factory()->create(['operator_id' => $operator->getKey(), 'money_limit_cents' => 5000]);
    $row = moneyLimitConsoleUnclear($token);

    $this->actingAs($admin)
        ->post('https://admin.limits.test/admin/settings/api-tokens/'.$token->id.'/money-movements/'.$row->id.'/resolve', ['outcome' => 'paid'])
        ->assertRedirect();

    expect($row->fresh()->status)->toBe('confirmed')
        ->and(ApiTokenMoneyLimit::usedInWindow([$token->id])[$token->id])->toBe(5000)
        ->and(fn () => app(MoneyLimit::class)->reserve(new MoneyMovement(MoneyActor::token($token->id), 5000, 'EUR', 'commerce.refund', 'order', 'ord-1', 'k')))
        ->toThrow(MoneyMovementUnclear::class);
});

it('refuses to settle what is not waiting, is still in flight, is another token\'s, or is asked wrongly (#749)', function (): void {
    [$operator, $admin] = moneyLimitConsoleAdmin();
    $token = ApiToken::factory()->create(['operator_id' => $operator->getKey()]);
    $other = ApiToken::factory()->create(['operator_id' => $operator->getKey()]);
    $url = fn (ApiToken $t, ApiTokenMoneyMovement $m): string => 'https://admin.limits.test/admin/settings/api-tokens/'.$t->id.'/money-movements/'.$m->id.'/resolve';

    $settled = moneyLimitConsoleUnclear($token, 'a', 'confirmed');
    $young = moneyLimitConsoleUnclear($token, 'b', ageMinutes: 1);
    $foreign = moneyLimitConsoleUnclear($other, 'c');
    $open = moneyLimitConsoleUnclear($token, 'd');

    $this->actingAs($admin)->post($url($token, $settled), ['outcome' => 'not_paid'])->assertNotFound();
    $this->actingAs($admin)->post($url($token, $young), ['outcome' => 'not_paid'])->assertNotFound();
    $this->actingAs($admin)->post($url($token, $foreign), ['outcome' => 'not_paid'])->assertNotFound();
    $this->actingAs($admin)->post($url($token, $open), ['outcome' => 'maybe'])->assertSessionHasErrors('outcome');

    expect($settled->fresh()->status)->toBe('confirmed')
        ->and($young->fresh()->status)->toBe('reserved')
        ->and($foreign->fresh()->status)->toBe('reserved')
        ->and($open->fresh()->status)->toBe('reserved')
        ->and(AuditLogEntry::query()->where('action', 'extensibility.api-token.money-movement-resolved')->count())->toBe(0);
});

it('never lets a token settle a movement, not even holding the token capability (#749)', function (): void {
    [$operator, , $role] = moneyLimitConsoleAdmin();
    $actor = moneyLimitConsoleTokenWithManageRole($operator, $role);
    $row = moneyLimitConsoleUnclear($actor);

    expect(fn () => app(ActionDispatcher::class)->as(Actor::fromPrincipal($actor))->dispatch(ResolveApiTokenMoneyMovement::class, $actor, $row->id, 'not_paid'))
        ->toThrow(AuthorizationDenied::class)
        ->and($row->fresh()->status)->toBe('reserved');
});
