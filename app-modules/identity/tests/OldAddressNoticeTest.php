<?php

declare(strict_types=1);

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\Identity\Data\EmailChangedOldAddressMailData;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Data\SendMessageData;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Events\MessageQueued;
use Konventix\Messaging\Gdpr\MessagingGdprHandler;
use Konventix\Messaging\Jobs\SendQueuedMessage;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Messaging\Models\Suppression;
use Konventix\Messaging\Templates\TemplateRenderer;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * #748 (D-V1-16): the address an account lost hears about it when somebody
 * else changed it, from the console and from a token. Helper names are
 * prefixed `oldNotice` (.ai/rules/tests.md: Pest helpers are process-global).
 */
const OLD_NOTICE_TEMPLATE = 'identity.email-changed-old-address';

/** @return Collection<int, SendQueuedMessage> */
function oldNoticeMails(): Collection
{
    return Queue::pushed(SendQueuedMessage::class, fn (SendQueuedMessage $job): bool => $job->message->templateKey === OLD_NOTICE_TEMPLATE);
}

/** A brand with the account as its member; the console admin on `admin.oldnotice.test`. */
function oldNoticeWorld(string $email = 'old@oldnotice.test'): array
{
    $operator = Operator::factory()->create();
    $operator->forceFill(['admin_host' => 'admin.oldnotice.test'])->save();
    $brand = Brand::factory()->for($operator)->withDomain('sxlan.oldnotice.test')->create(['slug' => 'oldnotice', 'name' => 'SXLAN']);
    $user = User::factory()->create(['email' => $email]);
    BrandMembership::factory()->create(['user_id' => $user->getKey(), 'brand_id' => $brand->getKey()]);

    return [$operator, $brand, $user];
}

function oldNoticeAdmin(Operator $operator): User
{
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());
    $permissions = ['platform.access-admin', 'identity.view-users', 'identity.manage-users'];

    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create(['name' => 'Old notice admin', 'guard_name' => 'web', 'brand_id' => $operator->getKey()]);
    $role->givePermissionTo($permissions);
    $admin = User::factory()->create(['email' => 'console@oldnotice.test']);
    $admin->assignRole($role);
    $registrar->setPermissionsTeamId(null);

    return $admin;
}

/** The console form, as the operator sends it. */
function oldNoticeConsole(object $test, User $admin, User $user, string $email, bool $markVerified = false): void
{
    $test->actingAs($admin)
        ->put('http://admin.oldnotice.test/admin/users/'.$user->getKey(), [
            'name' => $user->name,
            'email' => $email,
            'locale' => '',
            'timezone' => '',
            'markVerified' => $markVerified,
        ])
        ->assertRedirect();
}

it('tells the old address, and only it, that the address changed, with the new one masked', function (bool $markVerified): void {
    [$operator, , $user] = oldNoticeWorld();
    $admin = oldNoticeAdmin($operator);
    Queue::fake();

    oldNoticeConsole($this, $admin, $user, 'brand.new@oldnotice.test', $markVerified);

    $mail = oldNoticeMails()->sole()->message;

    expect($mail->recipientEmail)->toBe('old@oldnotice.test')
        ->and($mail->recipientId)->toBe((string) $user->getKey())
        ->and($mail->topicKey)->toBeNull()
        ->and($mail->payload->toArray())->toBe(['brandName' => 'SXLAN', 'newEmailMasked' => 'br***@oldnotice.test'])
        ->and(json_encode($mail->payload))->not->toContain('brand.new')
        ->and($user->fresh()->email)->toBe('brand.new@oldnotice.test')
        ->and(MessageRecord::withoutBrandScope()->where('template_key', OLD_NOTICE_TEMPLATE)->where('recipient_email', 'brand.new@oldnotice.test')->count())->toBe(0);
})->with([[false], [true]]);

it('renders the notice in both languages without the full new address, the one who changed it or a link', function (string $locale, string $subject, string $needle): void {
    $message = new SendMessageData(
        messageId: (string) Str::ulid(),
        brandId: (string) Str::ulid(),
        recipientId: (string) Str::ulid(),
        recipientEmail: 'old@oldnotice.test',
        recipientLocale: $locale,
        templateKey: OLD_NOTICE_TEMPLATE,
        payload: new EmailChangedOldAddressMailData(brandName: 'SXLAN', newEmailMasked: 'br***@oldnotice.test'),
        channel: Channel::Mail->value,
    );

    $rendered = app(TemplateRenderer::class)->render($message);

    expect($rendered->subject)->toBe($subject)
        ->and($rendered->body)->toContain('SXLAN')->toContain('br***@oldnotice.test')->toContain($needle)
        ->not->toContain('href=');
})->with([
    ['de', 'Die E-Mail-Adresse deines Kontos wurde geändert', 'Falls du diese Änderung nicht erwartet hast'],
    ['en', 'The email address of your account was changed', 'If you did not expect this change'],
]);

