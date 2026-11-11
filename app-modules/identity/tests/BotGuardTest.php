<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Konventix\Identity\BotGuard\SignupFormStamp;
use Konventix\Identity\BotGuard\TorExitList;
use Konventix\Identity\Models\User;
use Prometheus\CollectorRegistry;
use Prometheus\RenderTextFormat;

/**
 * The bot guard (#767, #768, #769; D-BOT-01 to D-BOT-03): the invisible guard
 * on the two ways to create an account, the Tor exit block on registration
 * and the per-account ceiling on failed sign-ins.
 *
 * The suite runs with the form guard off (phpunit.xml), so every test that is
 * about it switches it on first.
 */
const TOR_IP = '198.51.100.23';

const OTHER_IP = '203.0.113.50';

function botGuardMetrics(): string
{
    return (new RenderTextFormat)->render(app(CollectorRegistry::class)->getMetricFamilySamples());
}

/** @return array<string, mixed> */
function botGuardSignup(array $extra = []): array
{
    return [
        'name' => 'Test User',
        'username' => 'test-user',
        'email' => 'test@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
        ...$extra,
    ];
}

/** A stamp as the form would have carried it, delivered `$secondsAgo` ago. */
function botGuardStamp(string $purpose = 'register', int $secondsAgo = 10): string
{
    test()->travelTo(now()->subSeconds($secondsAgo));
    $stamp = app(SignupFormStamp::class)->issue($purpose);
    test()->travelBack();

    return $stamp;
}

function botGuardTorList(array $extra = []): void
{
    $ips = [TOR_IP, '2001:db8::1', ...$extra];

    for ($i = 1; count($ips) < 25; $i++) {
        $ips[] = '192.0.2.'.$i;
    }

    botGuardTorAnswer(Http::response(implode("\n", $ips)."\n"));
    expect(app(TorExitList::class)->refresh())->toBeTrue();
}

/**
 * What check.torproject.org answers next: a response, or a Throwable to raise.
 * One fake with a closure, because a second `Http::fake()` never overrides the
 * first matching stub.
 */
function botGuardTorAnswer(mixed $answer): void
{
    app()->instance('bot-guard.tor-answer', $answer);

    Http::fake(['check.torproject.org/*' => function () {
        $next = app('bot-guard.tor-answer');

        return $next instanceof Throwable ? throw $next : $next;
    }]);
}

beforeEach(function (): void {
    $this->withBrand();
    config(['identity.bot_guard.signup_form.enabled' => true]);
});

