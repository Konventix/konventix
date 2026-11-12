<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Konventix\Compliance\Enums\DataSubjectRequestState;
use Konventix\Compliance\Enums\DataSubjectRequestType;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Enums\ModuleResponseState;
use Konventix\Compliance\Events\UserDeletionRequested;
use Konventix\Compliance\Gdpr\GdprHandler;
use Konventix\Compliance\Gdpr\GdprHandlerRegistry;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\Compliance\Listeners\NotifySubjectOfRequestOutcome;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Compliance\Models\DataSubjectRequest;
use Konventix\Identity\Accounts\UnconfirmedAccounts;
use Konventix\Identity\Actions\PurgeUnconfirmedAccount;
use Konventix\Identity\Enums\AccountState;
use Konventix\Identity\Models\SocialIdentity;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Brands\BrandContext;

/*
| #771 (D-BOT-05): accounts whose address was never confirmed seven days
| after sign-up and that hold nothing are removed through the subject
| deletion. Off by default; the dry run says why an account stays.
*/

/** An unconfirmed account of the given age (days) that holds nothing. */
function purgeCandidate(int $ageDays = 10, array $attributes = []): User
{
    return User::factory()->unverified()->create([
        'remember_token' => null,
        'created_at' => now()->subDays($ageDays),
        ...$attributes,
    ]);
}

/** @return array<string, mixed> */
function purgeRun(array $options = []): array
{
    Artisan::call('identity:purge-unconfirmed-accounts', $options);

    return ['output' => Artisan::output()];
}

beforeEach(function (): void {
    $this->withBrand();
    config(['identity.unconfirmed_cleanup.enabled' => false, 'identity.unconfirmed_cleanup.days' => 7]);
});

it('ships switched off, with seven days and a cap per run', function (): void {
    $defaults = require base_path('config/identity.php');

    expect($defaults['unconfirmed_cleanup']['enabled'])->toBeFalse()
        ->and($defaults['unconfirmed_cleanup']['days'])->toBe(7)
        ->and($defaults['unconfirmed_cleanup']['max_per_run'])->toBeGreaterThan(0);
});

it('keeps a confirmed account, a young unconfirmed one and one that was confirmed once', function (): void {
    config(['identity.unconfirmed_cleanup.enabled' => true]);

    $confirmed = User::factory()->create(['remember_token' => null, 'created_at' => now()->subDays(30)]);
    $young = purgeCandidate(3);
    // Confirmed once, then changed the address (#648): `email_verified_at` is cleared again.
    $changed = purgeCandidate(30, ['email_first_verified_at' => now()->subDays(20)]);

    purgeRun();

    foreach ([$confirmed, $young, $changed] as $user) {
        expect($user->fresh()->state)->toBe(AccountState::Active);
    }

    expect(DataSubjectRequest::query()->count())->toBe(0);
});

it('keeps an old unconfirmed account with a footprint and the dry run says why', function (): void {
    $social = purgeCandidate();
    SocialIdentity::unguarded(fn () => SocialIdentity::create(['user_id' => $social->getKey(), 'provider' => 'steam', 'provider_user_id' => '7656', 'nickname' => 'x', 'linked_at' => now()]));

    $profile = purgeCandidate(10, ['tagline' => 'Hello']);
    $signedIn = purgeCandidate(10, ['remember_token' => 'abc']);
    $mailed = purgeCandidate();
    MessageRecord::factory()->create(['recipient_id' => $mailed->getKey(), 'template_key' => 'support.reply']);
    $empty = purgeCandidate();

    $output = purgeRun(['--dry-run' => true, '--ids' => true])['output'];

    expect($output)->toContain('Never confirmed and older than 7 days: 5 account(s).')
        ->toContain('would be deleted: 1')
        ->toContain('identity.social-identity')
        ->toContain('identity.profile')
        ->toContain('identity.sign-in')
        ->toContain('messaging.messages')
        ->toContain('Ids that would be deleted: '.$empty->getKey())
        ->not->toContain($empty->email)
        ->not->toContain($empty->name);

    foreach ([$social, $profile, $signedIn, $mailed, $empty] as $user) {
        expect($user->fresh()->state)->toBe(AccountState::Active);
    }
});

it('keeps an account that any other module holds something for', function (): void {
    $user = purgeCandidate();

    app(GdprHandlerRegistry::class)->register(new class implements GdprHandler
    {
        public function module(): string
        {
            return 'zz-probe';
        }

        public function exportFor(SubjectRef $subject): array
        {
            return ['orders' => [['number' => 'R-1']], 'carts' => []];
        }

        public function delete(SubjectRef $subject, DeletionMode $mode): void {}
    });

    expect(app(UnconfirmedAccounts::class)->keepReasons($user))->toBe(['zz-probe.orders']);
});

