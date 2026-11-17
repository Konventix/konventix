<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Enums\MessageStatus;
use Konventix\Messaging\Models\BrandMailSettings;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Messaging\Models\Suppression;
use Konventix\Messaging\Models\TemplateOverride;
use Konventix\Messaging\Templates\TemplateRegistry;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleGate;

/**
 * Messaging on the token API, read only (#665, ADR-0073): the delivery log as
 * metadata, the Sperrliste, the template catalogue and the sending budget over
 * the console's Queries. Helper names are prefixed `messagingApi`.
 */

/**
 * A token with the given capabilities, brand `sxlan` and a second brand `other`.
 *
 * @param  list<string>|null  $permissions
 * @return array{secret: string, brand: Brand, other: Brand}
 */
function messagingApiWorld(?array $permissions = null): array
{
    $permissions ??= ['messaging.view-message-log', 'messaging.manage-suppression-list', 'messaging.manage-message-templates', 'messaging.manage-sender-identity'];
    [$operator, , $secret] = apiTokenFor($permissions);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan', 'name' => 'SXLAN']);
    $other = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'other', 'name' => 'Other']);
    app(BrandContext::class)->set($brand);

    return ['secret' => $secret, 'brand' => $brand, 'other' => $other];
}

function messagingApiPath(string $tail, string $brand = 'sxlan'): string
{
    return apiUrl("brands/{$brand}/{$tail}");
}

it('serves exactly four routes and every one is a GET', function (): void {
    $routes = collect(Route::getRoutes()->getRoutes())->filter(fn ($route): bool => str_starts_with((string) $route->getName(), 'api.v1.messaging.'));

    expect($routes->map(fn ($route): string => $route->getName())->sort()->values()->all())->toBe([
        'api.v1.messaging.mail-quota.show', 'api.v1.messaging.messages.index', 'api.v1.messaging.messages.show',
        'api.v1.messaging.suppressions.index', 'api.v1.messaging.templates.index',
    ])->and($routes->every(fn ($route): bool => $route->methods() === ['GET', 'HEAD']))->toBeTrue();
});

it('needs no module gate because Messaging is a kernel module', function (): void {
    // If Messaging ever becomes gateable, every endpoint here must check ModuleGate itself (the /v1 routes are not Pennant-gated).
    expect(app(ModuleGate::class)->isGateable('messaging'))->toBeFalse();
});

it('lists the delivery log newest first as metadata, with the recipient as the console shows it', function (): void {
    ['secret' => $secret, 'brand' => $brand] = messagingApiWorld();
    messagingApiMessage($brand, ['queued_at' => now()->subHour(), 'recipient_email' => 'old@example.test']);
    $new = messagingApiMessage($brand, ['queued_at' => now(), 'last_error' => str_repeat('x', 300), 'status' => MessageStatus::Failed]);

    $response = $this->getJson(messagingApiPath('messages'), apiHeaders($secret))
        ->assertOk()
        ->assertJsonPath('meta.count', 2)
        ->assertJsonPath('data.0.id', $new->getKey())
        ->assertJsonPath('data.0.recipientEmail', 'erika@example.test')
        ->assertJsonPath('data.0.templateKey', 'registration.confirmed')
        ->assertJsonPath('data.0.status', 'failed')
        ->assertJsonPath('data.0.brandName', 'SXLAN');

    // The row is the console list's: exactly its keys, the error cut short.
    expect(array_keys($response->json('data.0')))->toBe([
        'id', 'brandName', 'recipientEmail', 'recipientId', 'templateKey', 'channel', 'status', 'queuedAt', 'sentAt', 'failedAt', 'lastError', 'resentFromId', 'correlationKey', 'statusReason', 'recipientUsername',
    ])->and(mb_strlen($response->json('data.0.lastError')))->toBe(120);
    messagingApiAssertNoSecrets($response->getContent());
});

it('gives the recipient\'s username for a person of the brand and none for a stranger (#788)', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'other' => $other] = messagingApiWorld();
    $member = User::factory()->create(['username' => 'countess']);
    BrandMembership::factory()->create(['brand_id' => $brand->getKey(), 'user_id' => $member->getKey()]);
    $stranger = User::factory()->create(['username' => 'stranger']);
    BrandMembership::factory()->create(['brand_id' => $other->getKey(), 'user_id' => $stranger->getKey()]);

    $mine = messagingApiMessage($brand, ['recipient_id' => $member->getKey(), 'queued_at' => now()]);
    messagingApiMessage($brand, ['recipient_id' => $stranger->getKey(), 'queued_at' => now()->subMinute()]);

    $this->getJson(messagingApiPath('messages'), apiHeaders($secret))
        ->assertOk()
        ->assertJsonPath('data.0.recipientUsername', 'countess')
        ->assertJsonPath('data.1.recipientUsername', null);

    $this->getJson(messagingApiPath("messages/{$mine->getKey()}"), apiHeaders($secret))
        ->assertOk()
        ->assertJsonPath('data.recipientUsername', 'countess');
});

