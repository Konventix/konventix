<?php

declare(strict_types=1);

namespace Konventix\Commerce\Search;

use Illuminate\Support\Str;
use Konventix\Commerce\Enums\CouponStatus;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Queries\CouponsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Search\LikeTerm;
use Konventix\Platform\Search\SearchRequest;
use Konventix\Platform\Search\SearchResult;
use Konventix\Platform\Search\SearchSource;

/**
 * Coupons in the console search (#677): by name, read through the coupon
 * list's `CouponsQuery` (`commerce.manage-coupons`), archived ones left out as
 * the list leaves them. A hit shows the name, the redemptions against the
 * limit and the status, as the list does; the discount's wording needs the
 * brand's currency settings and stays on the list. With an event picked the
 * list's event filter applies: coupons aimed at that event.
 */
final class CouponSearchSource implements SearchSource
{
    public function module(): string
    {
        return 'commerce';
    }

    public function type(): string
    {
        return 'coupon';
    }

    public function query(): string
    {
        return CouponsQuery::class;
    }

    public function results(Actor $actor, SearchRequest $request): array
    {
        $rows = LikeTerm::containsOrKey(
            app(ActionDispatcher::class)->as($actor)->query(CouponsQuery::class, $request->brandIds, null, $request->eventId),
            $request->term,
            ['coupons.name'],
        )
            ->orderBy('coupons.name')
            ->limit($request->limit)
            ->get();

        $now = now();
        $label = __('Coupons');
        $results = [];

        /** @var Coupon $coupon */
        foreach ($rows as $coupon) {
            $status = CouponStatus::of($coupon, $now);
            $uses = (int) $coupon->getAttribute('uses_count');

            $results[] = new SearchResult(
                id: (string) $coupon->getKey(),
                type: $this->type(),
                typeLabel: $label,
                title: $coupon->name,
                url: route('admin.coupons.edit', $coupon->getKey(), absolute: false),
                subtitle: BrandLabel::subtitle([$coupon->max_uses === null ? (string) $uses : "{$uses} / {$coupon->max_uses}"], (string) $coupon->brand_id),
                badge: $this->statusLabel($status),
                badgeState: match ($status) {
                    CouponStatus::Active => SearchResult::STATE_OK,
                    CouponStatus::Scheduled => SearchResult::STATE_WARNING,
                    CouponStatus::Expired, CouponStatus::SwitchedOff, CouponStatus::Archived => null,
                },
                exact: $coupon->getKey() === Str::lower($request->term),
            );
        }

        return $results;
    }

    private function statusLabel(CouponStatus $status): string
    {
        return match ($status) {
            CouponStatus::Active => __('Active'),
            CouponStatus::Scheduled => __('Scheduled'),
            CouponStatus::Expired => __('Expired'),
            CouponStatus::SwitchedOff => __('Switched off'),
            CouponStatus::Archived => __('Archived'),
        };
    }
}
