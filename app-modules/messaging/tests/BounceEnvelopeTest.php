<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Konventix\Identity\Events\UserRegistered;
use Konventix\Messaging\Actions\FlushHeldMessages;
use Konventix\Messaging\Actions\ResendMessage;
use Konventix\Messaging\Bounces\VerpToken;
use Konventix\Messaging\Channels\MailChannel;
use Konventix\Messaging\Data\ArrayPayloadData;
use Konventix\Messaging\Data\SendMessageData;
use Konventix\Messaging\Data\SendMessageRequest;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Jobs\SendQueuedMessage;
use Konventix\Messaging\Models\BrandMailSettings;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Messaging\Sending\SendMessage;
use Konventix\Messaging\Templates\MessageTemplate;
use Konventix\Messaging\Templates\RenderedMessage;
use Konventix\Messaging\Templates\TemplateRegistry;
use Konventix\Messaging\Topics\Topic;
use Konventix\Messaging\Topics\TopicRegistry;
use Konventix\Platform\Models\Brand;
use Spatie\LaravelData\Data;
use Symfony\Component\Mailer\SentMessage;

/**
 * #562 §7.1: Message-ID always ours (D3), the envelope sender the bounce
 * mailbox's (D2) — VERP or plain — only when a complete mailbox applies.
 * Read from the `array` transport. `bounceEnvelope*` helpers are scoped to
 * this file.
 */
function bounceEnvelopeSend(Brand $brand, ?string $messageId = null): string
{
    $messageId ??= (string) Str::ulid();

    app(MailChannel::class)->send(
        new SendMessageData(
            messageId: $messageId,
            brandId: (string) $brand->getKey(),
            recipientId: null,
            recipientEmail: 'erika@example.test',
            recipientLocale: 'en',
            templateKey: 'test.bounce-envelope',
            payload: new ArrayPayloadData([]),
            channel: Channel::Mail->value,
        ),
        new RenderedMessage('Hello', '<p>Hello</p>', 'en'),
    );

    return $messageId;
}

function bounceEnvelopeLast(?string $mailer = null): SentMessage
{
    /** @var SentMessage $sent */
    $sent = collect(Mail::mailer($mailer)->getSymfonyTransport()->messages())->last();

    return $sent;
}

it('gives every mail our signed Message-ID and leaves the envelope alone without a mailbox', function (): void {
    config(['mail.from.address' => 'hello@konventix.example']);
    $brand = Brand::factory()->create();

    $messageId = bounceEnvelopeSend($brand);
    $sent = bounceEnvelopeLast();
    $headerId = trim($sent->getOriginalMessage()->getHeaders()->get('Message-ID')->getBodyAsString(), '<>');

    expect($headerId)->toBe(app(VerpToken::class)->messageIdHeader($messageId, 'hello@konventix.example'))
        ->and(app(VerpToken::class)->verify(explode('@', $headerId)[0]))->toBe($messageId)
        ->and($sent->getEnvelope()->getSender()->getAddress())->toBe('hello@konventix.example');
});

it('sets the VERP envelope sender for the operator mailbox and keeps From and Reply-To', function (): void {
    config(['mail.from.address' => 'hello@konventix.example']);
    messagingConfigureOperatorMailbox();
    $brand = Brand::factory()->create();

    $messageId = bounceEnvelopeSend($brand);
    $sent = bounceEnvelopeLast();
    $email = $sent->getOriginalMessage();

    expect($sent->getEnvelope()->getSender()->getAddress())->toBe(app(VerpToken::class)->verpAddress('bounces@mail.konventix.example', $messageId))
        ->and($email->getFrom()[0]->getAddress())->toBe('hello@konventix.example')
        ->and($email->getHeaders()->has('Sender'))->toBeFalse();
});

it('uses the plain bounce address with VERP off', function (): void {
    messagingConfigureOperatorMailbox(['verp' => false]);

    bounceEnvelopeSend(Brand::factory()->create());

    expect(bounceEnvelopeLast()->getEnvelope()->getSender()->getAddress())->toBe('bounces@mail.konventix.example');
});

it('keeps From as the envelope sender for an incomplete operator mailbox', function (): void {
    config(['mail.from.address' => 'hello@konventix.example']);
    messagingConfigureOperatorMailbox(['imap.password' => '']);

    bounceEnvelopeSend(Brand::factory()->create());

    expect(bounceEnvelopeLast()->getEnvelope()->getSender()->getAddress())->toBe('hello@konventix.example');
});

it('sends a brand with its own SMTP and no bounce mailbox exactly as before, even when the operator has one', function (): void {
    messagingConfigureOperatorMailbox();
    $brand = Brand::factory()->create();
    BrandMailSettings::factory()->create([
        'brand_id' => $brand->getKey(),
        'from_address' => 'crew@brand.example',
        'transport' => ['transport' => 'array'],
    ]);

    bounceEnvelopeSend($brand);
    $sent = bounceEnvelopeLast('messaging-brand-'.$brand->getKey());

    expect($sent->getEnvelope()->getSender()->getAddress())->toBe('crew@brand.example')
        ->and(trim($sent->getOriginalMessage()->getHeaders()->get('Message-ID')->getBodyAsString(), '<>'))->toEndWith('@brand.example');
});