it('filters the log by status, channel and template, and refuses an unknown status', function (): void {
    ['secret' => $secret, 'brand' => $brand] = messagingApiWorld();
    messagingApiMessage($brand);
    messagingApiMessage($brand, ['status' => MessageStatus::Failed, 'template_key' => 'other.thing']);

    $this->getJson(messagingApiPath('messages?status=failed'), apiHeaders($secret))->assertOk()->assertJsonPath('meta.count', 1)->assertJsonPath('data.0.templateKey', 'other.thing');
    $this->getJson(messagingApiPath('messages?template=registration.confirmed'), apiHeaders($secret))->assertOk()->assertJsonPath('meta.count', 1);
    $this->getJson(messagingApiPath('messages?channel=push'), apiHeaders($secret))->assertOk()->assertJsonPath('meta.count', 0);
    $this->getJson(messagingApiPath('messages?status=nonsense'), apiHeaders($secret))->assertStatus(422);
});

it('pages the log by cursor and never returns more than the limit', function (): void {
    ['secret' => $secret, 'brand' => $brand] = messagingApiWorld();

    foreach (range(1, 5) as $i) {
        messagingApiMessage($brand, ['queued_at' => now()->subMinutes($i)]);
    }

    $seen = [];
    $url = messagingApiPath('messages?limit=2');

    for ($page = 0; $page < 5 && $url !== null; $page++) {
        $json = $this->getJson($url, apiHeaders($secret))->assertOk()->json();
        expect(count($json['data']))->toBeLessThanOrEqual(2);
        $seen = [...$seen, ...array_column($json['data'], 'id')];
        $url = $json['links']['next'];
    }

    expect($seen)->toHaveCount(5)->and(array_unique($seen))->toHaveCount(5)->and($url)->toBeNull();

    // The query itself is limited: a page of two reads two rows plus the look-ahead, not the table.
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    $this->getJson(messagingApiPath('messages?limit=2'), apiHeaders($secret))->assertOk();
    expect(collect($queries)->contains(fn (string $sql): bool => str_contains($sql, 'messaging_messages') && str_contains($sql, 'limit 3')))->toBeTrue();
});

it('keeps the filters and the limit in the next page\'s link', function (): void {
    ['secret' => $secret, 'brand' => $brand] = messagingApiWorld();

    foreach (range(1, 3) as $i) {
        messagingApiMessage($brand, ['status' => MessageStatus::Failed, 'queued_at' => now()->subMinutes($i)]);
    }
    messagingApiMessage($brand);

    $next = $this->getJson(messagingApiPath('messages?status=failed&limit=2'), apiHeaders($secret))->assertOk()->json('links.next');
    expect($next)->toContain('status=failed')->toContain('limit=2');
    $this->getJson($next, apiHeaders($secret))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.status', 'failed');
});

it('caps the page size', function (): void {
    ['secret' => $secret, 'brand' => $brand] = messagingApiWorld();
    messagingApiMessage($brand);

    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    $this->getJson(messagingApiPath('messages?limit=100000'), apiHeaders($secret))->assertOk();

    expect(collect($queries)->contains(fn (string $sql): bool => str_contains($sql, 'limit 201')))->toBeTrue();
});

