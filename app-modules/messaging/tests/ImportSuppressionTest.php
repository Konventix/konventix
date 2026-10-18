<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Konventix\Messaging\Actions\FlushHeldMessages;
use Konventix\Messaging\Channels\ChannelMap;
use Konventix\Messaging\Channels\MailChannel;
use Konventix\Messaging\Contracts\MessageChannel;
use Konventix\Messaging\Data\SendMessageData;
use Konventix\Messaging\Data\SendMessageRequest;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Enums\MessageStatus;
use Konventix\Messaging\Jobs\SendQueuedMessage;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Messaging\Sending\SendMessage;
use Konventix\Messaging\Templates\RenderedMessage;
use Konventix\Messaging\Topics\Topic;
use Konventix\Messaging\Topics\TopicRegistry;
use Konventix\Platform\Imports\ImportContext;
use Spatie\LaravelData\Data;

final class ImportSuppressionTestPayload extends Data
{
    public function __construct(public readonly string $name = 'Ada') {}
}

final class ImportSuppressionTestRecordingChannel implements MessageChannel
{
    /** @var list<string> */
    public static array $sent = [];

    public function send(SendMessageData $message, RenderedMessage $rendered): void
    {
        self::$sent[] = $message->messageId;
    }
}

function importSuppressionRequest(?string $topicKey = null): SendMessageRequest
{
    return new SendMessageRequest(
        recipientId: (string) Str::ulid(),
        recipientEmail: 'ada@example.test',
        recipientLocale: 'en',
        templateKey: 'test.welcome',
        payload: new ImportSuppressionTestPayload,
        topicKey: $topicKey,
    );
}

it('logs a message as suppressed_import and queues nothing inside an import', function (): void {
    $this->withBrand();
    Queue::fake();

    app(ImportContext::class)->run(fn () => app(SendMessage::class)->handle(importSuppressionRequest()));

    $message = MessageRecord::withoutBrandScope()->latest('id')->firstOrFail();

    expect($message->status)->toBe(MessageStatus::Suppressed)
        ->and($message->status_reason)->toBe('suppressed_import')
        ->and($message->hold_until)->toBeNull();
    Queue::assertNothingPushed();
});

it('suppresses every channel of a fan-out inside an import and never releases them later', function (): void {
    $this->withBrand();
    Queue::fake();
    ImportSuppressionTestRecordingChannel::$sent = [];

    app(TopicRegistry::class)->register(new Topic(
        key: 'test.import-topic',
        label: 'Import topic',
        defaultChannels: [Channel::Mail, Channel::InApp],
        suppressible: false,
    ));
    $map = new ChannelMap;
    $map->register(Channel::Mail, MailChannel::class);
    $map->register(Channel::InApp, ImportSuppressionTestRecordingChannel::class);
    app()->instance(ChannelMap::class, $map);

    $envelopes = app(ImportContext::class)->run(
        fn () => app(SendMessage::class)->handle(importSuppressionRequest('test.import-topic')),
    );

    $records = MessageRecord::withoutBrandScope()->get();

    expect($envelopes)->toBe([])
        ->and($records)->toHaveCount(2)
        ->and($records->pluck('channel')->map(fn ($c) => $c instanceof Channel ? $c->value : $c)->sort()->values()->all())->toBe(['in_app', 'mail'])
        ->and($records->every(fn (MessageRecord $r): bool => $r->status === MessageStatus::Suppressed && $r->status_reason === 'suppressed_import'))->toBeTrue()
        ->and(ImportSuppressionTestRecordingChannel::$sent)->toBe([]);

    app(FlushHeldMessages::class)->handle();

    Queue::assertNothingPushed();
    expect(MessageRecord::withoutBrandScope()->where('status', '!=', MessageStatus::Suppressed->value)->count())->toBe(0);
});

it('still sends the same message outside an import', function (): void {
    $this->withBrand();
    Queue::fake();

    app(SendMessage::class)->handle(importSuppressionRequest());

    Queue::assertPushed(SendQueuedMessage::class);
});
