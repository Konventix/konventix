<?php

declare(strict_types=1);

use Illuminate\Auth\Events\Verified;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Konventix\Identity\Mail\AuthMailer;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Jobs\SendQueuedMessage;
use Konventix\Platform\Models\Brand;
use Laravel\Fortify\Features;

/**
 * #648 (operator review): an address change is not a sign-up. The link for a
 * changed address says so (`identity.verify-email-change`, naming the brand),
 * and following it sends `identity.email-changed` instead of the welcome.
 * Which case applies is `users.email_first_verified_at`, stamped once by
 * `User::booted()`. `emailChange*` helper names are scoped to this file
 * (.ai/rules/tests.md: Pest helper names are process-global).
 *
 * @return Collection<int, SendQueuedMessage>
 */
function emailChangeMails(string $templateKey): Collection
{
    return Queue::pushed(
        SendQueuedMessage::class,
        fn (SendQueuedMessage $job): bool => $job->message->templateKey === $templateKey,
    );
}

/**
 * The `/settings/profile` form as the account holder sends it, with only the
 * address replaced.
 *
 * @return array<string, mixed>
 */
function emailChangeProfilePayload(User $user, string $email): array
{
    return [
        'name' => $user->name,
        'email' => $email,
        'username' => $user->username,
        'visibility' => 'internal',
        'timezone' => 'Europe/Berlin',
    ];
}

it('sends a new account the sign-up link and, once it is followed, one welcome', function (): void {
    $this->skipUnlessFortifyHas(Features::registration());
    $this->withBrand();
    Queue::fake();

    $this->post(route('register.store'), [
        'name' => 'Ada Lovelace',
        'username' => 'ada-signup',
        'email' => 'ada-signup@example.test',
        'password' => 'password',
        'password_confirmation' => 'password',
    ])->assertRedirect();

    $user = User::query()->where('email', 'ada-signup@example.test')->firstOrFail();

    expect(emailChangeMails('identity.verify-email'))->toHaveCount(1)
        ->and(emailChangeMails('identity.verify-email-change'))->toHaveCount(0)
        ->and($user->email_first_verified_at)->toBeNull();

    $this->actingAs($user)->get(emailChangeMails('identity.verify-email')->first()->message->payload->verifyUrl);

    expect($user->fresh()->hasVerifiedEmail())->toBeTrue()
        ->and(emailChangeMails('identity.welcome'))->toHaveCount(1)
        ->and(emailChangeMails('identity.email-changed'))->toHaveCount(0);
});

it('sends a changed profile address the change link with the brand name, and no welcome once it is confirmed', function (): void {
    $brand = $this->withBrand(Brand::factory()->withDomain('sxlan.emailchange.test')->create());
    $user = User::factory()->create(['email' => 'old@emailchange.test']);
    Queue::fake();

    $this->actingAs($user)
        ->patch('http://sxlan.emailchange.test/settings/profile', emailChangeProfilePayload($user, 'new@emailchange.test'))
        ->assertRedirect();

    $links = emailChangeMails('identity.verify-email-change');
    expect($links)->toHaveCount(1)
        ->and(emailChangeMails('identity.verify-email'))->toHaveCount(0);

    $message = $links->first()->message;
    expect($message->recipientEmail)->toBe('new@emailchange.test')
        ->and($message->topicKey)->toBeNull()
        ->and($message->urgent)->toBeTrue()
        ->and($message->payload->brandName)->toBe($brand->name)
        ->and(parse_url($message->payload->verifyUrl, PHP_URL_HOST))->toBe('sxlan.emailchange.test');

    // The person opens the mail later, in a new request on the brand host.
    $this->travel(10)->minutes();
    $this->app->forgetScopedInstances();
    $this->actingAs($user->fresh())->get($message->payload->verifyUrl)->assertRedirect();

    expect($user->fresh()->hasVerifiedEmail())->toBeTrue()
        ->and(emailChangeMails('identity.welcome'))->toHaveCount(0);

    $confirmed = emailChangeMails('identity.email-changed');
    expect($confirmed)->toHaveCount(1);

    $confirmation = $confirmed->first()->message;
    expect($confirmation->recipientEmail)->toBe('new@emailchange.test')
        ->and($confirmation->topicKey)->toBeNull()
        ->and($confirmation->payload->brandName)->toBe($brand->name)
        ->and($confirmation->payload->email)->toBe('new@emailchange.test')
        ->and(parse_url((string) $confirmation->payload->settingsUrl, PHP_URL_HOST))->toBe('sxlan.emailchange.test')
        ->and(parse_url((string) $confirmation->payload->settingsUrl, PHP_URL_PATH))->toBe('/settings/profile');
});

it('tells the change from the first confirmation on the confirming save itself, within the same second', function (): void {
    $this->withBrand();
    $user = User::factory()->create(['email' => 'same-second@emailchange.test']);
    Queue::fake();

    $user->forceFill(['email' => 'same-second-new@emailchange.test', 'email_verified_at' => null])->save();
    $user->markEmailAsVerified();
    event(new Verified($user));

    expect(emailChangeMails('identity.email-changed'))->toHaveCount(1)
        ->and(emailChangeMails('identity.welcome'))->toHaveCount(0);
});

