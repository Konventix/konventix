<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Commerce\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Commerce\Data\CouponAudienceData;
use Konventix\Commerce\Data\CouponTargetData;
use Konventix\Commerce\Data\SaveCouponData;
use Konventix\Commerce\Enums\CouponKind;
use Konventix\Commerce\Enums\CouponRedemptionState;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Events\CommerceActionRecorded;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponAudience;
use Konventix\Commerce\Models\CouponTarget;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Scopes\BrandScope;
use Konventix\Platform\Targets\TargetDirectory;

/**
 * Creates or changes a coupon with its targets and audience (coupons spec
 * §4, §9). Targets and audience are replaced as a whole — the editor sends
 * the full list.
 *
 * A target or audience event must be one Platform's `TargetDirectory` offers
 * for this brand, so a coupon never points at another brand's things — or one
 * the coupon already had: a deleted event or product stays on the coupon
 * until somebody removes it (spec §9), and saving it unchanged must not fail.
 *
 * Per kind (spec §4, §5): a percentage lies in (0, 100]; an amount is more
 * than zero; a target price may be zero; only `target_price`, `percent` and
 * `amount_per_unit` carry a unit cap.
 */
final class SaveCoupon implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;

    public function __construct(private readonly TargetDirectory $targets) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageCoupons;
    }

    /**
     * The brand (argument 0) must be in the console scope, and an existing
     * coupon (argument 1) must belong to that very brand.
     */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $brand = $arguments[0] ?? null;
        $coupon = $arguments[1] ?? null;

        if (! $brand instanceof Brand || ! $this->mayActOnBrand($actor, (string) $brand->getKey())) {
            return false;
        }

        return $coupon === null
            || ($this->mayActOnRows($actor, [$coupon])
                && (string) ($coupon->getAttributes()['brand_id'] ?? '') === (string) $brand->getKey());
    }

    public function handle(Brand $brand, ?Coupon $coupon, SaveCouponData $data): Coupon
    {
        return DB::transaction(function () use ($brand, $coupon, $data): Coupon {
            $this->guardValue($data);
            $this->guardSpent($coupon, $data);
            $this->guardTargets($brand, $coupon, $data);

            $model = $coupon ?? new Coupon;

            $model->forceFill([
                'brand_id' => $coupon === null ? $brand->getKey() : $model->brand_id,
                'name' => $data->name,
                'kind' => $data->kind,
                'value' => $data->value,
                'combinable' => $data->combinable,
                'starts_at' => $data->startsAtInstant(),
                'ends_at' => $data->endsAtInstant(),
                'min_order_gross' => $data->minOrderGross,
                'max_uses' => $data->maxUses,
                'max_uses_per_person' => $data->maxUsesPerPerson,
                'max_units_per_order' => $data->maxUnitsPerOrder,
            ])->save();

            $this->syncTargets($model, $data->targets);
            $this->syncAudiences($model, $data->audiences);
            CommerceActionRecorded::dispatch('commerce.coupon.saved', (string) $model->getKey(), (string) $model->brand_id, ['created' => $coupon === null]);

            return $model->refresh();
        });
    }

    private function guardValue(SaveCouponData $data): void
    {
        $errors = [];

        if ($data->kind === CouponKind::Percent
            && (bccomp($this->numeric($data->value), '0', 2) <= 0 || bccomp($this->numeric($data->value), '100', 2) > 0)) {
            $errors['value'] = __('A percentage lies above 0 and at most 100.');
        }

        if (in_array($data->kind, [CouponKind::AmountPerUnit, CouponKind::AmountPerOrder], true)
            && bccomp($this->numeric($data->value), '0', 2) <= 0) {
            $errors['value'] = __('The amount must be more than zero.');
        }

        if ($data->kind === CouponKind::AmountPerOrder && $data->maxUnitsPerOrder !== null) {
            $errors['maxUnitsPerOrder'] = __('An amount off the order has no unit limit.');
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * A coupon with spent redemptions keeps its kind and value: the books
     * already carry the discount it granted. Names, dates, limits and
     * targets stay editable.
     */
    private function guardSpent(?Coupon $coupon, SaveCouponData $data): void
    {
        if ($coupon === null) {
            return;
        }

        $changed = $data->kind !== $coupon->kind || bccomp($this->numeric($data->value), $this->numeric((string) $coupon->value), 2) !== 0;

        if ($changed && $coupon->redemptions()->withoutGlobalScope(BrandScope::class)->where('state', CouponRedemptionState::Spent)->exists()) {
            throw ValidationException::withMessages(['value' => __('A coupon that has been spent keeps its kind and value. Create a new coupon instead.')]);
        }
    }

    private function guardTargets(Brand $brand, ?Coupon $coupon, SaveCouponData $data): void
    {
        $known = [];

        foreach ($this->targets->optionsFor((string) $brand->getKey()) as $option) {
            $known[$option->kind.'|'.$option->id] = true;
        }

        if ($coupon !== null) {
            foreach (CouponTarget::withoutBrandScope()->where('coupon_id', $coupon->getKey())->get() as $existing) {
                $known[$existing->kind->value.'|'.$existing->target_id] = true;
            }

            foreach (CouponAudience::withoutBrandScope()->where('coupon_id', $coupon->getKey())->get() as $existing) {
                $known['event|'.$existing->event_id] = true;
            }
        }

        $errors = [];

        foreach ($data->targets as $index => $target) {
            if (! isset($known[$target->kind->value.'|'.$target->targetId])) {
                $errors["targets.{$index}.targetId"] = __('Pick something this brand sells.');
            }
        }

        foreach ($data->audiences as $index => $audience) {
            if (! isset($known['event|'.$audience->eventId])) {
                $errors["audiences.{$index}.eventId"] = __('Pick an event of this brand.');
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @param  list<CouponTargetData>  $targets
     */
    private function syncTargets(Coupon $coupon, array $targets): void
    {
        CouponTarget::withoutBrandScope()->where('coupon_id', $coupon->getKey())->delete();

        $seen = [];

        foreach ($targets as $target) {
            $key = $target->kind->value.'|'.$target->targetId;

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;

            (new CouponTarget)->forceFill([
                'brand_id' => $coupon->brand_id,
                'coupon_id' => $coupon->getKey(),
                'kind' => $target->kind,
                'target_id' => $target->targetId,
            ])->save();
        }
    }

    /**
     * @param  list<CouponAudienceData>  $audiences
     */
    private function syncAudiences(Coupon $coupon, array $audiences): void
    {
        CouponAudience::withoutBrandScope()->where('coupon_id', $coupon->getKey())->delete();

        $seen = [];

        foreach ($audiences as $audience) {
            $key = $audience->rule->value.'|'.$audience->eventId;

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;

            (new CouponAudience)->forceFill([
                'brand_id' => $coupon->brand_id,
                'coupon_id' => $coupon->getKey(),
                'rule' => $audience->rule,
                'event_id' => $audience->eventId,
            ])->save();
        }
    }

    /**
     * @return numeric-string
     */
    private function numeric(string $value): string
    {
        return is_numeric($value) ? $value : '0';
    }
}
