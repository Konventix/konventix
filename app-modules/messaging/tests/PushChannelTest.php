<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Identity\Events\UserRegistered;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Channels\PushDeliveryReport;
use Konventix\Messaging\Contracts\PushSender;
use Konventix\Messaging\Data\PushMessageData;
use Konventix\Messaging\Data\SendMessageRequest;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Enums\MessageStatus;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Messaging\Models\PushSubscription;
use Konventix\Messaging\Sending\SendMessage;
use Konventix\Messaging\Templates\MessageTemplate;
use Konventix\Messaging\Templates\TemplateRegistry;
use Konventix\Messaging\Topics\Topic;
use Konventix\Messaging\Topics\TopicRegistry;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Spatie\LaravelData\Data;

/**
 * The web-push channel (ADR-0041 point 7, D-MSG-02): typed payload out,
 * one send per subscribed device, gone endpoints pruned, no devices no
 * failure.
 */
final class PushChannelTestPayload extends Data
{
    public function __construct(
        public readonly string $name = 'Erika',
        public readonly ?string $url = null,
    ) {}
}

final class PushChannelTestFakeSender implements PushSender
{
    /** @var list<array{endpoint: string, message: PushMessageData}> */
    public array $sent = [];

    /** @var array<string, PushDeliveryReport> keyed by endpoint */
    public array $reports = [];

    public function send(PushSubscription $subscription, PushMessageData $message): PushDeliveryReport
    {
        $this->sent[] = ['endpoint' => $subscription->endpoint, 'message' => $message];

        return $this->reports[$subscription->endpoint]
            ?? new PushDeliveryReport(success: true, expired: false);
    }
}

function pushChannelSetup(): array
{
    app(TemplateRegistry::class)->register(new MessageTemplate(
        key: 'test.push',
        subjects: ['en' => 'Ping {{ $name }}'],
        bodies: ['en' => '<p>Push body for {{ $name }}</p>'],
    ));

    app(TopicRegistry::class)->register(new Topic(
        key: 'test.push-topic',
        label: 'Push test topic',
        defaultChannels: [Channel::Push],
    ));

    $sender = new PushChannelTestFakeSender;
    app()->instance(PushSender::class, $sender);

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

    return [$userId, $sender];
}

function pushChannelSend(string $userId, ?string $url = null): void
{
    app(SendMessage::class)->handle(new SendMessageRequest(
        recipientId: $userId,
        templateKey: 'test.push',
        payload: new PushChannelTestPayload(url: $url),
        topicKey: 'test.push-topic',
    ));
}

it('delivers the typed payload to every subscribed device', function (): void {
    $this->withBrand();
    [$userId, $sender] = pushChannelSetup();

    PushSubscription::factory()->count(2)->create(['recipient_id' => $userId]);

    pushChannelSend($userId, url: 'https://example.test/target');

    expect($sender->sent)->toHaveCount(2);

    $message = $sender->sent[0]['message'];
    expect($message->title)->toBe('Ping Erika')
        ->and($message->body)->toBe('Push body for Erika')
        ->and($message->url)->toBe('https://example.test/target')
        ->and($message->tag)->toBe('test.push-topic')
        ->and(MessageRecord::withoutBrandScope()->sole()->status)->toBe(MessageStatus::Sent);
});

it('cuts a long body to 240 characters for the push payload', function (): void {
    // A web push payload is capped near 4 KB, and a full-text announcement
    // renders its whole body. 300 × "x" plus the template's own words, cut
    // by Str::limit to 240 characters and its "..." marker = 243.
    $this->withBrand();
    [$userId, $sender] = pushChannelSetup();

    PushSubscription::factory()->create(['recipient_id' => $userId]);

    app(SendMessage::class)->handle(new SendMessageRequest(
        recipientId: $userId,
        templateKey: 'test.push',
        payload: new PushChannelTestPayload(name: str_repeat('x', 300)),
        topicKey: 'test.push-topic',
    ));

    $body = $sender->sent[0]['message']->body;
    expect(mb_strlen($body))->toBe(243)
        ->and($body)->toStartWith('Push body for xxx')
        ->and($body)->toEndWith('...');
});

it('prunes a subscription the push service reports gone', function (): void {
    $this->withBrand();
    [$userId, $sender] = pushChannelSetup();

    $kept = PushSubscription::factory()->create(['recipient_id' => $userId]);
    $gone = PushSubscription::factory()->create(['recipient_id' => $userId]);
    $sender->reports[$gone->endpoint] = new PushDeliveryReport(success: false, expired: true);

    pushChannelSend($userId);

    expect(PushSubscription::query()->pluck('id')->all())->toBe([$kept->id])
        ->and(MessageRecord::withoutBrandScope()->sole()->status)->toBe(MessageStatus::Sent);
});

