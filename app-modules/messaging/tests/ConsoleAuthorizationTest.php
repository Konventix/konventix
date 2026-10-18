<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Queue;
use Konventix\Messaging\Actions\AddSuppression;
use Konventix\Messaging\Actions\LiftSuppression;
use Konventix\Messaging\Actions\ResendMessage;
use Konventix\Messaging\Actions\ResetTemplateOverride;
use Konventix\Messaging\Actions\SaveTemplateOverride;
use Konventix\Messaging\Actions\SendTestMail;
use Konventix\Messaging\Actions\UpdateBrandMailSettings;
use Konventix\Messaging\Data\MailSettingsData;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Enums\MessageStatus;
use Konventix\Messaging\Jobs\SendQueuedMessage;
use Konventix\Messaging\Models\BrandMailSettings;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Messaging\Models\Suppression;
use Konventix\Messaging\Models\TemplateOverride;
use Konventix\Messaging\Queries\MailSettingsQuery;
use Konventix\Messaging\Queries\MessageContentQuery;
use Konventix\Messaging\Queries\MessageLogQuery;
use Konventix\Messaging\Queries\MessageQuery;
use Konventix\Messaging\Queries\MessageToResendQuery;
use Konventix\Messaging\Queries\TemplateOverridesQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;

/**
 * ADR-0015 for the Messaging console (addendum §3, step 1 of 0.27.0): one
 * denial and one allow per Action, the Queries narrowed to the console scope,
 * and the capability carriers. The console behaviour itself stays pinned by
 * MailSettingsAdminTest, MessageLogAdminTest and TemplateAdminTest.
 *
 * Helper names are prefixed `messagingAuth`: Pest helpers are process-global
 * (.ai/rules/tests.md).
 */
function messagingAuthSettings(): MailSettingsData
{
    return new MailSettingsData(fromName: 'Crew', fromAddress: 'crew@example.test', replyTo: null, timezone: 'Europe/Berlin');
}

/** A brand of a second operator: outside every console scope of the instance's own operator. */
function messagingAuthForeignBrand(): Brand
{
    return Brand::factory()->for(Operator::factory()->create())->create();
}

// ---------------------------------------------------------------------------
// Denials: one per Action, audited and logged, nothing written
// ---------------------------------------------------------------------------

it('refuses UpdateBrandMailSettings without the capability, audited', function (): void {
    $brand = $this->withBrand();

    messagingAssertDenied(UpdateBrandMailSettings::class, (string) $brand->getKey(), messagingAuthSettings());

    expect(BrandMailSettings::withoutBrandScope()->count())->toBe(0);
});

it('refuses SendTestMail without the capability, audited', function (): void {
    $brand = $this->withBrand();
    Queue::fake();

    messagingAssertDenied(SendTestMail::class, $brand, 'operator@example.test');

    Queue::assertNothingPushed();
});

it('refuses ResendMessage without the capability, audited', function (): void {
    $brand = $this->withBrand();
    $record = messagingLogRow($brand, ['status' => MessageStatus::Failed, 'channel' => Channel::Mail]);
    Queue::fake();

    messagingAssertDenied(ResendMessage::class, $record, 'someone');

    expect(MessageRecord::withoutBrandScope()->where('resent_from_id', $record->getKey())->exists())->toBeFalse();
    Queue::assertNothingPushed();
});

it('refuses SaveTemplateOverride without the capability, audited', function (): void {
    $brand = $this->withBrand();

    messagingAssertDenied(SaveTemplateOverride::class, $brand, 'commerce.invoice-issued', 'de', 'Betreff {{ $invoiceNumber }}', '<p>{{ $recipientName }}</p>');

    expect(TemplateOverride::withoutBrandScope()->count())->toBe(0);
});

