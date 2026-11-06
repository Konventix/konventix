<?php

declare(strict_types=1);

namespace Konventix\Commerce\Search;

use Konventix\Commerce\Models\CouponCode;
use Konventix\Commerce\Queries\CouponCodeSearchQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Search\LikeTerm;
use Konventix\Platform\Search\SearchRequest;
use Konventix\Platform\Search\SearchResult;
use Konventix\Platform\Search\SearchSource;

/**
 * Coupon codes in the console search (#677): the code list's match (the code,
 * typed in any case and without spaces) across coupons, behind
 * `commerce.manage-coupons` through `CouponCodeSearchQuery`. A hit shows the
 * code, the coupon it belongs to, the redemptions against its limit and
 * whether it is switched off, and opens that coupon's code list filtered to
 * it. The code list also names the owner of a personal code. The search does
 * not: it says only that the code is personal, and no account id, name or
 * address leaves the row, so the row is not `personal` data. Codes are
 * matched by the code alone, never by the owner, as on the list. A code
 * belongs to a coupon, so an event pick narrows it with the coupon list's
 * event filter.
 */
final class CouponCodeSearchSource implements SearchSource
{
    public function module(): string
    {
        return 'commerce';
    }

    public function type(): string
    {
        return 'coupon-code';
    }

    public function query(): string
    {
        return CouponCodeSearchQuery::class;
    }

    public function results(Actor $actor, SearchRequest $request): array
    {
        // The list's reading of the box: upper case, whitespace dropped.
        $typed = mb_strtoupper((string) preg_replace('/\s+/u', '', $request->term));

        if ($typed === '') {
            return [];
        }

        $rows = app(ActionDispatcher::class)->as($actor)
            ->query(CouponCodeSearchQuery::class, $request->brandIds, $request->eventId)
            ->where('coupon_codes.code', 'like', '%'.LikeTerm::escape($typed).'%')
            ->orderBy('coupon_codes.code')
            ->limit($request->limit)
            ->get();

        $label = __('Coupon codes');
        $results = [];

        /** @var CouponCode $code */
        foreach ($rows as $code) {
            $uses = (int) $code->getAttribute('uses_count');
            $disabled = $code->disabled_at !== null;

            $results[] = new SearchResult(
                id: (string) $code->getKey(),
                type: $this->type(),
                typeLabel: $label,
                title: $code->code,
                url: route('admin.coupons.codes.index', ['coupon' => $code->coupon_id, 'search' => $code->code], absolute: false),
                subtitle: BrandLabel::subtitle([
                    (string) $code->getAttribute('coupon_name'),
                    $code->max_uses === null ? (string) $uses : "{$uses} / {$code->max_uses}",
                ], (string) $code->brand_id),
                badge: $disabled ? $this->switchedOff() : null,
                snippet: $code->owner_user_id === null ? null : $this->personalCode(),
                exact: $code->code === $typed,
            );
        }

        return $results;
    }

    private function switchedOff(): string
    {
        return __('Switched off');
    }

    private function personalCode(): string
    {
        return __('Personal code');
    }
}