it('shows one delivery as metadata with its resends, never subject, text, payload or provider id', function (): void {
    ['secret' => $secret, 'brand' => $brand] = messagingApiWorld();
    $message = messagingApiMessage($brand, ['topic_key' => 'registration', 'urgent' => true, 'correlation_key' => 'entry:abc']);
    $resend = messagingApiMessage($brand, ['resent_from_id' => $message->getKey(), 'status' => MessageStatus::Queued]);

    $response = $this->getJson(messagingApiPath("messages/{$message->getKey()}"), apiHeaders($secret))
        ->assertOk()
        ->assertJsonPath('data.id', $message->getKey())
        ->assertJsonPath('data.recipientEmail', 'erika@example.test')
        ->assertJsonPath('data.topicKey', 'registration')
        ->assertJsonPath('data.urgent', true)
        ->assertJsonPath('data.attempts', 0)
        ->assertJsonPath('data.correlationKey', 'entry:abc')
        ->assertJsonPath('data.resends.0.id', $resend->getKey());

    expect(array_keys($response->json('data')))->toBe([
        'id', 'brandName', 'recipientEmail', 'recipientId', 'templateKey', 'channel', 'status', 'queuedAt', 'sentAt', 'failedAt', 'lastError', 'resentFromId', 'correlationKey', 'statusReason', 'attempts', 'topicKey', 'urgent', 'resends', 'recipientUsername',
    ]);
    messagingApiAssertNoSecrets($response->getContent());
});

it('does not reveal another brand\'s delivery, by list or by id', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'other' => $other] = messagingApiWorld();
    $mine = messagingApiMessage($brand);
    $theirs = messagingApiMessage($other, ['recipient_email' => 'hidden@example.test']);

    $this->getJson(messagingApiPath('messages'), apiHeaders($secret))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $mine->getKey());
    $this->getJson(messagingApiPath("messages/{$theirs->getKey()}"), apiHeaders($secret))->assertNotFound();
    $this->getJson(messagingApiPath("messages/{$theirs->getKey()}", 'other'), apiHeaders($secret))->assertOk();
    $this->getJson(messagingApiPath('messages', 'nowhere'), apiHeaders($secret))->assertNotFound();
});

it('lists the Sperrliste of the brand, active ones by default, and no other brand\'s', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'other' => $other] = messagingApiWorld();
    app(BrandContext::class)->set($brand);
    Suppression::factory()->create(['email' => 'bounced@example.test']);
    Suppression::factory()->lifted()->create(['email' => 'lifted@example.test']);
    app(BrandContext::class)->set($other);
    Suppression::factory()->create(['email' => 'foreign@example.test']);

    $response = $this->getJson(messagingApiPath('suppressions'), apiHeaders($secret))->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.email', 'bounced@example.test')
        ->assertJsonPath('data.0.reasonCode', 'hard_bounce');
    expect(array_keys($response->json('data.0')))->toBe(['id', 'email', 'brandName', 'reasonCode', 'bounceMessageId', 'suppressedAt', 'liftedAt']);

    $this->getJson(messagingApiPath('suppressions?state=all'), apiHeaders($secret))->assertOk()->assertJsonCount(2, 'data');
    $this->getJson(messagingApiPath('suppressions?state=lifted'), apiHeaders($secret))->assertOk()->assertJsonPath('data.0.email', 'lifted@example.test');
    $this->getJson(messagingApiPath('suppressions?state=bogus'), apiHeaders($secret))->assertStatus(422);
    expect($this->getJson(messagingApiPath('suppressions?state=all'), apiHeaders($secret))->getContent())->not->toContain('foreign@example.test');
});

it('pages the Sperrliste by cursor', function (): void {
    ['secret' => $secret, 'brand' => $brand] = messagingApiWorld();
    app(BrandContext::class)->set($brand);
    Suppression::factory()->count(3)->sequence(fn ($s) => ['suppressed_at' => now()->subMinutes($s->index)])->create();

    $first = $this->getJson(messagingApiPath('suppressions?limit=2'), apiHeaders($secret))->assertOk()->assertJsonCount(2, 'data')->json();
    $second = $this->getJson($first['links']['next'], apiHeaders($secret))->assertOk()->assertJsonCount(1, 'data')->json();

    expect($second['links']['next'])->toBeNull()
        ->and(array_merge(array_column($first['data'], 'id'), array_column($second['data'], 'id')))->toHaveCount(3);
});

it('lists template keys and whether the brand overrode them, without any text', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'other' => $other] = messagingApiWorld();
    $keys = array_keys(app(TemplateRegistry::class)->all());
    sort($keys);
    expect($keys)->not->toBeEmpty();

    foreach ([[$brand, $keys[0]], [$other, $keys[1]]] as [$owner, $key]) {
        $override = TemplateOverride::factory()->make(['template_key' => $key, 'locale' => 'en', 'subject' => 'SECRET-SUBJECT', 'body' => 'SECRET-OVERRIDE-BLADE']);
        $override->brand_id = $owner->getKey();
        $override->save();
    }

    $response = $this->getJson(messagingApiPath('templates?limit=200'), apiHeaders($secret))->assertOk();
    $rows = collect($response->json('data'))->keyBy('key');

    expect($rows[$keys[0]]['overridden'])->toBeTrue()
        ->and($rows[$keys[0]]['overriddenLocales'])->toBe(['en'])
        // Only this brand's override counts.
        ->and($rows[$keys[1]]['overridden'])->toBeFalse()
        ->and(array_keys($rows[$keys[0]]))->toBe(['key', 'module', 'locales', 'defaultLocale', 'overridden', 'overriddenLocales']);
    messagingApiAssertNoSecrets($response->getContent());
});

