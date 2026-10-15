<?php

declare(strict_types=1);

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Support\Str;
use Konventix\Messaging\Channels\InAppChannel;
use Konventix\Messaging\Data\SendMessageData;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Models\InboxNotification;
use Konventix\Messaging\Templates\RenderedMessage;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Realtime\BrandBroadcasting;
use Psr\Http\Message\RequestInterface;
use Spatie\LaravelData\Data;

/**
 * #477: the bell push must be signed with the brand of the envelope, whatever
 * the ambient brand context of the worker is (console, CLI and scheduler
 * dispatches carry no brand; a long-lived worker keeps the previous job's).
 */
final class InAppBellPushBrandPayload extends Data
{
    public function __construct(public readonly string $name = 'Erika') {}
}

/**
 * Production's boot config: no app id (REVERB_APP_ID is empty on every
 * instance), a path prefix, and a Guzzle handler that records the publish
 * requests instead of sending them.
 *
 * @param  list<array{request: RequestInterface}>  $history
 */
function bellPushBootConfig(array &$history): void
{
    $stack = HandlerStack::create(new MockHandler(array_fill(0, 10, new Response(200, [], '{}'))));
    $stack->push(Middleware::history($history));

    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => 'boot-key',
        'broadcasting.connections.reverb.secret' => 'boot-secret',
        'broadcasting.connections.reverb.app_id' => '',
        'broadcasting.connections.reverb.options.host' => 'reverb.test',
        'broadcasting.connections.reverb.options.port' => 8080,
        'broadcasting.connections.reverb.options.scheme' => 'http',
        'broadcasting.connections.reverb.options.useTLS' => false,
        'broadcasting.connections.reverb.options.path' => '/ws/',
        'broadcasting.connections.reverb.client_options' => ['handler' => $stack, 'connect_timeout' => 1, 'timeout' => 1],
    ]);

    app(BroadcastManager::class)->purge('reverb');
}

function bellPushEnvelope(string $brandId): SendMessageData
{
    return new SendMessageData(
        messageId: (string) Str::ulid(),
        brandId: $brandId,
        recipientId: (string) Str::ulid(),
        recipientEmail: 'erika@example.test',
        recipientLocale: 'en',
        templateKey: 'test.inbox',
        payload: new InAppBellPushBrandPayload,
        channel: Channel::InApp->value,
        topicKey: 'test.inbox-topic',
    );
}

/**
 * @param  list<array{request: RequestInterface}>  $history
 */
function bellPushPaths(array $history): array
{
    return array_map(static fn (array $entry): string => $entry['request']->getUri()->getPath(), $history);
}

it('signs the bell push with the envelope brand when no brand is ambient', function (): void {
    $history = [];
    $brand = Brand::factory()->create();
    bellPushBootConfig($history);

    app(InAppChannel::class)->send(bellPushEnvelope($brand->getKey()), new RenderedMessage('Hi', 'Body', 'en'));

    expect(bellPushPaths($history))->toBe(["/ws/apps/{$brand->getKey()}/events"]);
});

it('signs the bell push with the envelope brand when another brand is ambient', function (): void {
    $history = [];
    $ambient = Brand::factory()->create();
    $envelope = Brand::factory()->create();
    bellPushBootConfig($history);
    app(BrandBroadcasting::class)->useBrand($ambient);

    app(InAppChannel::class)->send(bellPushEnvelope($envelope->getKey()), new RenderedMessage('Hi', 'Body', 'en'));

    expect(bellPushPaths($history))->toBe(["/ws/apps/{$envelope->getKey()}/events"]);
});

it('signs the bell push with the brand app when the brand is ambient', function (): void {
    $history = [];
    $brand = Brand::factory()->create();
    bellPushBootConfig($history);
    app(BrandBroadcasting::class)->useBrand($brand);

    app(InAppChannel::class)->send(bellPushEnvelope($brand->getKey()), new RenderedMessage('Hi', 'Body', 'en'));

    expect(bellPushPaths($history))->toBe(["/ws/apps/{$brand->getKey()}/events"]);
});

it('puts the ambient brand\'s signing back once the bell push is out', function (): void {
    $history = [];
    $ambient = Brand::factory()->create();
    $envelope = Brand::factory()->create();
    bellPushBootConfig($history);
    app(BrandBroadcasting::class)->useBrand($ambient);

    app(InAppChannel::class)->send(bellPushEnvelope($envelope->getKey()), new RenderedMessage('Hi', 'Body', 'en'));
    app(BroadcastManager::class)->driver('reverb')->broadcast(['private-probe'], 'probe', []);

    expect(bellPushPaths($history))->toBe([
        "/ws/apps/{$envelope->getKey()}/events",
        "/ws/apps/{$ambient->getKey()}/events",
    ])->and(config('broadcasting.connections.reverb.app_id'))->toBe($ambient->getKey());
});

it('stores the notification but never signs with another brand when the envelope brand has no Reverb app', function (): void {
    $history = [];
    $ambient = Brand::factory()->create();
    $envelope = Brand::factory()->create();
    $envelope->forceFill(['reverb_app_key' => null, 'reverb_app_secret' => null])->save();
    bellPushBootConfig($history);
    app(BrandBroadcasting::class)->useBrand($ambient);
    $message = bellPushEnvelope($envelope->getKey());

    app(InAppChannel::class)->send($message, new RenderedMessage('Hi', 'Body', 'en'));

    expect($history)->toBe([])
        ->and(InboxNotification::withoutBrandScope()->where('message_id', $message->messageId)->exists())->toBeTrue();
});