describe('the honeypot and the fill time (#767)', function (): void {
    it('lets a person sign up who took a few seconds', function (): void {
        Queue::fake();
        $stamp = botGuardStamp();

        $this->post(route('register.store'), botGuardSignup([
            'signup_stamp' => $stamp,
            'homepage' => '',
        ]))->assertRedirect();

        $this->assertAuthenticated();
        expect(User::where('email', 'test@example.com')->exists())->toBeTrue();
    });

    it('hands the form its stamp, and nothing while the guard is off', function (): void {
        $this->get(route('register'))->assertInertia(fn ($page) => $page
            ->component('auth/Register')
            ->where('botGuard.honeypot', 'homepage')
            ->where('botGuard.stampField', 'signup_stamp')
            ->has('botGuard.stamp'));

        config(['identity.bot_guard.signup_form.enabled' => false]);

        $this->get(route('register'))->assertInertia(fn ($page) => $page->where('botGuard', null));
    });

    it('refuses a filled honeypot, creates nothing and sends nothing', function (): void {
        Queue::fake();
        $stamp = botGuardStamp();

        $this->post(route('register.store'), botGuardSignup(['signup_stamp' => $stamp, 'homepage' => 'https://spam.example']))
            ->assertSessionHasErrors('signup_guard');

        $this->assertGuest();
        expect(User::where('email', 'test@example.com')->exists())->toBeFalse();
        Queue::assertNothingPushed();
        expect(Mail::mailer()->getSymfonyTransport()->messages())->toBeEmpty()
            ->and(botGuardMetrics())->toContain('identity_signups_refused_total{reason="honeypot"} 1');
    });

    it('refuses a submission faster than the minimum fill time', function (): void {
        Queue::fake();
        $stamp = botGuardStamp(secondsAgo: 1);

        $this->post(route('register.store'), botGuardSignup(['signup_stamp' => $stamp]))
            ->assertSessionHasErrors('signup_guard');

        $this->assertGuest();
        expect(User::where('email', 'test@example.com')->exists())->toBeFalse()
            ->and(botGuardMetrics())->toContain('identity_signups_refused_total{reason="too_fast"} 1');
        Queue::assertNothingPushed();
    });

    it('lets the same stamp go through once it has aged enough, after a too-fast press', function (): void {
        $stamp = botGuardStamp(secondsAgo: 1);

        $this->post(route('register.store'), botGuardSignup(['signup_stamp' => $stamp]))->assertSessionHasErrors('signup_guard');

        $this->travel(5)->seconds();

        $this->post(route('register.store'), botGuardSignup(['signup_stamp' => $stamp]))->assertSessionDoesntHaveErrors();
        expect(User::where('email', 'test@example.com')->exists())->toBeTrue();
    });

    it('refuses a missing, forged, expired or foreign stamp', function (): void {
        $good = botGuardStamp();

        $forged = preg_replace('/\.[^.]+$/', '.deadbeef', $good);
        $expired = botGuardStamp(secondsAgo: 90000);
        $foreign = botGuardStamp('social');

        foreach ([null, 'nonsense', $forged, $expired, $foreign] as $stamp) {
            $this->post(route('register.store'), botGuardSignup($stamp === null ? [] : ['signup_stamp' => $stamp]))
                ->assertSessionHasErrors('signup_guard');
        }

        $this->assertGuest();
        expect(User::count())->toBe(0);
    });

    it('spends a stamp on its first use, even when the form then fails its own validation', function (): void {
        $good = botGuardStamp();

        // A post that gets past the guard spends the stamp, and the replay is refused.
        $this->post(route('register.store'), botGuardSignup(['signup_stamp' => $good, 'password_confirmation' => 'different']))
            ->assertSessionHasErrors('password')
            ->assertSessionDoesntHaveErrors('signup_guard');
        $this->post(route('register.store'), botGuardSignup(['signup_stamp' => $good, 'username' => 'other-user', 'email' => 'other@example.com']))
            ->assertSessionHasErrors('signup_guard');
        expect(User::where('email', 'other@example.com')->exists())->toBeFalse();
    });

    it('asks nothing of the form while the switch is off', function (): void {
        config(['identity.bot_guard.signup_form.enabled' => false]);

        $this->post(route('register.store'), botGuardSignup())->assertSessionDoesntHaveErrors();
        expect(User::where('email', 'test@example.com')->exists())->toBeTrue();
    });

    it('guards the social sign-up completion the same way', function (): void {
        $pending = ['identity.social.pending' => identityPendingSteamSignup()];
        $data = ['name' => 'Ada Lovelace', 'username' => 'ada-lovelace', 'email' => 'ada@example.test'];

        $this->withSession($pending)
            ->post('http://localhost/auth/steam/complete', [...$data, 'homepage' => 'x', 'signup_stamp' => botGuardStamp('social')])
            ->assertSessionHasErrors('signup_guard');
        $this->withSession($pending)
            ->post('http://localhost/auth/steam/complete', $data)
            ->assertSessionHasErrors('signup_guard');
        expect(User::where('email', 'ada@example.test')->exists())->toBeFalse();

        $this->withSession($pending)
            ->post('http://localhost/auth/steam/complete', [...$data, 'signup_stamp' => botGuardStamp('social')])
            ->assertSessionDoesntHaveErrors();
        expect(User::where('email', 'ada@example.test')->exists())->toBeTrue();
    });

    it('hands the social completion page its stamp', function (): void {
        $this->withSession(['identity.social.pending' => identityPendingSteamSignup()])
            ->get('http://localhost/auth/steam/complete')
            ->assertInertia(fn ($page) => $page->has('botGuard.stamp'));
    });
});