it('uses a brand\'s own bounce mailbox with its own transport', function (): void {
    $brand = Brand::factory()->create();
    BrandMailSettings::factory()->create([
        'brand_id' => $brand->getKey(),
        'from_address' => 'crew@brand.example',
        'transport' => ['transport' => 'array'],
        'bounce' => messagingBrandBounce(),
    ]);

    $messageId = bounceEnvelopeSend($brand);

    expect(bounceEnvelopeLast('messaging-brand-'.$brand->getKey())->getEnvelope()->getSender()->getAddress())
        ->toBe(app(VerpToken::class)->verpAddress('bounces@brand.example', $messageId));
});

it('gives each delivery its own token', function (): void {
    messagingConfigureOperatorMailbox();
    $brand = Brand::factory()->create();

    $first = bounceEnvelopeSend($brand);
    $firstSender = bounceEnvelopeLast()->getEnvelope()->getSender()->getAddress();
    $second = bounceEnvelopeSend($brand);
    $secondSender = bounceEnvelopeLast()->getEnvelope()->getSender()->getAddress();

    expect($firstSender)->not->toBe($secondSender)
        ->and(app(VerpToken::class)->verify(Str::between($secondSender, '+', '@')))->toBe($second)
        ->and(app(VerpToken::class)->verify(Str::between($firstSender, '+', '@')))->toBe($first);
});

it('keeps From and Reply-To when the Return-Path is set', function (): void {
    config(['mail.from.address' => 'hello@konventix.example']);
    messagingConfigureOperatorMailbox();

    bounceEnvelopeSend(Brand::factory()->create());
    $email = bounceEnvelopeLast()->getOriginalMessage();

    expect($email->getFrom()[0]->getAddress())->toBe('hello@konventix.example')
        ->and($email->getReplyTo())->not->toBeEmpty()
        ->and($email->getReplyTo()[0]->getAddress())->not->toContain('bounces')
        ->and($email->getHeaders()->get('Return-Path')->getBodyAsString())->toContain('bounces+');
});

/**
 * Registers a digestable test template and a recipient, as the digest tests do.
 */
function bounceEnvelopeRecipient(): string
{
    app(TemplateRegistry::class)->register(new MessageTemplate(
        key: 'test.bounce-digest',
        subjects: ['en' => 'About {{ $name }}'],
        bodies: ['en' => 'B {{ $name }}'],
    ));
    app(TopicRegistry::class)->register(new Topic(
        key: 'test.bounce-digest-topic',
        label: 'Bounce digest topic',
        defaultChannels: [Channel::Mail],
        digestable: true,
    ));

    $userId = (string) Str::ulid();
    event(new UserRegistered(
        userId: $userId,
        brandId: (string) Str::ulid(),
        email: 'erika@example.test',
        displayName: 'Erika',
        username: 'erika',
        locale: 'en',
        registeredAt: now()->toIso8601String(),
    ));

    return $userId;
}

function bounceEnvelopeRequest(string $userId, string $name, bool $urgent = false): SendMessageRequest
{
    return new SendMessageRequest(
        recipientId: $userId,
        templateKey: 'test.bounce-digest',
        payload: new BounceEnvelopePayload($name),
        topicKey: 'test.bounce-digest-topic',
        urgent: $urgent,
    );
}

final class BounceEnvelopePayload extends Data
{
    public function __construct(public readonly string $name) {}
}

it('gives a digest mail the token of its own delivery row', function (): void {
    messagingConfigureOperatorMailbox(); // forgets scoped instances, so the brand is set after it
    $this->withBrand();
    $this->travelTo(Carbon::parse('2026-08-17 12:00:00', 'UTC'));
    $userId = bounceEnvelopeRecipient();

    app(SendMessage::class)->handle(bounceEnvelopeRequest($userId, 'One'));
    app(SendMessage::class)->handle(bounceEnvelopeRequest($userId, 'Two'));
    $this->travelTo(Carbon::parse('2026-08-17 12:31:00', 'UTC'));
    app(FlushHeldMessages::class)->handle();

    $digest = MessageRecord::withoutBrandScope()->where('template_key', 'messaging.digest')->sole();
    $sender = bounceEnvelopeLast()->getEnvelope()->getSender()->getAddress();

    expect(app(VerpToken::class)->verify(Str::between($sender, '+', '@')))->toBe($digest->id);
});

it('gives a resent mail the token of the new delivery row, not the original', function (): void {
    messagingConfigureOperatorMailbox(); // forgets scoped instances, so the brand is set after it
    $this->withBrand();
    $userId = bounceEnvelopeRecipient();

    $original = app(SendMessage::class)->handle(bounceEnvelopeRequest($userId, 'One', urgent: true))[0]->messageId;
    $originalSender = bounceEnvelopeLast()->getEnvelope()->getSender()->getAddress();

    // The queue is faked and the pushed job run by hand: a serialised
    // ArrayPayloadData loses its array (Spatie's __sleep keeps public
    // properties only), so the sync queue cannot carry a resend.
    Queue::fake();
    $new = app(ResendMessage::class)->handle(MessageRecord::withoutBrandScope()->findOrFail($original), (string) Str::ulid());
    Queue::assertPushed(SendQueuedMessage::class, function (SendQueuedMessage $job) use ($new): bool {
        app()->call([$job, 'handle']);

        return $job->message->messageId === $new->id;
    });
    $newSender = bounceEnvelopeLast()->getEnvelope()->getSender()->getAddress();

    expect($new->id)->not->toBe($original)
        ->and(app(VerpToken::class)->verify(Str::between($originalSender, '+', '@')))->toBe($original)
        ->and(app(VerpToken::class)->verify(Str::between($newSender, '+', '@')))->toBe($new->id);
});
