<?php

declare(strict_types=1);

namespace Konventix\Commerce\Coupons;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Konventix\Commerce\Data\CouponIssuedMailData;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponCode;
use Konventix\Commerce\Settlement\PayerUrls;
use Konventix\Messaging\Actions\ResolveBrandTimezone;
use Konventix\Messaging\Actions\SendMessage;
use Konventix\Messaging\Data\SendMessageRequest;
use Konventix\Platform\Operators\OperatorDateTimeFormat;
use Konventix\Platform\Operators\OperatorSettings;
use Konventix\Platform\Users\UserDirectory;
use RuntimeException;

/**
 * "A code is waiting for you" (coupons spec §10, D-CPN-13): one notice per
 * newly issued personal code, through `commerce.coupons` — in-app and mail
 * unless the person turned them off, push only if they turned it on. The
 * organiser is responsible for whom they issue to (the issue screen says
 * so); the recipient's way out is the topic link in every mail footer (R1).
 *
 * `bulk: true`, because an audience issue is a fan-out (#354: the mail
 * quota's bulk share applies), and one correlation key per coupon, so the
 * message log groups the wave. A failed send is logged and skipped — the
 * code exists either way and the "My coupons" page lists it.
 */
final class CouponIssuedNotices
{
    public const string TOPIC = 'commerce.coupons';

    public const string TEMPLATE = 'commerce.coupon-issued';

    public function __construct(
        private readonly SendMessage $sendMessage,
        private readonly UserDirectory $directory,
        private readonly PayerUrls $urls,
        private readonly OperatorDateTimeFormat $dates,
        private readonly ResolveBrandTimezone $brandTimezone,
        private readonly OperatorSettings $operatorSettings,
    ) {}

    /**
     * @param  list<CouponCode>  $codes  the codes this batch created
     */
    public function send(Coupon $coupon, array $codes): int
    {
        $brandId = (string) $coupon->brand_id;
        $owners = array_values(array_filter(array_map(
            fn (CouponCode $code): ?string => $code->owner_user_id === null ? null : (string) $code->owner_user_id,
            $codes,
        )));

        if ($owners === []) {
            return 0;
        }

        $names = $this->directory->namesFor($owners, [$brandId]);

        try {
            $currency = $this->operatorSettings->currencyForBrand($brandId);
        } catch (RuntimeException) {
            $currency = 'EUR';
        }

        $summary = CouponSummary::sentence($coupon, $currency);
        $validUntil = $coupon->ends_at === null
            ? null
            : $this->dates->date($coupon->ends_at, $this->brandTimezone->handle($brandId));
        // Task 13 serves "My coupons"; until it exists the notice links nowhere.
        $url = Route::has('commerce.my.coupons.index')
            ? $this->urls->route($brandId, 'commerce.my.coupons.index')
            : null;

        $sent = 0;

        foreach ($codes as $code) {
            if ($code->owner_user_id === null) {
                continue;
            }

            $userId = (string) $code->owner_user_id;

            try {
                $this->sendMessage->handle(new SendMessageRequest(
                    recipientId: $userId,
                    templateKey: self::TEMPLATE,
                    payload: new CouponIssuedMailData(
                        recipientName: $names[$userId]['name'] ?? '',
                        couponName: $coupon->name,
                        summary: $summary['text'],
                        summaryValues: $summary['replace'],
                        code: $code->code,
                        validUntil: $validUntil,
                        url: $url,
                    ),
                    brandId: $brandId,
                    topicKey: self::TOPIC,
                    correlationKey: 'coupon:'.$coupon->getKey(),
                    bulk: true,
                ));
                $sent++;
            } catch (RuntimeException $exception) {
                Log::warning('A coupon notice could not be sent.', [
                    'coupon_id' => $coupon->getKey(),
                    'user_id' => $userId,
                    'brand_id' => $brandId,
                    'reason' => $exception->getMessage(),
                ]);
            }
        }

        return $sent;
    }
}