it('refuses ResetTemplateOverride without the capability, audited', function (): void {
    $brand = $this->withBrand();
    TemplateOverride::factory()->create(['brand_id' => $brand->getKey(), 'template_key' => 'commerce.invoice-issued', 'locale' => 'de', 'subject' => 'Custom']);

    messagingAssertDenied(ResetTemplateOverride::class, $brand, 'commerce.invoice-issued', 'de');

    expect(TemplateOverride::withoutBrandScope()->count())->toBe(1);
});

it('refuses AddSuppression without the capability, audited', function (): void {
    $brand = $this->withBrand();

    messagingAssertDenied(AddSuppression::class, (string) $brand->getKey(), Channel::Mail, 'bounce@example.test', null, 'hard_bounce');

    expect(Suppression::withoutBrandScope()->count())->toBe(0);
});

it('refuses LiftSuppression without the capability, audited', function (): void {
    $this->withBrand();
    $suppression = Suppression::factory()->create();

    messagingAssertDenied(LiftSuppression::class, $suppression);

    expect($suppression->refresh()->lifted_at)->toBeNull();
});

// ---------------------------------------------------------------------------
// Allows: the dispatcher inside a resolved console scope
// ---------------------------------------------------------------------------

it('lets a console person save mail settings and send a test mail for a brand inside their scope', function (): void {
    $operator = instanceOperator();
    $brand = Brand::factory()->for($operator)->create();
    $admin = messagingConsoleUser($operator, ['platform.access-admin', 'messaging.manage-sender-identity']);
    messagingConsoleSignIn($operator, $admin);
    Queue::fake();

    $dispatcher = app(ActionDispatcher::class);
    $dispatcher->dispatch(UpdateBrandMailSettings::class, (string) $brand->getKey(), messagingAuthSettings());
    $dispatcher->dispatch(SendTestMail::class, $brand, 'operator@example.test');

    expect(BrandMailSettings::withoutBrandScope()->where('brand_id', $brand->getKey())->value('from_address'))->toBe('crew@example.test');
    Queue::assertPushedOn('messaging', SendQueuedMessage::class);
});

