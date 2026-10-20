<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Enums\MessageStatus;
use Konventix\Messaging\Mail\MailQuota;
use Konventix\Messaging\Models\BrandMailSettings;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Messaging\Queries\MailsSentQuery;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleSelection;

/**
 * Messaging's "Mails versendet" dashboard card (#504, addendum §7): mails
 * sent per bucket in the dashboard's zone, the per-brand breakdown, the
 * sending budgets, the capability that gates it, and the five-minute cache.
 * The clock stands at 2026-10-17 12:00 UTC (14:00 in Berlin).
 */
function mailsSentCardUrl(string $query = ''): string
{
    return 'http://admin.dash-mail.test/admin/dashboard/messaging/mails-sent'.($query === '' ? '' : '?'.$query);
}

/**
 * A delivery-log row planted on a brand (the admin host resolves none, so
 * the brand is stamped explicitly, as MessageLogAdminTest does).
 */
function mailsSentCardMail(Brand $brand, string $at, MessageStatus $status = MessageStatus::Sent, Channel $channel = Channel::Mail): MessageRecord
{
    $instant = CarbonImmutable::parse($at, 'UTC');
    $record = MessageRecord::factory()->make([
        'status' => $status,
        'channel' => $channel,
        'queued_at' => $instant,
        'sent_at' => $status === MessageStatus::Sent ? $instant : null,
    ]);
    $record->brand_id = $brand->getKey();
    $record->save();

    return $record;
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-17 12:00:00', 'UTC'));
    $this->a = Brand::factory()->create(['slug' => 'mails-a', 'name' => 'Brand A']);
    $this->b = Brand::factory()->create(['slug' => 'mails-b', 'name' => 'Brand B']);
});

it('offers the card and answers its figures only to a reader of the message log', function (): void {
    Log::spy();
    [, $reader] = dashboardConsoleOperator(['messaging.view-message-log'], 'admin.dash-mail.test');
    [, $other] = dashboardConsoleOperator([], 'admin.dash-mail.test');

    $this->actingAs($reader)->get('http://admin.dash-mail.test/admin')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('cards', fn ($cards): bool => collect($cards)->contains(
            fn (array $card): bool => $card['key'] === 'messaging.mails-sent'
                && $card['zone'] === 'community'
                && $card['component'] === 'messaging/dashboard/MailsSentCard'
                && $card['url'] === '/admin/dashboard/messaging/mails-sent',
        )));
    app()->forgetScopedInstances();

    $this->actingAs($other)->get('http://admin.dash-mail.test/admin')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('cards', fn ($cards): bool => ! collect($cards)->contains('key', 'messaging.mails-sent')));
    app()->forgetScopedInstances();

    dashboardCardResponse($reader, mailsSentCardUrl())->assertOk();
    dashboardCardResponse($other, mailsSentCardUrl())->assertForbidden();
    assertAuthorizationDeniedLogged(MailsSentQuery::class);
});

