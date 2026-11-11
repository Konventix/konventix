<?php

declare(strict_types=1);

use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Konventix\Identity\Models\User;
use Laravel\Fortify\Features;

/**
 * #770: sign-up always carries a solved ALTCHA challenge, sign-in only after
 * three failed attempts for the submitted address or for the IP, until a
 * success clears it. phpunit.xml switches both off for the rest of the suite;
 * this file switches them on.
 */
beforeEach(function (): void {
    $this->withBrand();
    config(['altcha.signup' => true, 'altcha.login' => true, 'altcha.cost' => 10, 'altcha.max_number' => 40]);
});

/** @return array<string, string> */
function altchaSignupFields(string $suffix = 'one'): array
{
    return [
        'name' => 'Ada Lovelace',
        'username' => 'ada-'.$suffix,
        'email' => "ada-{$suffix}@example.test",
        'password' => 'password',
        'password_confirmation' => 'password',
    ];
}

function altchaFailLogin(mixed $test, string $email, string $ip = '203.0.113.7'): void
{
    $test->withServerVariables(['REMOTE_ADDR' => $ip])
        ->post('/login', ['email' => $email, 'password' => 'wrong-password']);
}

it('refuses sign-up without a challenge solution, and creates nothing', function (): void {
    $this->skipUnlessFortifyHas(Features::registration());

    $this->post('/register', altchaSignupFields())
        ->assertSessionHasErrors('altcha');

    $this->assertGuest();
    expect(User::query()->where('email', 'ada-one@example.test')->exists())->toBeFalse();
});

it('refuses sign-up with a wrong, an expired and a replayed solution', function (): void {
    $this->skipUnlessFortifyHas(Features::registration());

    $wrong = altchaPayload(tamper: function (array $payload): array {
        $payload['solution']['derivedKey'] = str_repeat('0', 64);

        return $payload;
    });
    $this->post('/register', [...altchaSignupFields('wrong'), 'altcha' => $wrong])->assertSessionHasErrors('altcha');

    config(['altcha.ttl_minutes' => -1 / 60]);
    $expired = altchaPayload();
    config(['altcha.ttl_minutes' => 30]);
    $this->post('/register', [...altchaSignupFields('expired'), 'altcha' => $expired])->assertSessionHasErrors('altcha');

    $login = altchaPayload('login');
    $this->post('/register', [...altchaSignupFields('purpose'), 'altcha' => $login])->assertSessionHasErrors('altcha');

    $good = altchaPayload();
    $this->post('/register', [...altchaSignupFields('first'), 'altcha' => $good])->assertSessionHasNoErrors();
    $this->assertAuthenticated();
    auth()->logout();

    $this->post('/register', [...altchaSignupFields('replay'), 'altcha' => $good])->assertSessionHasErrors('altcha');

    expect(User::query()->whereIn('email', ['ada-wrong@example.test', 'ada-expired@example.test', 'ada-purpose@example.test', 'ada-replay@example.test'])->exists())->toBeFalse()
        ->and(User::query()->where('email', 'ada-first@example.test')->exists())->toBeTrue();
});

it('lets a sign-up through with a valid solution', function (): void {
    $this->skipUnlessFortifyHas(Features::registration());

    $this->post('/register', [...altchaSignupFields(), 'altcha' => altchaPayload()])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('dashboard', absolute: false));

    expect(User::query()->where('email', 'ada-one@example.test')->exists())->toBeTrue();
});

it('asks for nothing at sign-up when the switch is off', function (): void {
    $this->skipUnlessFortifyHas(Features::registration());
    config(['altcha.signup' => false]);

    $this->get('/register')->assertOk()->assertInertia(fn ($page) => $page->where('altchaRequired', false));
    $this->post('/register', altchaSignupFields())->assertSessionHasNoErrors();
});

it('tells the sign-up page to show the widget', function (): void {
    $this->skipUnlessFortifyHas(Features::registration());

    $this->get('/register')->assertOk()->assertInertia(fn ($page) => $page->where('altchaRequired', true));
});

it('does not ask for a challenge at sign-in before three failures', function (): void {
    User::factory()->create(['email' => 'grace@example.test']);

    $this->get('/login')->assertInertia(fn ($page) => $page->where('altchaRequired', false));

    altchaFailLogin($this, 'grace@example.test');
    altchaFailLogin($this, 'grace@example.test');

    // The third attempt is still an ordinary one: no challenge is demanded.
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
        ->post('/login', ['email' => 'grace@example.test', 'password' => 'wrong-password'])
        ->assertSessionHasErrors('email')
        ->assertSessionDoesntHaveErrors('altcha');
});

it('asks for a challenge after three failures for the address, from any IP, and shows the widget on the redirect', function (): void {
    $user = User::factory()->create(['email' => 'grace@example.test']);

    foreach (['203.0.113.1', '203.0.113.2', '203.0.113.3'] as $ip) {
        altchaFailLogin($this, 'grace@example.test', $ip);
    }

    // A fourth source, correct password, no solution: refused for the missing check.
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.99'])
        ->post('/login', ['email' => 'Grace@Example.test', 'password' => 'password'])
        ->assertSessionHasErrors('altcha');
    $this->assertGuest();

    // The page the refusal lands on carries the address back and asks for the widget.
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.99'])
        ->withSession(['_old_input' => ['email' => 'grace@example.test']])
        ->get('/login')
        ->assertInertia(fn ($page) => $page->where('altchaRequired', true));

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.99'])
        ->post('/login', ['email' => 'grace@example.test', 'password' => 'password', 'altcha' => altchaPayload('login')])
        ->assertSessionHasNoErrors();
    $this->assertAuthenticatedAs($user);
});