it('treats a recipient with no devices as a no-op, not a failure', function (): void {
    $this->withBrand();
    [$userId, $sender] = pushChannelSetup();

    pushChannelSend($userId);

    expect($sender->sent)->toBe([])
        ->and(MessageRecord::withoutBrandScope()->sole()->status)->toBe(MessageStatus::Sent);
});

it('fails the send when every endpoint refuses', function (): void {
    $this->withBrand();
    [$userId, $sender] = pushChannelSetup();

    $subscription = PushSubscription::factory()->create(['recipient_id' => $userId]);
    $sender->reports[$subscription->endpoint] = new PushDeliveryReport(
        success: false,
        expired: false,
        reason: 'internal error at the push service',
    );

    expect(fn () => pushChannelSend($userId))->toThrow(RuntimeException::class);

    // The endpoint stays: a transient refusal is not a gone device.
    expect(PushSubscription::query()->count())->toBe(1);
});

it('stores a device subscription once per endpoint, refreshing keys', function (): void {
    $this->withBrand();
    $user = User::factory()->create();

    $payload = [
        'endpoint' => 'https://push.example.test/send/abc123',
        'p256dh' => base64_encode(random_bytes(65)),
        'auth' => base64_encode(random_bytes(16)),
    ];

    $this->actingAs($user)->postJson('/push-subscriptions', $payload)->assertCreated();

    $updated = [...$payload, 'p256dh' => base64_encode(random_bytes(65))];
    $this->actingAs($user)->postJson('/push-subscriptions', $updated)->assertCreated();

    $rows = PushSubscription::query()->where('recipient_id', (string) $user->getKey())->get();
    expect($rows)->toHaveCount(1)
        ->and($rows[0]->p256dh)->toBe($updated['p256dh']);
});

it('removes a device subscription by endpoint', function (): void {
    $this->withBrand();
    $user = User::factory()->create();

    $subscription = PushSubscription::factory()->create([
        'recipient_id' => (string) $user->getKey(),
    ]);
    // Another user's row with a different endpoint is untouched.
    $foreign = PushSubscription::factory()->create();

    $this->actingAs($user)
        ->deleteJson('/push-subscriptions', ['endpoint' => $subscription->endpoint])
        ->assertOk();

    expect(PushSubscription::query()->pluck('id')->all())->toBe([$foreign->id]);
});

it('requires authentication for subscription management', function (): void {
    $this->withBrand();

    $this->postJson('/push-subscriptions', [])->assertUnauthorized();
});

/**
 * #485: one browser holds one endpoint per origin. A person signed in on the
 * brand site and the admin console got every push twice.
 */
it('records the host, brand and browser a subscription was made on', function (): void {
    $brand = Brand::factory()->withDomain('brand-a.push.test')->create();
    $this->withBrand($brand);
    $operator = Operator::factory()->create();
    $operator->forceFill(['admin_host' => 'admin.push.test'])->save();
    $user = User::factory()->create();
    $agent = 'Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0';

    foreach (['brand-a.push.test' => 'brand', 'admin.push.test' => 'admin'] as $host => $endpoint) {
        $this->actingAs($user)
            ->withHeader('User-Agent', $agent)
            ->postJson("http://{$host}/push-subscriptions", [
                'endpoint' => "https://push.example.test/send/{$endpoint}",
                'p256dh' => base64_encode(random_bytes(65)),
                'auth' => base64_encode(random_bytes(16)),
            ])
            ->assertCreated();
    }

    $rows = PushSubscription::query()->get()->keyBy('host');

    expect($rows['brand-a.push.test']->brand_id)->toBe($brand->id)
        ->and($rows['admin.push.test']->brand_id)->toBeNull()
        ->and($rows['brand-a.push.test']->device_key)->toBe(hash('sha256', $agent))
        ->and($rows['admin.push.test']->device_key)->toBe(hash('sha256', $agent));
});

/**
 * Laptop: brand site + console in one browser. Phone: console only.
 *
 * @return array{0: string, 1: PushChannelTestFakeSender, 2: Brand}
 */
function pushChannelTwoOrigins(): array
{
    $brand = test()->withBrand();
    [$userId, $sender] = pushChannelSetup();

    PushSubscription::factory()->onBrandHost('brand.push.test', $brand->id, 'laptop')
        ->create(['recipient_id' => $userId, 'endpoint' => 'https://push.example.test/laptop-brand']);
    PushSubscription::factory()->onAdminHost('admin.push.test', 'laptop')
        ->create(['recipient_id' => $userId, 'endpoint' => 'https://push.example.test/laptop-admin']);
    PushSubscription::factory()->onAdminHost('admin.push.test', 'phone')
        ->create(['recipient_id' => $userId, 'endpoint' => 'https://push.example.test/phone-admin']);

    return [$userId, $sender, $brand];
}