it('pages the template catalogue by cursor', function (): void {
    ['secret' => $secret] = messagingApiWorld();
    $total = count(app(TemplateRegistry::class)->all());
    expect($total)->toBeGreaterThan(2);

    $first = $this->getJson(messagingApiPath('templates?limit=2'), apiHeaders($secret))->assertOk()->assertJsonCount(2, 'data')->json();
    expect($first['links']['next'])->not->toBeNull();
    $second = $this->getJson($first['links']['next'], apiHeaders($secret))->assertOk()->json();

    expect(array_intersect(array_column($first['data'], 'key'), array_column($second['data'], 'key')))->toBe([])
        ->and(array_column($first['data'], 'key')[1] < array_column($second['data'], 'key')[0])->toBeTrue();
});

it('shows the brand\'s sending budget as counts and limits, with no transport setting', function (): void {
    ['secret' => $secret, 'brand' => $brand] = messagingApiWorld();
    BrandMailSettings::factory()->withTransport(['transport' => 'smtp', 'host' => 'mail.example.test', 'username' => 'u', 'password' => 'SECRET-SMTP-PASSWORD'])->make()->forceFill(['brand_id' => $brand->getKey()])->save();

    $response = $this->getJson(messagingApiPath('mail-quota'), apiHeaders($secret))->assertOk()->assertJsonCount(1, 'data.budgets');

    expect(array_keys($response->json('data.budgets.0')))->toBe(['key', 'label', 'shared', 'brandNames', 'hourUsed', 'hourLimit', 'dayUsed', 'dayLimit', 'timezone'])
        ->and($response->json('data.budgets.0.brandNames'))->toBe(['SXLAN']);
    messagingApiAssertNoSecrets($response->getContent());
    expect($response->getContent())->not->toContain('mail.example.test');
});

it('refuses each read without its capability', function (string $capability, string $path): void {
    $all = ['messaging.view-message-log', 'messaging.manage-suppression-list', 'messaging.manage-message-templates', 'messaging.manage-sender-identity'];
    ['secret' => $secret, 'brand' => $brand] = messagingApiWorld(array_values(array_diff($all, [$capability])));
    $message = messagingApiMessage($brand);
    $path = str_replace('{message}', $message->getKey(), $path);

    $this->getJson(messagingApiPath($path), apiHeaders($secret))->assertForbidden();
})->with([
    'log' => ['messaging.view-message-log', 'messages'],
    'message' => ['messaging.view-message-log', 'messages/{message}'],
    'suppressions' => ['messaging.manage-suppression-list', 'suppressions'],
    'templates' => ['messaging.manage-message-templates', 'templates'],
    'quota' => ['messaging.manage-sender-identity', 'mail-quota'],
]);

it('lets the log reader read the log but not the Sperrliste, with only that capability', function (): void {
    ['secret' => $secret, 'brand' => $brand] = messagingApiWorld(['messaging.view-message-log']);
    messagingApiMessage($brand);

    $this->getJson(messagingApiPath('messages'), apiHeaders($secret))->assertOk();
    $this->getJson(messagingApiPath('suppressions'), apiHeaders($secret))->assertForbidden();
});

it('has no write route for any of it', function (): void {
    ['secret' => $secret, 'brand' => $brand] = messagingApiWorld();
    $message = messagingApiMessage($brand);

    foreach (['messages', "messages/{$message->getKey()}", "messages/{$message->getKey()}/resend", 'suppressions', 'templates', 'mail-quota'] as $tail) {
        foreach (['post', 'put', 'patch', 'delete'] as $verb) {
            // No route answers the verb: refused as unknown or as not allowed, never served.
            expect($this->{$verb.'Json'}(messagingApiPath($tail), [], apiHeaders($secret))->getStatusCode())->toBeIn([404, 405]);
        }
    }

    expect(MessageRecord::withoutBrandScope()->count())->toBe(1);
});