describe('Tor exit nodes (#768)', function (): void {
    beforeEach(function (): void {
        config(['identity.bot_guard.signup_form.enabled' => false]);
    });

    it('refuses registration from a listed exit node with a friendly message and creates nothing', function (): void {
        botGuardTorList();
        Queue::fake();

        $this->withServerVariables(['REMOTE_ADDR' => TOR_IP])
            ->post(route('register.store'), botGuardSignup())
            ->assertSessionHasErrors(['signup_guard' => __('Sign-ups are not possible over the Tor network. Please sign up from a regular connection, or contact support and we will help you.')]);

        $this->assertGuest();
        expect(User::count())->toBe(0)
            ->and(botGuardMetrics())->toContain('identity_signups_refused_total{reason="tor"} 1');
        Queue::assertNothingPushed();
    });

    it('matches an IPv6 exit however it is written', function (): void {
        botGuardTorList();

        $this->withServerVariables(['REMOTE_ADDR' => '2001:0db8:0:0:0:0:0:1'])
            ->post(route('register.store'), botGuardSignup())
            ->assertSessionHasErrors('signup_guard');
    });

    it('lets another address register and a listed one sign in', function (): void {
        botGuardTorList();
        $user = User::factory()->create();

        $this->withServerVariables(['REMOTE_ADDR' => OTHER_IP])
            ->post(route('register.store'), botGuardSignup())
            ->assertSessionDoesntHaveErrors();
        expect(User::where('email', 'test@example.com')->exists())->toBeTrue();

        auth()->logout();
        $this->withServerVariables(['REMOTE_ADDR' => TOR_IP])
            ->post(route('login'), ['email' => $user->email, 'password' => 'password']);
        $this->assertAuthenticatedAs($user);
    });

    it('blocks nothing when the list is empty, missing or stale', function (): void {
        // Missing.
        $this->withServerVariables(['REMOTE_ADDR' => TOR_IP])
            ->post(route('register.store'), botGuardSignup())->assertSessionDoesntHaveErrors();
        auth()->logout();

        // Empty: a list holding no address at all.
        Cache::store(config('cache.persistent_store'))->put('identity:tor-exit-list', ['fetched_at' => now()->getTimestamp(), 'ips' => []]);
        expect(app(TorExitList::class)->contains(TOR_IP))->toBeFalse();

        // Stale: the same list a day and an hour on, with no refresh in between.
        botGuardTorList();
        expect(app(TorExitList::class)->contains(TOR_IP))->toBeTrue();
        $this->travel(25)->hours();

        expect(app(TorExitList::class)->contains(TOR_IP))->toBeFalse()
            ->and(app(TorExitList::class)->usable())->toBeFalse();

        $this->withServerVariables(['REMOTE_ADDR' => TOR_IP])
            ->post(route('register.store'), botGuardSignup(['username' => 'late-user', 'email' => 'late@example.com']))
            ->assertSessionDoesntHaveErrors();
    });

    it('keeps the last list when a fetch fails, answers badly or comes back short', function (): void {
        botGuardTorList();

        botGuardTorAnswer(Http::response('boom', 503));
        expect(app(TorExitList::class)->refresh())->toBeFalse();

        botGuardTorAnswer(new ConnectionException('no route'));
        expect(app(TorExitList::class)->refresh())->toBeFalse();

        botGuardTorAnswer(Http::response("203.0.113.9\n"));
        expect(app(TorExitList::class)->refresh())->toBeFalse();

        expect(app(TorExitList::class)->contains(TOR_IP))->toBeTrue()
            ->and(botGuardMetrics())->toContain('identity_tor_exit_list_refreshes_total{outcome="failed"} 3');
    });

    it('never lets a failed fetch break the command or registration', function (): void {
        botGuardTorAnswer(new RuntimeException('dns'));

        $this->artisan('identity:refresh-tor-exit-list')->assertSuccessful();

        $this->withServerVariables(['REMOTE_ADDR' => TOR_IP])
            ->post(route('register.store'), botGuardSignup())->assertSessionDoesntHaveErrors();
    });

    it('is switched off by its own setting', function (): void {
        botGuardTorList();
        config(['identity.bot_guard.tor.block' => false]);

        $this->withServerVariables(['REMOTE_ADDR' => TOR_IP])
            ->post(route('register.store'), botGuardSignup())->assertSessionDoesntHaveErrors();
    });

    it('reports the list age and is scheduled hourly', function (): void {
        expect(app(TorExitList::class)->ageSeconds())->toBeNull();

        botGuardTorList();
        $this->travel(90)->seconds();

        expect(app(TorExitList::class)->ageSeconds())->toBe(90);

        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event): bool => str_contains((string) $event->command, 'identity:refresh-tor-exit-list'));

        expect($event)->not->toBeNull()
            ->and($event->expression)->toBe('7 * * * *');
    });
});