it('counts mails sent per day in the picked brand\'s time zone', function (): void {
    [, $reader] = dashboardConsoleOperator(['messaging.view-message-log'], 'admin.dash-mail.test');
    BrandMailSettings::factory()->create(['brand_id' => $this->a->getKey(), 'timezone' => 'Europe/Berlin']);

    mailsSentCardMail($this->a, '2026-10-10 22:30:00'); // 00:30 on 11 October in Berlin
    mailsSentCardMail($this->a, '2026-10-11 08:00:00');
    mailsSentCardMail($this->a, '2026-10-09 12:00:00');
    mailsSentCardMail($this->a, '2026-09-17 22:30:00'); // 00:30 on 18 September in Berlin: the first day
    mailsSentCardMail($this->a, '2026-09-17 21:30:00'); // 23:30 on 17 September in Berlin: before the period
    mailsSentCardMail($this->a, '2026-10-11 09:00:00', MessageStatus::Failed);
    mailsSentCardMail($this->a, '2026-10-11 09:00:00', MessageStatus::Sent, Channel::Push);
    mailsSentCardMail($this->b, '2026-10-11 09:00:00');

    $json = dashboardCardResponse($reader, mailsSentCardUrl(), [ConsoleSelection::SESSION_BRAND => $this->a->getKey()])
        ->assertOk()
        ->json();
    $perDay = array_combine($json['buckets'], $json['series'][0]['values']);

    expect($json['timezone'])->toBe('Europe/Berlin')
        ->and($json['bucket'])->toBe('day')
        ->and($json['buckets'])->toHaveCount(30)
        ->and($json['total'])->toBe(4)
        ->and($json['series'])->toHaveCount(1)
        ->and($json['series'][0]['brandId'])->toBe($this->a->getKey())
        ->and($json['series'][0]['brandName'])->toBe('Brand A')
        ->and($perDay['2026-09-18'])->toBe(1)
        ->and($perDay['2026-10-09'])->toBe(1)
        ->and($perDay['2026-10-10'])->toBe(0)
        ->and($perDay['2026-10-11'])->toBe(2)
        ->and($json['breakdown'])->toBe([['brandId' => $this->a->getKey(), 'brandName' => 'Brand A', 'sent' => 4]]);
});

it('keeps a brand user to the mails of the brand they work in', function (): void {
    dashboardConsoleOperator([], 'admin.dash-mail.test');
    $user = brandConsoleUser($this->a, ['platform.access-admin', 'messaging.view-message-log']);
    mailsSentCardMail($this->a, '2026-10-16 10:00:00');
    mailsSentCardMail($this->b, '2026-10-16 10:00:00');
    mailsSentCardMail($this->b, '2026-10-16 11:00:00');

    $json = dashboardCardResponse($user, mailsSentCardUrl())->assertOk()->json();

    expect($json['total'])->toBe(1)
        ->and(collect($json['series'])->pluck('brandId')->all())->toBe([$this->a->getKey()])
        ->and(collect($json['budgets'])->flatMap(fn (array $budget): array => $budget['brandNames'])->all())->toBe(['Brand A']);
});

it('answers an empty period with every bucket at zero', function (): void {
    [, $reader] = dashboardConsoleOperator(['messaging.view-message-log'], 'admin.dash-mail.test');

    $json = dashboardCardResponse($reader, mailsSentCardUrl(), [ConsoleSelection::SESSION_BRAND => $this->a->getKey()])
        ->assertOk()
        ->json();

    expect($json['total'])->toBe(0)
        ->and($json['buckets'])->toHaveCount(30)
        ->and(array_values(array_unique($json['series'][0]['values'])))->toBe([0])
        ->and($json['breakdown'][0]['sent'])->toBe(0);
});

it('totals all brands with a breakdown per brand, in UTC when their zones differ', function (): void {
    [, $reader] = dashboardConsoleOperator(['messaging.view-message-log'], 'admin.dash-mail.test');
    BrandMailSettings::factory()->create(['brand_id' => $this->a->getKey(), 'timezone' => 'Europe/Berlin']);
    mailsSentCardMail($this->a, '2026-10-15 10:00:00');
    mailsSentCardMail($this->a, '2026-10-16 10:00:00');
    mailsSentCardMail($this->b, '2026-10-16 11:00:00');

    $json = dashboardCardResponse($reader, mailsSentCardUrl())->assertOk()->json();
    $breakdown = collect($json['breakdown'])->keyBy('brandId');

    expect($json['timezone'])->toBe('UTC')
        ->and($json['total'])->toBe(3)
        ->and($breakdown[$this->a->getKey()]['sent'])->toBe(2)
        ->and($breakdown[$this->a->getKey()]['brandName'])->toBe('Brand A')
        ->and($breakdown[$this->b->getKey()]['sent'])->toBe(1)
        ->and(collect($json['series'])->pluck('brandId')->all())->toContain($this->a->getKey(), $this->b->getKey());
});

