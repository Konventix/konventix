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
use Konventix\Platform\Users\UserDirectory;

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
        ->and($rows->first()->payload['url'])->toEndWith('/my/coupons');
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

it('greets without a name when the person has none', function (string $locale, string $greeting): void {
    $rendered = app(TemplateRenderer::class)->render(new SendMessageData(
        messageId: (string) Str::ulid(),
        brandId: (string) Str::ulid(),
        recipientId: (string) Str::ulid(),
        recipientEmail: 'nobody@example.test',
        recipientLocale: $locale,
        templateKey: CouponIssuedNotices::TEMPLATE,
        payload: new CouponIssuedMailData(
            recipientName: '',
            couponName: 'Summer LAN regulars',
            summary: ':percent % off',
            summaryValues: ['percent' => '15'],
            code: 'K7M2QX9TPA',
            validUntil: null,
            url: null,
        ),
        channel: Channel::Mail->value,
    ));

    expect($rendered->body)->toContain('<p>'.$greeting.'</p>')
        ->not->toContain(' ,');
})->with([
    'de' => ['de', 'Hallo,'],
    'en' => ['en', 'Hello,'],
]);

it('writes the discount for each recipient in their own locale', function (): void {
    $brand = $this->withBrand();
    $coupon = couponNoticeCoupon($brand, ['kind' => CouponKind::AmountPerUnit, 'value' => '5.00']);
    $erika = couponNoticeRecipient($brand, 'de');
    $john = couponNoticeRecipient($brand, 'en');
    $erika->forceFill(['locale' => 'de'])->save();
    $john->forceFill(['locale' => 'en'])->save();

    IssuePersonalCouponCodesJob::dispatchSync((string) $coupon->getKey(), (string) $brand->getKey(), [(string) $erika->getKey(), (string) $john->getKey()], true);

    $values = fn (User $user): array => MessageRecord::withoutBrandScope()
        ->where('recipient_id', $user->getKey())
        ->where('template_key', CouponIssuedNotices::TEMPLATE)
        ->where('channel', 'mail')
        ->sole()
        ->payload['summaryValues'];

    expect($values($erika)['amount'])->toBe('5,00')
        ->and($values($erika)['currency'])->toBe('€')
        ->and($values($john)['amount'])->toBe('5.00');
});

it('keeps notifying the rest of a batch when one recipient fails with a non-runtime error', function (): void {
    $brand = $this->withBrand();
    $coupon = couponNoticeCoupon($brand);
    $broken = couponNoticeRecipient($brand);
    $fine = couponNoticeRecipient($brand);

    // A directory that hands back an unusable name for one person: building that
    // person's payload dies with a TypeError, which is not a RuntimeException.
    app()->instance(UserDirectory::class, new class(app(UserDirectory::class), (string) $broken->getKey()) implements UserDirectory
    {
        public function __construct(private readonly UserDirectory $inner, private readonly string $brokenId) {}

        public function search(string $term, ?array $brandIds, int $limit = 10): array
        {
            return $this->inner->search($term, $brandIds, $limit);
        }

        public function namesFor(array $ids, ?array $brandIds = null): array
        {
            $names = $this->inner->namesFor($ids, $brandIds);
            $names[$this->brokenId] = ['name' => ['not', 'a string'], 'email' => 'x@example.test', 'username' => 'x'];

            return $names;
        }

        public function idsForEmails(array $emails, ?array $brandIds): array
        {
            return $this->inner->idsForEmails($emails, $brandIds);
        }

        public function handlesFor(array $ids): array
        {
            return $this->inner->handlesFor($ids);
        }
    });

    $codes = [
        CouponCode::factory()->create(['coupon_id' => $coupon->getKey(), 'brand_id' => $brand->getKey(), 'owner_user_id' => $broken->getKey(), 'code' => 'BROKEN001']),
        CouponCode::factory()->create(['coupon_id' => $coupon->getKey(), 'brand_id' => $brand->getKey(), 'owner_user_id' => $fine->getKey(), 'code' => 'FINE00001']),
    ];

    $sent = app(CouponIssuedNotices::class)->send($coupon, $codes);

    expect($sent)->toBe(1)
        ->and(couponNoticeChannels((string) $broken->getKey()))->toBe([])
        ->and(couponNoticeChannels((string) $fine->getKey()))->toBe(['in_app', 'mail']);
});

it('tells only the people a later batch gave a new code, when it also names somebody who already has one (#443)', function (): void {
    $brand = $this->withBrand();
    $coupon = couponNoticeCoupon($brand);
    $erika = couponNoticeRecipient($brand);
    $max = couponNoticeRecipient($brand);

    IssuePersonalCouponCodesJob::dispatchSync((string) $coupon->getKey(), (string) $brand->getKey(), [(string) $erika->getKey()], true);
    $erikasCode = CouponCode::withoutBrandScope()->where('coupon_id', $coupon->getKey())->sole()->code;

    // Mixed batch: Erika already holds a code, Max is new.
    IssuePersonalCouponCodesJob::dispatchSync((string) $coupon->getKey(), (string) $brand->getKey(), [(string) $erika->getKey(), (string) $max->getKey()], true);

    $codes = CouponCode::withoutBrandScope()->where('coupon_id', $coupon->getKey())->get();

    expect($codes)->toHaveCount(2)
        ->and($codes->firstWhere('owner_user_id', $erika->getKey())->code)->toBe($erikasCode)
        // One in-app and one mail row each: Erika is not told a second time.
        ->and(couponNoticeChannels((string) $erika->getKey()))->toBe(['in_app', 'mail'])
        ->and(couponNoticeChannels((string) $max->getKey()))->toBe(['in_app', 'mail'])
        ->and(MessageRecord::withoutBrandScope()->where('recipient_id', $max->getKey())->where('template_key', CouponIssuedNotices::TEMPLATE)->first()->payload['code'])
        ->toBe($codes->firstWhere('owner_user_id', $max->getKey())->code);
});