it('asks for a challenge after three failures from one IP, whatever the address', function (): void {
    User::factory()->create(['email' => 'grace@example.test']);

    foreach (['a@example.test', 'b@example.test', 'c@example.test'] as $address) {
        altchaFailLogin($this, $address);
    }

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
        ->post('/login', ['email' => 'grace@example.test', 'password' => 'password'])
        ->assertSessionHasErrors('altcha');

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->get('/login')
        ->assertInertia(fn ($page) => $page->where('altchaRequired', true));

    // Another IP and another address are not affected.
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.4'])->get('/login')
        ->assertInertia(fn ($page) => $page->where('altchaRequired', false));
});

it('refuses a wrong, a replayed and a sign-up-purpose solution at sign-in once due', function (): void {
    // Two failures and three attempts: the login limiter's five a minute is
    // not what this test is about.
    config(['altcha.login_failures' => 2]);
    User::factory()->create(['email' => 'grace@example.test']);

    foreach (range(1, 2) as $ignored) {
        altchaFailLogin($this, 'grace@example.test');
    }

    $signIn = fn (string $solution) => $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
        ->post('/login', ['email' => 'grace@example.test', 'password' => 'wrong-password', 'altcha' => $solution]);

    $signIn(altchaPayload('signup'))->assertSessionHasErrors('altcha');

    $good = altchaPayload('login');
    // Accepted by the challenge check, then failed on the password: a spent solution.
    $signIn($good)->assertSessionDoesntHaveErrors('altcha')->assertSessionHasErrors('email');
    $signIn($good)->assertSessionHasErrors('altcha');
});

it('clears the count with a successful sign-in', function (): void {
    User::factory()->create(['email' => 'grace@example.test']);

    foreach (range(1, 3) as $ignored) {
        altchaFailLogin($this, 'grace@example.test');
    }

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
        ->post('/login', ['email' => 'grace@example.test', 'password' => 'password', 'altcha' => altchaPayload('login')])
        ->assertSessionHasNoErrors();
    $this->assertAuthenticated();
    auth()->logout();

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->get('/login')
        ->assertInertia(fn ($page) => $page->where('altchaRequired', false));

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
        ->post('/login', ['email' => 'grace@example.test', 'password' => 'password'])
        ->assertSessionHasNoErrors();
});

it('does not count a refused challenge as a failed sign-in', function (): void {
    config(['altcha.login_failures' => 2]);
    User::factory()->create(['email' => 'grace@example.test']);

    foreach (range(1, 2) as $ignored) {
        altchaFailLogin($this, 'grace@example.test');
    }

    foreach (range(1, 3) as $ignored) {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
            ->post('/login', ['email' => 'grace@example.test', 'password' => 'password'])
            ->assertSessionHasErrors('altcha');
    }

    // The refusals left the count where it was: raising the bar by one
    // means the same two failures no longer ask for a challenge.
    config(['altcha.login_failures' => 3]);
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->get('/login')
        ->assertInertia(fn ($page) => $page->where('altchaRequired', false));
});

it('asks for nothing at sign-in when the switch is off', function (): void {
    config(['altcha.login' => false]);
    User::factory()->create(['email' => 'grace@example.test']);

    foreach (range(1, 4) as $ignored) {
        altchaFailLogin($this, 'grace@example.test');
    }

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->get('/login')
        ->assertInertia(fn ($page) => $page->where('altchaRequired', false));
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
        ->post('/login', ['email' => 'grace@example.test', 'password' => 'password'])
        ->assertSessionHasNoErrors();
});

it('survives an address that is not a string', function (): void {
    foreach (range(1, 4) as $ignored) {
        $this->post('/login', ['email' => ['a', 'b'], 'password' => 'x'])->assertSessionHasErrors();
    }
});

it('keeps the address out of the cache keys and the logs', function (): void {
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged[] = $event->message.' '.json_encode($event->context);
    });
    User::factory()->create(['email' => 'grace@example.test']);

    foreach (range(1, 3) as $ignored) {
        altchaFailLogin($this, 'grace@example.test');
    }

    $store = Cache::store((string) config('cache.persistent_store'))->getStore();
    $keys = array_filter(array_keys((fn () => $this->storage)->call($store)), fn (string $key): bool => str_contains($key, 'altcha:'));

    expect($keys)->not->toBeEmpty()
        ->and(implode(' ', $keys))->not->toContain('grace');
    expect(implode("\n", $logged))->not->toContain('grace');
});

it('needs no change to the content security policy: same-origin workers and connections, no blob', function (): void {
    $policy = (string) $this->get('/register')->headers->get('Content-Security-Policy');

    expect($policy)->toContain("worker-src 'self'")
        ->and($policy)->toContain("connect-src 'self'")
        ->and(preg_match('/worker-src [^;]*blob:/', $policy))->toBe(0)
        ->and(preg_match("/script-src [^;]*'unsafe-eval'/", $policy))->toBe(0);
});