it('buckets twelve months by week', function (): void {
    [, $reader] = dashboardConsoleOperator(['messaging.view-message-log'], 'admin.dash-mail.test');
    mailsSentCardMail($this->a, '2026-10-14 10:00:00');

    $json = dashboardCardResponse($reader, mailsSentCardUrl('period=12m'), [ConsoleSelection::SESSION_BRAND => $this->a->getKey()])
        ->assertOk()
        ->json();
    $perWeek = array_combine($json['buckets'], $json['series'][0]['values']);

    expect($json['bucket'])->toBe('week')
        ->and($json['buckets'])->toHaveCount(53)
        ->and($json['buckets'][0])->toBe('2025-10-13')
        ->and($perWeek['2026-10-12'])->toBe(1);
});

it('caches the series for five minutes', function (): void {
    [, $reader] = dashboardConsoleOperator(['messaging.view-message-log'], 'admin.dash-mail.test');
    $pick = [ConsoleSelection::SESSION_BRAND => $this->a->getKey()];
    mailsSentCardMail($this->a, '2026-10-16 10:00:00');

    expect(dashboardCardResponse($reader, mailsSentCardUrl(), $pick)->json('total'))->toBe(1);

    mailsSentCardMail($this->a, '2026-10-16 11:00:00');

    expect(dashboardCardResponse($reader, mailsSentCardUrl(), $pick)->json('total'))->toBe(1);

    $this->travel(301)->seconds();

    expect(dashboardCardResponse($reader, mailsSentCardUrl(), $pick)->json('total'))->toBe(2);
});

it('shows each sending budget once, the shared one labelled as shared', function (): void {
    config(['messaging.mail_quota.per_hour' => 100, 'messaging.mail_quota.per_day' => 500]);
    [, $reader] = dashboardConsoleOperator(['messaging.view-message-log'], 'admin.dash-mail.test');
    BrandMailSettings::factory()->withTransport(['transport' => 'array'])->create([
        'brand_id' => $this->a->getKey(),
        'mail_quota_per_hour' => 20,
    ]);
    $quota = app(MailQuota::class);
    $quota->record($this->a->getKey());
    $quota->record($this->a->getKey());
    $quota->record($this->b->getKey());

    $budgets = collect(dashboardCardResponse($reader, mailsSentCardUrl())->assertOk()->json('budgets'))->keyBy('key');

    expect($budgets)->toHaveCount(2)
        ->and($budgets[$this->a->getKey()])->toMatchArray([
            'label' => 'Brand A',
            'shared' => false,
            'brandNames' => ['Brand A'],
            'hourUsed' => 2,
            'hourLimit' => 20,
            'dayUsed' => 2,
            'dayLimit' => 500,
        ])
        ->and($budgets[MailQuota::SHARED_SCOPE]['shared'])->toBeTrue()
        ->and($budgets[MailQuota::SHARED_SCOPE]['label'])->toBe('Shared budget')
        ->and($budgets[MailQuota::SHARED_SCOPE]['hourUsed'])->toBe(1)
        ->and($budgets[MailQuota::SHARED_SCOPE]['hourLimit'])->toBe(100)
        ->and($budgets[MailQuota::SHARED_SCOPE]['brandNames'])->toContain('Brand B')
        ->and($budgets[MailQuota::SHARED_SCOPE]['brandNames'])->not->toContain('Brand A');
});

it('indexes the delivery log by brand, channel and send time', function (): void {
    expect(Schema::hasIndex('messaging_messages', ['brand_id', 'channel', 'sent_at']))->toBeTrue();
});

it('reads nothing for a person whose console scope is not resolved, and everything for the system actor', function (): void {
    mailsSentCardMail($this->a, '2026-10-16 10:00:00');
    $user = User::factory()->create();

    expect((new MailsSentQuery)->for(Actor::fromPrincipal($user), [$this->a->getKey()])->count())->toBe(0)
        ->and((new MailsSentQuery)->for(Actor::system('test:mails-sent'), [$this->a->getKey()])->count())->toBe(1);
});