it('sends one from a token as well', function (): void {
    [$operator, , $secret] = apiTokenFor(['identity.view-users', 'identity.manage-users']);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan', 'name' => 'SXLAN']);
    $user = User::factory()->create(['email' => 'old@oldnotice.test']);
    BrandMembership::factory()->create(['user_id' => $user->getKey(), 'brand_id' => $brand->getKey()]);
    Queue::fake();

    $this->putJson(apiUrl("users/{$user->getKey()}/email"), ['email' => 'token.new@oldnotice.test', 'markVerified' => true], apiHeaders($secret))->assertOk();

    expect(oldNoticeMails()->sole()->message->recipientEmail)->toBe('old@oldnotice.test')
        ->and(oldNoticeMails()->sole()->message->payload->toArray()['newEmailMasked'])->toBe('to***@oldnotice.test');
});

it('sends nothing when only the name changes, or the address differs by case only', function (): void {
    [$operator, , $user] = oldNoticeWorld();
    $admin = oldNoticeAdmin($operator);
    Queue::fake();

    oldNoticeConsole($this, $admin, $user, 'old@oldnotice.test');
    oldNoticeConsole($this, $admin, $user, 'OLD@oldnotice.test');

    expect(oldNoticeMails())->toHaveCount(0);
});

it('sends nothing to a placeholder address', function (): void {
    [$operator, , $user] = oldNoticeWorld('steam-76561198000000748@pending.invalid');
    $admin = oldNoticeAdmin($operator);
    Queue::fake();

    oldNoticeConsole($this, $admin, $user, 'real@oldnotice.test');

    expect(oldNoticeMails())->toHaveCount(0)
        ->and(MessageRecord::withoutBrandScope()->where('template_key', OLD_NOTICE_TEMPLATE)->count())->toBe(0);
});

it('sends nothing to an address already marked undeliverable', function (): void {
    [$operator, , $user] = oldNoticeWorld();
    $user->forceFill(['email_undeliverable_at' => now(), 'email_undeliverable_reason' => 'hard_bounce'])->save();
    $admin = oldNoticeAdmin($operator);
    Queue::fake();

    oldNoticeConsole($this, $admin, $user, 'fresh@oldnotice.test');

    expect(oldNoticeMails())->toHaveCount(0)->and($user->fresh()->email)->toBe('fresh@oldnotice.test');
});

it('sends nothing to a suppressed address and logs the refusal against the account', function (): void {
    [$operator, $brand, $user] = oldNoticeWorld();
    Suppression::query()->forceCreate([
        'brand_id' => $brand->getKey(), 'channel' => Channel::Mail, 'email' => 'old@oldnotice.test', 'reason_code' => 'hard_bounce', 'suppressed_at' => now(),
    ]);
    $admin = oldNoticeAdmin($operator);
    Queue::fake();

    oldNoticeConsole($this, $admin, $user, 'fresh@oldnotice.test');

    expect(oldNoticeMails())->toHaveCount(0)
        ->and(MessageRecord::withoutBrandScope()->where('template_key', OLD_NOTICE_TEMPLATE)->sole()->status->value)->toBe('suppressed');
});

it('sends nothing on a dry run, and the change is not kept', function (): void {
    [$operator, , $secret] = apiTokenFor(['identity.view-users', 'identity.manage-users']);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    $user = User::factory()->create(['email' => 'old@oldnotice.test']);
    BrandMembership::factory()->create(['user_id' => $user->getKey(), 'brand_id' => $brand->getKey()]);
    Queue::fake();

    $this->putJson(apiUrl("users/{$user->getKey()}/email").'?dryRun=true', ['email' => 'dry@oldnotice.test'], apiHeaders($secret))->assertOk();

    expect(oldNoticeMails())->toHaveCount(0)
        ->and(MessageRecord::withoutBrandScope()->count())->toBe(0)
        ->and($user->fresh()->email)->toBe('old@oldnotice.test');
});

it('leaves the change standing when the notice cannot be sent', function (): void {
    [$operator, , $user] = oldNoticeWorld();
    $admin = oldNoticeAdmin($operator);
    // Whatever goes wrong inside the send (here: a listener on the accepted message).
    Queue::fake();
    Event::listen(MessageQueued::class, fn () => throw new LogicException('transport down'));
    Log::spy();

    oldNoticeConsole($this, $admin, $user, 'kept@oldnotice.test', true);

    expect($user->fresh()->email)->toBe('kept@oldnotice.test');
    Log::shouldHaveReceived('error')->once();
});

it('keeps the old address out of reach of an erasure of the account: the log row is overwritten with the account\'s other rows', function (): void {
    [$operator, , $user] = oldNoticeWorld();
    $admin = oldNoticeAdmin($operator);

    oldNoticeConsole($this, $admin, $user, 'brand.new@oldnotice.test', true);
    expect(MessageRecord::withoutBrandScope()->where('recipient_email', 'old@oldnotice.test')->count())->toBe(1);

    (new MessagingGdprHandler)->delete(SubjectRef::forUser((string) $user->getKey()), DeletionMode::Erase);

    $record = MessageRecord::withoutBrandScope()->where('template_key', OLD_NOTICE_TEMPLATE)->sole();
    expect($record->recipient_email)->toBe('anonymized-'.$user->getKey().'@invalid')
        ->and($record->rendered_body)->toBeNull()
        ->and(MessageRecord::withoutBrandScope()->where('recipient_email', 'old@oldnotice.test')->count())->toBe(0);
});
