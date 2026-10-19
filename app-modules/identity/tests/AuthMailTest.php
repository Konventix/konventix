<?php

declare(strict_types=1);

use Illuminate\Auth\Events\Verified;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Konventix\Identity\Mail\AuthMailer;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Enums\MessageStatus;
use Konventix\Messaging\Jobs\SendQueuedMessage;
use Konventix\Messaging\Mail\MailQuota;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Operators\OperatorContext;
use Konventix\Platform\Shop\ShopCatalogue;
use Laravel\Fortify\Features;

/**
 * ADR-0048 point 5: Identity's authentication mail goes through Messaging —
 * `User::sendEmailVerificationNotification()` / `sendPasswordResetNotification()`
 * call `Mail\AuthMailer`, and `Listeners\SendWelcomeOnVerified` follows the
 * first verification with `identity.welcome`. `authMail*` helper names are
 * scoped to this file — .ai/rules/tests.md: Pest helper function names are
 * process-global across every module's test files in one run.
 */
function authMailPushed(string $templateKey): array
{
    Queue::assertPushedOn(
        'messaging',
        SendQueuedMessage::class,
        fn (SendQueuedMessage $job): bool => $job->message->templateKey === $templateKey,
    );

    return Queue::pushed(
        SendQueuedMessage::class,
        fn (SendQueuedMessage $job): bool => $job->message->templateKey === $templateKey,
    )->all();
}

beforeEach(function () {
    $this->skipUnlessFortifyHas(Features::registration());
});

it('sends identity.verify-email with a signed link on registration, and following it verifies the account', function (): void {
    $this->withBrand();
    Queue::fake();

    $this->post(route('register.store'), [
        'name' => 'Ada Lovelace',
        'username' => 'ada-lovelace',
        'email' => 'ada@example.test',
        'password' => 'password',
        'password_confirmation' => 'password',
    ])->assertRedirect(route('dashboard', absolute: false));

    $user = User::where('email', 'ada@example.test')->firstOrFail();
    expect($user->hasVerifiedEmail())->toBeFalse();

    $pushed = authMailPushed('identity.verify-email');
    expect($pushed)->toHaveCount(1);
    expect($pushed[0]->message->recipientId)->toBe($user->getKey());
    expect($pushed[0]->message->recipientEmail)->toBe('ada@example.test');

    $payload = $pushed[0]->message->payload->toArray();
    expect($payload['verifyUrl'])->toContain('signature=');

    $this->actingAs($user)->get($payload['verifyUrl']);

    expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
});

it('sends identity.password-reset with a link naming the token route and the email, on forgot-password', function (): void {
    $this->skipUnlessFortifyHas(Features::resetPasswords());
    $this->withBrand();
    Queue::fake();

    $user = User::factory()->create(['email' => 'reset-me@example.test']);

    $this->post(route('password.email'), ['email' => 'reset-me@example.test']);

    $pushed = authMailPushed('identity.password-reset');
    expect($pushed)->toHaveCount(1);
    expect($pushed[0]->message->recipientId)->toBe($user->getKey());

    $payload = $pushed[0]->message->payload->toArray();
    expect($payload['resetUrl'])->toContain('/reset-password/')
        ->and($payload['resetUrl'])->toContain('email=');
    expect(parse_url($payload['resetUrl'], PHP_URL_QUERY))->toContain('reset-me%40example.test');
});

/**
 * #311: the operator admin `konventix:install` creates never gets a
 * `BrandMembership` of its own (nothing on the console host resolves a
 * brand to stamp one), and a reset requested from the console host itself
 * carries no ambient brand either. `resolveBrandId()`'s third fallback —
 * the instance's only brand — is what makes this send instead of the
 * `Log::warning` it used to end in. `TestCase::setUp()` already creates one
 * brand for every RefreshDatabase test, so the instance already has exactly
 * one without this test adding another.
 */
it('sends the reset mail from the operator host when the instance has one brand and the account no membership (#311)', function (): void {
    $this->skipUnlessFortifyHas(Features::resetPasswords());
    Queue::fake();
    Log::spy();

    $operator = Operator::factory()->create(['admin_host' => 'admin.solebrand.test']);
    $user = User::factory()->create(['email' => 'reset-solebrand@example.test']);

    $this->post("http://{$operator->admin_host}/forgot-password", ['email' => 'reset-solebrand@example.test']);

    $pushed = authMailPushed('identity.password-reset');
    expect($pushed)->toHaveCount(1);
    expect($pushed[0]->message->recipientId)->toBe($user->getKey());

    Log::shouldNotHaveReceived('warning');
});

/**
 * #311's fallback is deliberately narrow: with a second brand on the
 * instance, "the only brand" is no longer a sensible answer, and guessing
 * one over the other would send the mail with the wrong brand's sender
 * identity and links. The account still has no membership, so this stays
 * the same skip-and-log shape every other `resolveBrandId()` caller falls
 * back to.
 */
it('still skips and logs when two brands exist and the account belongs to neither', function (): void {
    $this->skipUnlessFortifyHas(Features::resetPasswords());
    app(BrandContext::class)->forget();
    Brand::factory()->create();
    Queue::fake();
    Log::spy();

    $user = User::factory()->create();

    app(AuthMailer::class)->sendPasswordReset($user, 'a-token');

    Queue::assertNotPushed(SendQueuedMessage::class);
    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => str_contains($message, 'Password reset mail skipped')
            && $context['user_id'] === $user->getKey());
});

