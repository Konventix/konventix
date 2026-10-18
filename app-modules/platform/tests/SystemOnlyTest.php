<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Authorization\SystemOnly;

/**
 * R7 (ADR-0015 step 2): an inner Action that several operations with
 * different capabilities share declares the participant capability and
 * admits only a named system actor — no person, whatever they hold, can
 * dispatch it on its own. The probe class is declared here and used by this
 * file only (.ai/rules/tests.md).
 */
final class SystemOnlyTestProbe implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;

    public function handle(string $value): string
    {
        return 'ran:'.$value;
    }
}

it('declares the participant capability', function (): void {
    expect(SystemOnlyTestProbe::capability())->toBe(Capability::Authenticated);
});

it('runs for a named system actor', function (): void {
    expect(app(ActionDispatcher::class)->as(Actor::system('platform:test'))->dispatch(SystemOnlyTestProbe::class, 'x'))
        ->toBe('ran:x');
});

it('refuses a signed-in person, audited and logged', function (): void {
    Log::spy();
    $user = User::factory()->create();
    $this->actingAs($user);

    expect(fn () => app(ActionDispatcher::class)->dispatch(SystemOnlyTestProbe::class, 'x'))
        ->toThrow(AuthorizationDenied::class);

    $audit = DB::table('audit_log_entries')
        ->where('action', 'authorization.denied')
        ->where('actor_id', (string) $user->getKey())
        ->first();

    expect($audit)->not->toBeNull()
        ->and($audit->actor_type)->toBe('user')
        ->and(json_decode((string) $audit->context, true)['capability'])->toBe(Capability::Authenticated->value);

    assertAuthorizationDeniedLogged(SystemOnlyTestProbe::class);
});

it('answers can() no for a person and yes for a system actor', function (): void {
    $this->actingAs(User::factory()->create());
    $dispatcher = app(ActionDispatcher::class);

    expect($dispatcher->can(SystemOnlyTestProbe::class, 'x'))->toBeFalse()
        ->and($dispatcher->as(Actor::system('platform:test'))->can(SystemOnlyTestProbe::class, 'x'))->toBeTrue();
});
