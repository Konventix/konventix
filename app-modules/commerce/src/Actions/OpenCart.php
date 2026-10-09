<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Konventix\Commerce\Actions\Concerns\ChecksPayer;
use Konventix\Commerce\Enums\CartStatus;
use Konventix\Commerce\Models\Cart;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;

/**
 * Finds a payer's open cart, or opens one (ADR-0047, Task 9). A buyer
 * Action (ADR-0015, spec §3.2): the capability is `Authenticated` and the
 * row rule is that a person opens a cart only for themselves; a system
 * actor (the registration listener's path, through
 * `PlaceRegistrationLineInCart`) may open one for the registrant. No side
 * effects beyond the cart itself.
 *
 * `brand_id` is set explicitly on the new row, never from ambient
 * `BrandContext` (ADR-0010): a queue or admin caller has no brand context
 * to fall back on.
 *
 * The partial unique index `carts_one_open_per_payer` makes a second
 * concurrent open cart for the same payer impossible — the same
 * read-then-write race `EnterCompetition`'s `entrants_one_live_per_team`
 * closes. This attempts the insert and, on a lost race, re-reads the cart
 * the other request created rather than treating the conflict as an error.
 *
 * `for()` remains as the non-dispatching doorway the existing tests and
 * in-module callers use; it only delegates to `handle()`.
 */
final class OpenCart implements AuthorizesRows, AuthorizingAction
{
    use ChecksPayer;

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActAsPayer($actor, isset($arguments[1]) ? (string) $arguments[1] : null);
    }

    public static function for(string $brandId, string $payerUserId): Cart
    {
        return app(self::class)->handle($brandId, $payerUserId);
    }

    public function handle(string $brandId, string $payerUserId): Cart
    {
        $existing = $this->findOpen($brandId, $payerUserId);

        if ($existing !== null) {
            return $existing;
        }

        return DB::transaction(function () use ($brandId, $payerUserId): Cart {
            $cart = new Cart([
                'payer_user_id' => $payerUserId,
                'status' => CartStatus::Open,
                'expires_at' => now()->addMinutes(Cart::LIFETIME_MINUTES),
            ]);
            // brand_id explicit, not ambient context (ADR-0010) — the
            // caller may have no resolved brand at all.
            $cart->brand_id = $brandId;

            try {
                $cart->save();
            } catch (QueryException $e) {
                if (str_contains($e->getMessage(), 'carts_one_open_per_payer')) {
                    return $this->findOpen($brandId, $payerUserId)
                        ?? throw $e;
                }

                throw $e;
            }

            return $cart;
        });
    }

    private function findOpen(string $brandId, string $payerUserId): ?Cart
    {
        return Cart::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('payer_user_id', $payerUserId)
            ->open()
            ->first();
    }
}