function pushChannelEndpoints(PushChannelTestFakeSender $sender): array
{
    $endpoints = array_map(fn (array $sent): string => $sent['endpoint'], $sender->sent);
    sort($endpoints);

    return $endpoints;
}

it('sends a brand link once per device, through the brand site where there is one', function (): void {
    [$userId, $sender] = pushChannelTwoOrigins();

    pushChannelSend($userId, url: 'https://brand.push.test/announcements/1');

    // The phone never subscribed on the brand site: it still gets the
    // message, through the console's worker.
    expect(pushChannelEndpoints($sender))->toBe([
        'https://push.example.test/laptop-brand',
        'https://push.example.test/phone-admin',
    ]);
});

it('sends a console link through the console on every device', function (): void {
    [$userId, $sender] = pushChannelTwoOrigins();

    pushChannelSend($userId, url: 'https://admin.push.test/admin/support-requests/1');

    expect(pushChannelEndpoints($sender))->toBe([
        'https://push.example.test/laptop-admin',
        'https://push.example.test/phone-admin',
    ]);
});

it('sends a message without a link through its own brand', function (): void {
    [$userId, $sender] = pushChannelTwoOrigins();

    pushChannelSend($userId);

    expect(pushChannelEndpoints($sender))->toBe([
        'https://push.example.test/laptop-brand',
        'https://push.example.test/phone-admin',
    ]);
});

it('keeps one brand out of another brand\'s worker in the same browser', function (): void {
    $brand = $this->withBrand();
    [$userId, $sender] = pushChannelSetup();
    $other = Brand::factory()->create();

    PushSubscription::factory()->onBrandHost('own.push.test', $brand->id)
        ->create(['recipient_id' => $userId, 'endpoint' => 'https://push.example.test/own']);
    PushSubscription::factory()->onBrandHost('other.push.test', $other->id)
        ->create(['recipient_id' => $userId, 'endpoint' => 'https://push.example.test/other']);

    pushChannelSend($userId, url: 'https://elsewhere.test/page');

    expect(pushChannelEndpoints($sender))->toBe(['https://push.example.test/own']);
});

it('still reaches subscriptions that predate the host column', function (): void {
    [$userId, $sender] = pushChannelTwoOrigins();

    PushSubscription::factory()->create(['recipient_id' => $userId, 'endpoint' => 'https://push.example.test/legacy']);

    pushChannelSend($userId, url: 'https://brand.push.test/announcements/1');

    expect(pushChannelEndpoints($sender))->toBe([
        'https://push.example.test/laptop-brand',
        'https://push.example.test/legacy',
        'https://push.example.test/phone-admin',
    ]);
});

it('keys the device by agent and machine hint, so alike browsers on two machines stay apart', function (): void {
    $brand = Brand::factory()->withDomain('brand-a.push.test')->create();
    $this->withBrand($brand);
    $user = User::factory()->create();
    $agent = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36';

    foreach (['laptop' => '1200x1920|8|Europe/Berlin|de-DE', 'desktop' => '1440x2560|16|Europe/Berlin|de-DE'] as $endpoint => $hint) {
        $this->actingAs($user)
            ->withHeader('User-Agent', $agent)
            ->postJson('http://brand-a.push.test/push-subscriptions', [
                'endpoint' => "https://push.example.test/send/{$endpoint}",
                'p256dh' => base64_encode(random_bytes(65)),
                'auth' => base64_encode(random_bytes(16)),
                'device' => $hint,
            ])
            ->assertCreated();
    }

    expect(PushSubscription::query()->distinct()->pluck('device_key')->all())->toHaveCount(2);
});

it('prefers the console over another brand\'s worker when the brand has none on that device', function (): void {
    $brand = $this->withBrand();
    [$userId, $sender] = pushChannelSetup();
    $other = Brand::factory()->create();

    PushSubscription::factory()->onBrandHost('other.push.test', $other->id)
        ->create(['recipient_id' => $userId, 'endpoint' => 'https://push.example.test/other']);
    PushSubscription::factory()->onAdminHost('admin.push.test')
        ->create(['recipient_id' => $userId, 'endpoint' => 'https://push.example.test/admin']);

    pushChannelSend($userId, url: 'https://own.push.test/page');

    expect(pushChannelEndpoints($sender))->toBe(['https://push.example.test/admin']);
});

it('matches the link host regardless of case', function (): void {
    [$userId, $sender] = pushChannelTwoOrigins();

    pushChannelSend($userId, url: 'https://ADMIN.Push.Test/admin/support-requests/1');

    expect(pushChannelEndpoints($sender))->toBe([
        'https://push.example.test/laptop-admin',
        'https://push.example.test/phone-admin',
    ]);
});