describe('the login limit per account (#769)', function (): void {
    function botGuardLogin(string $email, string $ip, string $password = 'wrong-password')
    {
        return test()->withServerVariables(['REMOTE_ADDR' => $ip])->post(route('login'), ['email' => $email, 'password' => $password]);
    }

    it('refuses wrong passwords beyond the ceiling across many IPs, while the right one always signs in and clears the counter', function (): void {
        $user = User::factory()->create();

        for ($i = 1; $i <= 20; $i++) {
            botGuardLogin($user->email, '203.0.113.'.$i)->assertSessionHasErrors('email');
            $this->assertGuest();
        }

        // The 21st wrong password, from a fresh IP, is refused with the limit message and still counted.
        botGuardLogin($user->email, '203.0.113.99')->assertSessionHasErrors('email');
        expect(session('errors')->first('email'))->toContain('Too many failed sign-in attempts')
            ->and(botGuardMetrics())->toContain('identity_login_account_limited_total 1');
        $this->assertGuest();

        // Another address is not affected.
        $other = User::factory()->create();
        botGuardLogin($other->email, '203.0.113.98', 'password');
        $this->assertAuthenticatedAs($other);
        auth()->logout();

        // The right password signs in while limited, and clears the counter.
        botGuardLogin($user->email, '203.0.113.150', 'password');
        $this->assertAuthenticatedAs($user);
        auth()->logout();

        botGuardLogin($user->email, '203.0.113.151')->assertSessionHasErrors('email');
        expect(session('errors')->first('email'))->not->toContain('Too many failed sign-in attempts');
    });

    it('leaves a normal sign-in alone, a few typos included', function (): void {
        $user = User::factory()->create();

        botGuardLogin($user->email, OTHER_IP)->assertSessionHasErrors('email');
        botGuardLogin($user->email, OTHER_IP)->assertSessionHasErrors('email');
        botGuardLogin($user->email, OTHER_IP, 'password');

        $this->assertAuthenticatedAs($user);
    });

    it('counts addresses that do not exist exactly like ones that do', function (): void {
        for ($i = 1; $i <= 20; $i++) {
            botGuardLogin('nobody@example.test', '203.0.113.'.$i);
        }

        botGuardLogin('nobody@example.test', '203.0.113.99')->assertSessionHasErrors('email');
        expect(session('errors')->first('email'))->toContain('Too many failed sign-in attempts');
        expect(botGuardMetrics())->toContain('identity_login_account_limited_total 1');
    });

    it('does not count a successful sign-in or a failure on another form', function (): void {
        $user = User::factory()->create();

        for ($i = 1; $i <= 25; $i++) {
            botGuardLogin($user->email, '203.0.113.'.$i, 'password');
            auth()->logout();
        }

        expect(botGuardMetrics())->not->toContain('identity_login_account_limited_total 1');
    });

    it('is switched off by its own setting and its numbers are configurable', function (): void {
        config(['identity.bot_guard.login_account_limit.attempts' => 3]);
        $user = User::factory()->create();

        for ($i = 1; $i <= 3; $i++) {
            botGuardLogin($user->email, '203.0.113.'.$i);
        }

        botGuardLogin($user->email, '203.0.113.99')->assertSessionHasErrors('email');
        expect(session('errors')->first('email'))->toContain('Too many failed sign-in attempts');

        config(['identity.bot_guard.login_account_limit.enabled' => false]);
        botGuardLogin($user->email, '203.0.113.98')->assertSessionHasErrors('email');
        expect(session('errors')->first('email'))->not->toContain('Too many failed sign-in attempts');
    });

    it('does not count a sign-in the ALTCHA gate refused before authentication', function (): void {
        config(['altcha.login' => true, 'altcha.login_failures' => 1]);
        $user = User::factory()->create();
        $key = 'login|account|'.hash('sha256', strtolower($user->email));

        botGuardLogin($user->email, OTHER_IP)->assertSessionHasErrors('email');
        expect(RateLimiter::attempts($key))->toBe(1);

        // The challenge is due now; without a solution the gate refuses, authentication never runs.
        botGuardLogin($user->email, '203.0.113.77')->assertSessionHasErrors();
        botGuardLogin($user->email, '203.0.113.78', 'password')->assertSessionHasErrors();
        $this->assertGuest();

        expect(RateLimiter::attempts($key))->toBe(1);
    });

    it('counts failures by coarse network', function (): void {
        botGuardTorList();
        $user = User::factory()->create();

        botGuardLogin($user->email, TOR_IP);
        botGuardLogin($user->email, OTHER_IP);

        $metrics = botGuardMetrics();

        expect($metrics)->toContain('identity_login_failures_total{network="tor"} 1')
            ->and($metrics)->toContain('identity_login_failures_total{network="other"} 1');
    });
});

it('puts no address, name or IP into a metric or a log line', function (): void {
    botGuardTorList();
    config(['identity.bot_guard.signup_form.enabled' => true]);

    $records = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$records): void {
        $records[] = $event->message.json_encode($event->context);
    });

    $address = 'secret.person@example.test';

    for ($i = 1; $i <= 22; $i++) {
        botGuardLogin($address, '198.51.100.'.(100 + $i));
    }

    $this->withServerVariables(['REMOTE_ADDR' => TOR_IP])
        ->post(route('register.store'), botGuardSignup(['name' => 'Secret Person', 'email' => $address, 'homepage' => 'x']));
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.200'])
        ->post(route('register.store'), botGuardSignup(['name' => 'Secret Person', 'email' => $address, 'homepage' => 'x']));

    $haystack = botGuardMetrics().implode("\n", $records);

    expect($records)->not->toBeEmpty();

    foreach (['secret.person', 'Secret Person', TOR_IP, '198.51.100.1', '198.51.100.200', 'example.test'] as $needle) {
        expect($haystack)->not->toContain($needle);
    }

    expect(RateLimiter::attempts('login|account|secret.person@example.test'))->toBe(0);
});