it('sends the change wording again when the link for a changed address is resent', function (): void {
    $this->withBrand(Brand::factory()->withDomain('sxlan.emailchange.test')->create());
    $user = User::factory()->create(['email' => 'old@emailchange.test']);
    Queue::fake();

    $this->actingAs($user)
        ->patch('http://sxlan.emailchange.test/settings/profile', emailChangeProfilePayload($user, 'new@emailchange.test'))
        ->assertRedirect();

    $this->actingAs($user->fresh())
        ->post('http://sxlan.emailchange.test'.route('verification.send', absolute: false))
        ->assertRedirect();

    $links = emailChangeMails('identity.verify-email-change');
    expect($links)->toHaveCount(2)
        ->and($links->last()->message->recipientEmail)->toBe('new@emailchange.test')
        ->and(emailChangeMails('identity.verify-email'))->toHaveCount(0);
});

it('keeps the sign-up wording on resend for an account that never confirmed an address', function (): void {
    $this->withBrand();
    $user = User::factory()->unverified()->create();
    Queue::fake();

    $this->actingAs($user)->post(route('verification.send'));

    expect(emailChangeMails('identity.verify-email'))->toHaveCount(1)
        ->and(emailChangeMails('identity.verify-email-change'))->toHaveCount(0);
});

it('sends nothing for a change of letter case alone', function (): void {
    $this->withBrand();
    $user = User::factory()->create(['email' => 'soul@emailchange.test']);
    Queue::fake();

    $this->actingAs($user)
        ->patch('/settings/profile', emailChangeProfilePayload($user, 'Soul@emailchange.test'))
        ->assertRedirect();

    expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
    Queue::assertNotPushed(SendQueuedMessage::class);
});

it('stamps the first confirmation once, with its own time, and keeps it through later changes', function (): void {
    $user = User::factory()->unverified()->create();
    expect($user->fresh()->email_first_verified_at)->toBeNull();

    $this->travelTo(now()->startOfMinute());
    $user->markEmailAsVerified();
    $first = $user->fresh()->email_first_verified_at;

    expect($first)->not->toBeNull()
        ->and($first->equalTo($user->fresh()->email_verified_at))->toBeTrue();

    $this->travel(1)->day();
    $user->forceFill(['email' => 'later@emailchange.test', 'email_verified_at' => null])->save();
    $user->markEmailAsVerified();

    expect($user->fresh()->email_first_verified_at->equalTo($first))->toBeTrue()
        ->and($user->fresh()->email_verified_at->greaterThan($first))->toBeTrue();
});

it('stamps an account created with a confirmed address', function (): void {
    $user = User::factory()->create();

    expect($user->fresh()->email_first_verified_at)->not->toBeNull()
        ->and($user->fresh()->email_first_verified_at->equalTo($user->fresh()->email_verified_at))->toBeTrue();
});

/**
 * The fallback when the instance no longer describes the confirming save
 * (`SendWelcomeOnVerified`'s docblock): a stamp older than the current
 * confirmation is an address change, an equal one the first confirmation.
 */
it('reads an older stamp as an address change on a re-read instance, and an equal one as the first confirmation', function (): void {
    $this->withBrand();
    Queue::fake();

    $changed = User::factory()->create([
        'email_first_verified_at' => now()->subDays(2),
        'email_verified_at' => now(),
    ]);
    event(new Verified($changed->fresh()));

    expect(emailChangeMails('identity.email-changed'))->toHaveCount(1)
        ->and(emailChangeMails('identity.welcome'))->toHaveCount(0);

    $fresh = User::factory()->create();
    event(new Verified($fresh->fresh()));

    expect(emailChangeMails('identity.welcome'))->toHaveCount(1)
        ->and(emailChangeMails('identity.email-changed'))->toHaveCount(1);
});

it('sends no address-changed mail to an address marked undeliverable', function (): void {
    $this->withBrand();
    Queue::fake();

    $user = User::factory()->undeliverable()->create([
        'email_first_verified_at' => now()->subDays(2),
        'email_verified_at' => now(),
    ]);
    event(new Verified($user->fresh()));

    Queue::assertNotPushed(SendQueuedMessage::class);
});

it('leaves the profile link out of the address-changed mail when the brand answers on no host', function (): void {
    $brand = $this->withBrand(Brand::factory()->create());
    expect($brand->domains()->exists())->toBeFalse();
    Queue::fake();

    $user = User::factory()->create(['email' => 'nohost@emailchange.test']);
    app(AuthMailer::class)->sendEmailChanged($user, $brand->getKey());

    $payload = emailChangeMails('identity.email-changed')->first()->message->payload;
    expect($payload->settingsUrl)->toBeNull()
        ->and($payload->email)->toBe('nohost@emailchange.test');
});

it('backfills the first confirmation for confirmed accounts and leaves unconfirmed ones empty', function (): void {
    $confirmed = User::factory()->create(['email_verified_at' => now()->subYear()]);
    $unconfirmed = User::factory()->unverified()->create();

    // Take the column away and bring it back: the state of an instance
    // before #648.
    $migration = require base_path('app-modules/identity/database/migrations/2026_11_04_648000_add_email_first_verified_at_to_users_table.php');
    $migration->down();
    $migration->up();

    $row = fn (User $user): object => DB::table('users')->where('id', $user->getKey())->first(['email_verified_at', 'email_first_verified_at']);

    expect($row($confirmed)->email_first_verified_at)->not->toBeNull()
        ->and($row($confirmed)->email_first_verified_at)->toBe($row($confirmed)->email_verified_at)
        ->and($row($unconfirmed)->email_first_verified_at)->toBeNull();
});