it('keeps an account whose module cannot answer', function (): void {
    $user = purgeCandidate();

    app(GdprHandlerRegistry::class)->register(new class implements GdprHandler
    {
        public function module(): string
        {
            return 'zz-broken';
        }

        public function exportFor(SubjectRef $subject): array
        {
            throw new RuntimeException('down');
        }

        public function delete(SubjectRef $subject, DeletionMode $mode): void {}
    });

    expect(app(UnconfirmedAccounts::class)->keepReasons($user))->toBe(['zz-broken.unreadable']);
});

it('deletes an old unconfirmed empty account through the subject deletion when switched on', function (): void {
    config(['identity.unconfirmed_cleanup.enabled' => true]);

    $empty = purgeCandidate();
    $other = purgeCandidate(10, ['tagline' => 'keeps me']);

    $output = purgeRun()['output'];

    expect($output)->toContain('Deleted through the subject deletion: 1.');

    // The normal path: a deletion request, every registered module answered, the tombstone.
    $request = DataSubjectRequest::query()->where('subject_id', $empty->getKey())->sole();
    $modules = app(GdprHandlerRegistry::class)->moduleNames();

    expect($request->type)->toBe(DataSubjectRequestType::Deletion)
        ->and($request->mode)->toBe(DeletionMode::Anonymize)
        ->and($request->state)->toBe(DataSubjectRequestState::Fulfilled)
        ->and($request->responses()->pluck('module')->sort()->values()->all())->toBe(collect($modules)->sort()->values()->all())
        ->and($request->responses()->where('state', '!=', ModuleResponseState::Completed)->count())->toBe(0)
        ->and($empty->fresh()->state)->toBe(AccountState::Anonymized)
        ->and($other->fresh()->state)->toBe(AccountState::Active);

    $entry = AuditLogEntry::query()->where('action', 'identity.account.unconfirmed-purged')->sole();

    expect($entry->subject_id)->toBe((string) $empty->getKey())
        ->and($entry->context)->toMatchArray(['rule' => 'unconfirmed-account-cleanup', 'days' => 7]);

    expect($request->opened_by_rule)->toBe('unconfirmed-account-cleanup')
        ->and(AuditLogEntry::query()->where('action', 'compliance.deletion.dispatched')->where('subject_id', (string) $empty->getKey())->exists())->toBeTrue();
});

it('deletes nothing in a dry run, even when switched on', function (): void {
    config(['identity.unconfirmed_cleanup.enabled' => true]);

    $empty = purgeCandidate();

    $output = purgeRun(['--dry-run' => true])['output'];

    expect($output)->toContain('Dry run: nothing was changed.')
        ->and($empty->fresh()->state)->toBe(AccountState::Active)
        ->and(DataSubjectRequest::query()->count())->toBe(0);
});

it('only reports while the switch is off', function (): void {
    $empty = purgeCandidate();

    $output = purgeRun()['output'];

    expect($output)->toContain('switched off')->toContain('would be deleted: 1')
        ->and($empty->fresh()->state)->toBe(AccountState::Active)
        ->and(DataSubjectRequest::query()->count())->toBe(0);
});

it('removes at most the limit in one run', function (): void {
    config(['identity.unconfirmed_cleanup.enabled' => true]);

    purgeCandidate();
    purgeCandidate();
    purgeCandidate();

    $output = purgeRun(['--limit' => 2])['output'];

    expect($output)->toContain('Deleted through the subject deletion: 2.')->toContain('Left for the next run (limit 2): 1.')
        ->and(User::query()->where('state', AccountState::Anonymized->value)->count())->toBe(2);
});

it('re-checks the account when it deletes: one that signed in since stays', function (): void {
    config(['identity.unconfirmed_cleanup.enabled' => true]);

    $user = purgeCandidate();
    $user->forceFill(['remember_token' => 'abc'])->save();

    $result = app(ActionDispatcher::class)
        ->as(Actor::system('identity:unconfirmed-cleanup'))
        ->dispatch(PurgeUnconfirmedAccount::class, $user, 7);

    expect($result)->toBeFalse()->and($user->fresh()->state)->toBe(AccountState::Active);
});

