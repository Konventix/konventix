<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Data\AnnouncementData;
use Konventix\Messaging\Data\SendMessageData;
use Konventix\Messaging\Data\SendMessageRequest;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Messaging\Models\TemplateOverride;
use Konventix\Messaging\Sending\SendMessage;
use Konventix\Messaging\Templates\MessageTemplate;
use Konventix\Messaging\Templates\TemplateRegistry;
use Konventix\Messaging\Templates\TemplateRenderer;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;

/**
 * ADR-0068 §5: a mail for a person who never chose a locale renders in
 * the brand's, resolved at send time — not the config default the read
 * model used to carry.
 */
function sendMessageLocaleGermanBrand(): Brand
{
    $operator = Operator::factory()->create(['locale' => 'en']);

    return Brand::factory()->create(['operator_id' => $operator->id, 'locale' => 'de']);
}

it('renders in the brand locale for a recipient with no locale of their own', function (): void {
    Queue::fake();
    $brand = $this->withBrand(sendMessageLocaleGermanBrand());
    $user = User::factory()->create(['locale' => null]);

    app(SendMessage::class)->handle(new SendMessageRequest(
        recipientId: $user->id,
        templateKey: 'messaging.announcement',
        payload: new AnnouncementData(title: 'Hallo'),
        recipientEmail: $user->email,
        recipientLocale: null,
        brandId: $brand->id,
    ));

    expect(MessageRecord::query()->latest()->first()?->recipient_locale)->toBe('de');
});

it('keeps the locale the person chose over the brand locale', function (): void {
    Queue::fake();
    $brand = $this->withBrand(sendMessageLocaleGermanBrand());
    $user = User::factory()->create(['locale' => 'en']);

    app(SendMessage::class)->handle(new SendMessageRequest(
        recipientId: $user->id,
        templateKey: 'messaging.announcement',
        payload: new AnnouncementData(title: 'Hello'),
        recipientEmail: $user->email,
        brandId: $brand->id,
    ));

    expect(MessageRecord::query()->latest()->first()?->recipient_locale)->toBe('en');
});

it('renders an address-only send in the brand locale', function (): void {
    Queue::fake();
    $brand = $this->withBrand(sendMessageLocaleGermanBrand());

    app(SendMessage::class)->handle(new SendMessageRequest(
        recipientId: null,
        templateKey: 'messaging.announcement',
        payload: new AnnouncementData(title: 'Hallo'),
        recipientEmail: 'billing@example.test',
    ));

    expect(MessageRecord::query()->latest()->first()?->recipient_locale)->toBe('de');
});

/**
 * #338: `TemplateRenderer` renders both `Blade::render()` calls inside
 * `Locales::within($locale, …)`, so a template body's own `__()` call speaks
 * the *envelope's* locale — never whatever the worker's ambient locale
 * happens to be, which is leftover state from an unrelated job, not this
 * recipient's.
 */
it('renders __() inside a template in the envelope\'s locale, whatever the worker\'s locale is', function (): void {
    app(TemplateRegistry::class)->register(new MessageTemplate(
        key: 'send-message-locale.hello-key',
        subjects: ['en' => 'Hi', 'de' => 'Hi'],
        bodies: ['en' => '{{ __(\'Hello\') }}', 'de' => '{{ __(\'Hello\') }}'],
        defaultLocale: 'en',
    ));
    app('translator')->addLines(['*.Hello' => 'Hallo'], 'de');
    app()->setLocale('en');

    $rendered = app(TemplateRenderer::class)->render(new SendMessageData(
        messageId: (string) Str::ulid(),
        brandId: (string) Str::ulid(),
        recipientId: null,
        recipientEmail: 'ada@example.test',
        recipientLocale: 'de',
        templateKey: 'send-message-locale.hello-key',
        payload: new AnnouncementData(title: 'unused'),
        channel: Channel::Mail->value,
    ));

    expect($rendered->body)->toBe('Hallo')
        ->and(app()->getLocale())->toBe('en');
});

/**
 * #691: an override stored before the guard learned a rule must not run at
 * send time. The default template is used, an error is logged without the
 * template text, and the mail still renders.
 */
it('renders the default instead of a stored override that fails the guard, and logs an error', function (): void {
    Log::spy();
    $brand = Brand::factory()->create();
    app(TemplateRegistry::class)->register(new MessageTemplate(
        key: 'send-message-locale.guarded',
        subjects: ['en' => 'Default subject'],
        bodies: ['en' => '<p>Default body</p>'],
        defaultLocale: 'en',
    ));
    $override = new TemplateOverride;
    $override->forceFill([
        'brand_id' => $brand->getKey(),
        'template_key' => 'send-message-locale.guarded',
        'locale' => 'en',
        'subject' => 'Override subject',
        'body' => '<x-probe-marker :value="1" />',
    ])->save();

    $rendered = app(TemplateRenderer::class)->render(new SendMessageData(
        messageId: (string) Str::ulid(),
        brandId: $brand->getKey(),
        recipientId: null,
        recipientEmail: 'ada@example.test',
        recipientLocale: 'en',
        templateKey: 'send-message-locale.guarded',
        payload: new AnnouncementData(title: 'unused'),
        channel: Channel::Mail->value,
    ));

    expect($rendered->subject)->toBe('Default subject')
        ->and($rendered->body)->toBe('<p>Default body</p>');

    Log::shouldHaveReceived('error')->once()->withArgs(
        fn (string $message, array $context): bool => ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'probe-marker')
            && ! str_contains($message, 'probe-marker')
            && $context['override_id'] === $override->getKey(),
    );
});

it('still renders a stored override that passes the guard', function (): void {
    $brand = Brand::factory()->create();
    app(TemplateRegistry::class)->register(new MessageTemplate(
        key: 'send-message-locale.allowed',
        subjects: ['en' => 'Default subject'],
        bodies: ['en' => '<p>Default body</p>'],
        defaultLocale: 'en',
    ));
    $override = new TemplateOverride;
    $override->forceFill([
        'brand_id' => $brand->getKey(),
        'template_key' => 'send-message-locale.allowed',
        'locale' => 'en',
        'subject' => 'Override subject',
        'body' => '<p>{{ $title }}</p>',
    ])->save();

    $rendered = app(TemplateRenderer::class)->render(new SendMessageData(
        messageId: (string) Str::ulid(),
        brandId: $brand->getKey(),
        recipientId: null,
        recipientEmail: 'ada@example.test',
        recipientLocale: 'en',
        templateKey: 'send-message-locale.allowed',
        payload: new AnnouncementData(title: 'Marker title'),
        channel: Channel::Mail->value,
    ));

    expect($rendered->subject)->toBe('Override subject')
        ->and($rendered->body)->toBe('<p>Marker title</p>');
});
