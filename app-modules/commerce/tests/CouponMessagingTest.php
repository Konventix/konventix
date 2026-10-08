<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Commerce\Actions\IssuePersonalCouponCodes;
use Konventix\Commerce\Coupons\CouponIssuedNotices;
use Konventix\Commerce\Data\CouponIssuedMailData;
use Konventix\Commerce\Enums\CouponKind;
use Konventix\Commerce\Jobs\IssuePersonalCouponCodesJob;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponCode;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Data\SendMessageData;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Messaging\Templates\TemplateRenderer;
use Konventix\Messaging\Topics\TopicRegistry;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Models\Brand;

/**
 * Coupons spec §10 (#440): a personal code issued with "Notify recipients"
 * reaches its owner through `commerce.coupons`. These run the real
 * `SendMessage`; the assertions are on the log rows each channel wrote.
 */
function couponNoticeCoupon(Brand $brand, array $attributes = []): Coupon
{
    return Coupon::factory()->create(array_merge([
        'brand_id' => $brand->getKey(),
        'name' => 'Summer LAN regulars',
        'kind' => CouponKind::Percent,
        'value' => '15.00',
        'combinable' => true,
        'starts_at' => now()->subDay(),
        'ends_at' => now()->addMonth(),
        'disabled_at' => null,
        'archived_at' => null,
    ], $attributes));
}

/** A recipient Messaging can resolve and the brand counts as its own. */
function couponNoticeRecipient(Brand $brand, string $locale = 'de'): User
{
    $user = orderMailsRecipient((string) $brand->getKey(), $locale);
    BrandMembership::factory()->create(['brand_id' => $brand->getKey(), 'user_id' => $user->getKey()]);

    return $user;
}

/** @return list<string> */
function couponNoticeChannels(string $userId): array
{
    $channels = MessageRecord::withoutBrandScope()
        ->where('recipient_id', $userId)
        ->where('template_key', CouponIssuedNotices::TEMPLATE)
        ->get()
        ->map(fn (MessageRecord $row): string => $row->channel->value)
        ->all();

    sort($channels);

    return $channels;
}

it('declares the coupon topic: in-app and mail by default, push on request, suppressible', function (): void {
    $topic = app(TopicRegistry::class)->get('commerce.coupons');

    expect($topic->label)->toBe('My coupons')
        ->and($topic->defaultChannels)->toBe([Channel::InApp, Channel::Mail])
        ->and($topic->optInChannels)->toBe([Channel::Push])
        ->and($topic->suppressible)->toBeTrue()
        ->and($topic->digestable)->toBeFalse();
});

it('renders the issued notice in German and English, the discount in the reader\'s words', function (string $locale, string $subject, string $summary): void {
    $rendered = app(TemplateRenderer::class)->render(new SendMessageData(
        messageId: (string) Str::ulid(),
        brandId: (string) Str::ulid(),
        recipientId: (string) Str::ulid(),
        recipientEmail: 'erika@example.test',
        recipientLocale: $locale,
        templateKey: CouponIssuedNotices::TEMPLATE,
        payload: new CouponIssuedMailData(
            recipientName: 'Erika',
            couponName: 'Summer LAN regulars',
            summary: ':percent % off',
            summaryValues: ['percent' => '15'],
            code: 'K7M2QX9TPA',
            validUntil: '31.12.2026',
            url: 'https://lan.example.test/my/coupons',
        ),
        channel: Channel::Mail->value,
    ));

    expect($rendered->subject)->toContain($subject)
        ->and($rendered->body)->toContain($summary)
        ->and($rendered->body)->toContain('K7M2QX9TPA')
        ->and($rendered->body)->toContain('31.12.2026')
        ->and($rendered->body)->toContain('https://lan.example.test/my/coupons');
})->with([
    'de' => ['de', 'Rabattcode', '15 % Rabatt'],
    'en' => ['en', 'coupon code', '15 % off'],
]);

it('tells each new owner of an issued batch, in-app and by mail, on the coupons topic', function (): void {
    $brand = $this->withBrand();
    $coupon = couponNoticeCoupon($brand);
    $erika = couponNoticeRecipient($brand);

    IssuePersonalCouponCodesJob::dispatchSync((string) $coupon->getKey(), (string) $brand->getKey(), [(string) $erika->getKey()], true);

    $code = CouponCode::withoutBrandScope()->where('coupon_id', $coupon->getKey())->sole();
    $rows = MessageRecord::withoutBrandScope()->where('recipient_id', $erika->getKey())->where('template_key', CouponIssuedNotices::TEMPLATE)->get();

    expect(couponNoticeChannels((string) $erika->getKey()))->toBe(['in_app', 'mail'])
        ->and($rows->pluck('topic_key')->unique()->all())->toBe(['commerce.coupons'])
        ->and($rows->first()->payload['code'])->toBe($code->code)
        ->and($rows->first()->payload['couponName'])->toBe('Summer LAN regulars')
        // Task 13 adds the "My coupons" page; until then the link is left out.
        ->and($rows->first()->payload['url'] === null || str_ends_with($rows->first()->payload['url'], '/my/coupons'))->toBeTrue();
});

it('tells nobody twice, and nobody at all without "notify"', function (): void {
    $brand = $this->withBrand();
    $coupon = couponNoticeCoupon($brand);
    $erika = couponNoticeRecipient($brand);
    $max = couponNoticeRecipient($brand);

    IssuePersonalCouponCodesJob::dispatchSync((string) $coupon->getKey(), (string) $brand->getKey(), [(string) $erika->getKey()], true);
    IssuePersonalCouponCodesJob::dispatchSync((string) $coupon->getKey(), (string) $brand->getKey(), [(string) $erika->getKey()], true);
    IssuePersonalCouponCodesJob::dispatchSync((string) $coupon->getKey(), (string) $brand->getKey(), [(string) $max->getKey()], false);

    expect(couponNoticeChannels((string) $erika->getKey()))->toBe(['in_app', 'mail'])
        ->and(couponNoticeChannels((string) $max->getKey()))->toBe([])
        ->and(CouponCode::withoutBrandScope()->where('coupon_id', $coupon->getKey())->count())->toBe(2);
});

it('issues and tells nothing when the issuing transaction rolls back', function (): void {
    $brand = $this->withBrand();
    $coupon = couponNoticeCoupon($brand);
    $erika = couponNoticeRecipient($brand);

    DB::beginTransaction();
    app(ActionDispatcher::class)->as(Actor::system('commerce:coupons'))
        ->dispatch(IssuePersonalCouponCodes::class, $coupon, [(string) $erika->getKey()], true);
    DB::rollBack();

    expect(CouponCode::withoutBrandScope()->where('coupon_id', $coupon->getKey())->count())->toBe(0)
        ->and(couponNoticeChannels((string) $erika->getKey()))->toBe([]);
});