it('lets only the system actor purge an account', function (): void {
    $user = purgeCandidate();

    expect(fn () => app(ActionDispatcher::class)
        ->as(Actor::fromPrincipal(User::factory()->create()))
        ->dispatch(PurgeUnconfirmedAccount::class, $user, 7))
        ->toThrow(AuthorizationDenied::class);
});

it('schedules the run daily and does nothing unless the switch is on', function (): void {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn (ScheduledEvent $event): bool => str_contains((string) $event->command, 'identity:purge-unconfirmed-accounts'));

    expect($events)->toHaveCount(1);

    $event = $events->first();

    expect($event->expression)->toBe('10 4 * * *')
        ->and($event->filtersPass(app()))->toBeFalse();

    config(['identity.unconfirmed_cleanup.enabled' => true]);

    expect($event->filtersPass(app()))->toBeTrue();
});

it('counts a real, untouched sign-up as holding nothing, so a module that starts to hold something by itself fails here', function (): void {
    Queue::fake();
    // Community is on for the production brand, and its membership projection
    // is the one thing every sign-up gets there; with the module off (the test
    // default) this test missed it and the cleanup kept every bot (2026-11-11).
    $this->activateModule('community');

    $this->post(route('register.store'), [
        'name' => 'Test User',
        'username' => 'test-user',
        'email' => 'test@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    $user = User::query()->where('email', 'test@example.com')->firstOrFail();

    // What the other modules project from the sign-up event. The verification
    // mail goes out through the queue (faked here), so record it as the
    // messaging module does.
    MessageRecord::factory()->create(['recipient_id' => $user->getKey(), 'template_key' => 'identity.verify-email']);

    // Leave the browser session behind, as a bot that never came back does.
    $this->app['auth']->guard('web')->logout();

    expect(DB::table('community_members')->where('user_id', $user->getKey())->exists())->toBeTrue()
        ->and(app(UnconfirmedAccounts::class)->keepReasons($user))->toBe([]);
});

it('keeps an account whose community membership holds an avatar, a banner or a hidden profile', function (string $field, string $value): void {
    $plain = purgeCandidate();
    $marked = purgeCandidate();
    $brandId = (string) app(BrandContext::class)->current()?->getKey();

    foreach ([$plain, $marked] as $user) {
        DB::table('community_members')->insert([
            'id' => (string) Str::ulid(),
            'brand_id' => $brandId,
            'user_id' => (string) $user->getKey(),
            'member_since' => now()->subDays(10),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    DB::table('community_members')->where('user_id', $marked->getKey())->update([$field => $value]);

    $accounts = app(UnconfirmedAccounts::class);

    expect($accounts->keepReasons($plain))->not->toContain('community.memberships')
        ->and($accounts->keepReasons($marked))->toContain('community.memberships');
})->with([
    'avatar' => ['avatar_url', 'https://example.test/a.png'],
    'banner' => ['banner_url', 'https://example.test/b.png'],
    'hidden' => ['hidden_at', '2026-11-10 10:00:00'],
]);

it('names the reasons of every account that stays with --ids --why, codes only', function (): void {
    $kept = purgeCandidate();
    SocialIdentity::factory()->create(['user_id' => $kept->getKey()]);

    $output = purgeRun(['--dry-run' => true, '--ids' => true, '--why' => true])['output'];

    expect($output)->toContain($kept->getKey().': identity.social-identity')
        ->and($output)->not->toContain((string) $kept->email);
});

it('does not mail the deletion acknowledgement to an address nobody confirmed', function (): void {
    Log::spy();

    // A request a person filed is acknowledged: with no Messaging recipient behind it the
    // attempt fails and is logged, which is how this test sees that it was tried.
    $filed = DataSubjectRequest::factory()->deletion()->create(['subject_id' => purgeCandidate()->getKey()]);
    app(NotifySubjectOfRequestOutcome::class)->handleDeletionRequested(new UserDeletionRequested((string) $filed->getKey(), $filed->subject_id, null, '', 'anonymize'));

    Log::shouldHaveReceived('warning')->once();

    // The same request opened by the cleanup rule is not.
    $ruled = DataSubjectRequest::factory()->deletion()->create(['subject_id' => purgeCandidate()->getKey(), 'opened_by_rule' => 'unconfirmed-account-cleanup']);
    app(NotifySubjectOfRequestOutcome::class)->handleDeletionRequested(new UserDeletionRequested((string) $ruled->getKey(), $ruled->subject_id, null, '', 'anonymize'));

    Log::shouldHaveReceived('warning')->once();
});