it('sends identity.welcome on its own topic when a user is verified', function (): void {
    $brand = $this->withBrand();
    Queue::fake();

    $user = User::factory()->unverified()->create();

    event(new Verified($user));

    $pushed = authMailPushed('identity.welcome');
    expect($pushed)->toHaveCount(1);
    expect($pushed[0]->message->topicKey)->toBe('identity.welcome');
    expect($pushed[0]->message->recipientId)->toBe($user->getKey());

    $payload = $pushed[0]->message->payload->toArray();
    expect($payload['brandName'])->toBe($brand->name);
    expect($payload['shopUrl'])->toBeNull();
});

it('links the shop in the welcome mail once the brand has something in it', function (): void {
    $this->withBrand();
    Queue::fake();
    app()->instance(ShopCatalogue::class, new class implements ShopCatalogue
    {
        public function hasPublishedProducts(string $brandId): bool
        {
            return true;
        }
    });

    $user = User::factory()->unverified()->create();
    event(new Verified($user));

    $payload = authMailPushed('identity.welcome')[0]->message->payload->toArray();

    expect($payload['shopUrl'])->toEndWith('/shop');
});

it('logs a warning and sends nothing when no brand can be resolved for the welcome mail', function (): void {
    app(BrandContext::class)->forget();
    // #311: TestCase::setUp() already gives every RefreshDatabase test one
    // brand, and one brand is exactly what resolveBrandId()'s new fallback
    // answers for — a second brand is what keeps this test's "no brand
    // resolvable" premise true under that fallback.
    Brand::factory()->create();
    Queue::fake();
    Log::spy();

    $user = User::factory()->unverified()->create();

    event(new Verified($user));

    Queue::assertNotPushed(SendQueuedMessage::class);
    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => str_contains($message, 'no brand could be resolved')
            && $context['user_id'] === $user->getKey());
});

/**
 * #355: a password reset is what a person locked out during an announcement
 * wave needs *now*, so `AuthMailer` sends it urgent — never held for the
 * mail budget, though it still counts against it. The brand has no transport
 * of its own, so it spends the shared `default` budget (`MailQuota::scopeFor()`),
 * which `record()` fills for it. 12:00 UTC keeps quiet hours out of the way.
 */
it('sends a password reset even when the mail budget is exhausted', function (): void {
    $this->skipUnlessFortifyHas(Features::resetPasswords());
    $brand = $this->withBrand();
    config(['messaging.mail_quota.per_hour' => 1]);
    $this->travelTo(Carbon::parse('2026-09-21 12:00:00', 'UTC'));
    app(MailQuota::class)->record($brand->getKey());

    User::factory()->create(['email' => 'locked-out@example.test']);

    $this->post(route('password.email'), ['email' => 'locked-out@example.test']);

    $row = MessageRecord::withoutBrandScope()->where('template_key', 'identity.password-reset')->sole();
    expect($row->status)->toBeIn([MessageStatus::Queued, MessageStatus::Sent])
        ->and($row->hold_reason)->toBeNull()
        ->and($row->urgent)->toBeTrue();
});

it('holds the welcome mail under the same budget', function (): void {
    $brand = $this->withBrand();
    config(['messaging.mail_quota.per_hour' => 1]);
    $this->travelTo(Carbon::parse('2026-09-21 12:00:00', 'UTC'));
    app(MailQuota::class)->record($brand->getKey());

    $user = User::factory()->unverified()->create();

    event(new Verified($user));

    $row = MessageRecord::withoutBrandScope()->where('template_key', 'identity.welcome')->sole();
    expect($row->status)->toBe(MessageStatus::Held)
        ->and($row->hold_reason)->toBe(MailQuota::HOLD_REASON)
        ->and($row->urgent)->toBeFalse();
});

it('references no Laravel stock auth notification anywhere under app-modules', function (): void {
    $needlePrefix = 'Illuminate'.'\\Auth\\Notifications\\';
    $needles = [$needlePrefix.'VerifyEmail', $needlePrefix.'ResetPassword'];

    $offenders = [];

    foreach (File::allFiles(base_path('app-modules')) as $file) {
        if ($file->getExtension() !== 'php' || $file->getRealPath() === __FILE__) {
            continue;
        }

        $contents = File::get($file->getRealPath());

        foreach ($needles as $needle) {
            if (str_contains($contents, $needle)) {
                $offenders[] = $file->getRelativePathname();
            }
        }
    }

    expect($offenders)->toBe([]);
});

it('signs the verification link against the brand host when it is sent from the operator console host', function (): void {
    $operator = Operator::factory()->create();
    $operator->forceFill(['admin_host' => 'admin.authmail-host.test'])->save();
    $brand = Brand::factory()->for($operator)->withDomain('brand.authmail-host.test')->create();
    $user = User::factory()->unverified()->create();
    BrandMembership::factory()->create(['user_id' => $user->getKey(), 'brand_id' => $brand->getKey()]);
    Queue::fake();

    // Run the mailer inside a request that resolved the operator host.
    app(OperatorContext::class)->set($operator);
    app(AuthMailer::class)->sendVerification($user);

    $job = Queue::pushed(SendQueuedMessage::class)->first();
    $link = $job->message->payload->verifyUrl;

    expect(parse_url($link, PHP_URL_HOST))->toBe('brand.authmail-host.test')
        ->and(URL::hasValidSignature(Request::create($link)))->toBeTrue();
});