it('refuses a brand outside the console scope: a model argument is a 404, a bare brand id is refused', function (): void {
    $operator = instanceOperator();
    $foreign = messagingAuthForeignBrand();
    $admin = messagingConsoleUser($operator, ['platform.access-admin', 'messaging.manage-sender-identity', 'messaging.manage-message-templates']);
    messagingConsoleSignIn($operator, $admin);
    Queue::fake();

    $dispatcher = app(ActionDispatcher::class);

    expect(fn () => $dispatcher->dispatch(SendTestMail::class, $foreign, 'operator@example.test'))->toThrow(ModelNotFoundException::class)
        ->and(fn () => $dispatcher->dispatch(SaveTemplateOverride::class, $foreign, 'commerce.invoice-issued', 'de', 'S {{ $invoiceNumber }}', '<p>{{ $recipientName }}</p>'))->toThrow(ModelNotFoundException::class)
        ->and(fn () => $dispatcher->dispatch(UpdateBrandMailSettings::class, (string) $foreign->getKey(), messagingAuthSettings()))->toThrow(AuthorizationDenied::class);

    expect(BrandMailSettings::withoutBrandScope()->count())->toBe(0)
        ->and(TemplateOverride::withoutBrandScope()->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('lets a console person save and reset a template override for a brand inside their scope', function (): void {
    $operator = instanceOperator();
    $brand = Brand::factory()->for($operator)->create();
    $admin = messagingConsoleUser($operator, ['platform.access-admin', 'messaging.manage-message-templates']);
    messagingConsoleSignIn($operator, $admin);

    $dispatcher = app(ActionDispatcher::class);
    $dispatcher->dispatch(SaveTemplateOverride::class, $brand, 'commerce.invoice-issued', 'de', 'Betreff {{ $invoiceNumber }}', '<p>{{ $recipientName }}</p>');

    expect(TemplateOverride::withoutBrandScope()->where('brand_id', $brand->getKey())->value('subject'))->toBe('Betreff {{ $invoiceNumber }}');

    $dispatcher->dispatch(ResetTemplateOverride::class, $brand, 'commerce.invoice-issued', 'de');

    expect(TemplateOverride::withoutBrandScope()->count())->toBe(0);
});

it('lets a console person resend a message of a brand inside their scope, and answers a foreign brand\'s message with a 404', function (): void {
    $operator = instanceOperator();
    $mine = Brand::factory()->for($operator)->create();
    $foreign = messagingAuthForeignBrand();
    $own = messagingLogRow($mine, ['status' => MessageStatus::Failed, 'template_key' => 'test.delivery-log', 'recipient_email' => 'erika@example.test', 'channel' => Channel::Mail]);
    $theirs = messagingLogRow($foreign, ['status' => MessageStatus::Failed, 'template_key' => 'test.delivery-log', 'recipient_email' => 'other@example.test', 'channel' => Channel::Mail]);
    $admin = messagingConsoleUser($operator, ['platform.access-admin', 'messaging.resend-message']);
    messagingConsoleSignIn($operator, $admin);
    Queue::fake();

    $dispatcher = app(ActionDispatcher::class);

    expect(fn () => $dispatcher->dispatch(ResendMessage::class, $theirs, (string) $admin->getKey()))->toThrow(ModelNotFoundException::class);
    expect(MessageRecord::withoutBrandScope()->where('resent_from_id', $theirs->getKey())->exists())->toBeFalse();

    $new = $dispatcher->dispatch(ResendMessage::class, $own, (string) $admin->getKey());

    expect($new->resent_from_id)->toBe($own->getKey());
    Queue::assertPushedOn('messaging', SendQueuedMessage::class);
});

it('lets a console person with ManageSuppressionList add and lift a suppression for a brand inside their scope', function (): void {
    $operator = instanceOperator();
    $brand = Brand::factory()->for($operator)->create();
    $admin = messagingConsoleUser($operator, ['platform.access-admin', 'messaging.manage-suppression-list']);
    messagingConsoleSignIn($operator, $admin);

    $dispatcher = app(ActionDispatcher::class);
    $suppression = $dispatcher->dispatch(AddSuppression::class, (string) $brand->getKey(), Channel::Mail, 'bounce@example.test', null, 'hard_bounce');

    expect($suppression->brand_id)->toBe((string) $brand->getKey())
        ->and($suppression->lifted_at)->toBeNull();

    $lifted = $dispatcher->dispatch(LiftSuppression::class, $suppression);

    expect($lifted->lifted_at)->not->toBeNull();

    $foreign = messagingAuthForeignBrand();

    expect(fn () => $dispatcher->dispatch(AddSuppression::class, (string) $foreign->getKey(), Channel::Mail, 'x@example.test', null, 'hard_bounce'))
        ->toThrow(AuthorizationDenied::class);
});

// ---------------------------------------------------------------------------
// Queries: narrowed to the console scope, capability first
// ---------------------------------------------------------------------------

it('narrows the message log Queries to the brands of the console scope', function (): void {
    $operator = instanceOperator();
    $mine = Brand::factory()->for($operator)->create();
    $foreign = messagingAuthForeignBrand();
    $own = messagingLogRow($mine, ['template_key' => 'scope.mine']);
    $theirs = messagingLogRow($foreign, ['template_key' => 'scope.foreign']);
    $admin = messagingConsoleUser($operator, ['platform.access-admin', 'messaging.view-message-log']);
    messagingConsoleSignIn($operator, $admin);

    $dispatcher = app(ActionDispatcher::class);

    expect($dispatcher->query(MessageLogQuery::class)->pluck('id')->all())->toBe([$own->getKey()])
        ->and($dispatcher->query(MessageQuery::class, $own->getKey())->exists())->toBeTrue()
        ->and($dispatcher->query(MessageQuery::class, $theirs->getKey())->exists())->toBeFalse()
        ->and($dispatcher->query(MessageQuery::class)->pluck('template_key')->all())->toBe(['scope.mine']);
});

it('reads nothing without a resolved console scope', function (): void {
    $operator = instanceOperator();
    $brand = Brand::factory()->for($operator)->create();
    messagingLogRow($brand);
    $admin = messagingConsoleUser($operator, ['platform.access-admin', 'messaging.view-message-log']);
    messagingConsoleSignIn($operator, $admin, resolveScope: false);

    expect(app(ActionDispatcher::class)->query(MessageLogQuery::class)->count())->toBe(0);
});

it('asks each Query for its own capability: viewing the log does not allow resending or reading content', function (): void {
    $operator = instanceOperator();
    $brand = Brand::factory()->for($operator)->create();
    $record = messagingLogRow($brand);
    $reader = messagingConsoleUser($operator, ['platform.access-admin', 'messaging.view-message-log']);
    messagingConsoleSignIn($operator, $reader);
    $dispatcher = app(ActionDispatcher::class);

    expect($dispatcher->canQuery(MessageLogQuery::class))->toBeTrue()
        ->and($dispatcher->canQuery(MessageContentQuery::class))->toBeFalse()
        ->and($dispatcher->canQuery(MessageToResendQuery::class))->toBeFalse()
        ->and(fn () => $dispatcher->query(MessageToResendQuery::class, $record->getKey()))->toThrow(AuthorizationDenied::class);

    $full = messagingConsoleUser($operator, ['platform.access-admin', 'messaging.view-message-log', 'messaging.view-message-content', 'messaging.resend-message']);
    messagingConsoleSignIn($operator, $full);
    $dispatcher = app(ActionDispatcher::class);

    expect($dispatcher->canQuery(MessageContentQuery::class))->toBeTrue()
        ->and($dispatcher->query(MessageToResendQuery::class, $record->getKey())->exists())->toBeTrue();
});

it('narrows the mail-settings and template-override Queries to the console scope and refuses a person without the capability', function (): void {
    $operator = instanceOperator();
    $mine = Brand::factory()->for($operator)->create();
    $foreign = messagingAuthForeignBrand();
    BrandMailSettings::factory()->create(['brand_id' => $mine->getKey()]);
    BrandMailSettings::factory()->create(['brand_id' => $foreign->getKey()]);
    TemplateOverride::factory()->create(['brand_id' => $mine->getKey(), 'template_key' => 'commerce.invoice-issued', 'locale' => 'de', 'subject' => 'Mine']);
    TemplateOverride::factory()->create(['brand_id' => $foreign->getKey(), 'template_key' => 'commerce.invoice-issued', 'locale' => 'de', 'subject' => 'Theirs']);
    $admin = messagingConsoleUser($operator, ['platform.access-admin', 'messaging.manage-sender-identity', 'messaging.manage-message-templates']);
    messagingConsoleSignIn($operator, $admin);
    $dispatcher = app(ActionDispatcher::class);

    expect($dispatcher->query(MailSettingsQuery::class)->pluck('brand_id')->all())->toBe([(string) $mine->getKey()])
        ->and($dispatcher->query(TemplateOverridesQuery::class)->pluck('subject')->all())->toBe(['Mine']);

    $nobody = messagingConsoleUser($operator, ['platform.access-admin']);
    messagingConsoleSignIn($operator, $nobody);
    $dispatcher = app(ActionDispatcher::class);

    expect(fn () => $dispatcher->query(MailSettingsQuery::class))->toThrow(AuthorizationDenied::class)
        ->and(fn () => $dispatcher->query(TemplateOverridesQuery::class))->toThrow(AuthorizationDenied::class)
        ->and(fn () => $dispatcher->query(MessageLogQuery::class))->toThrow(AuthorizationDenied::class);
});
