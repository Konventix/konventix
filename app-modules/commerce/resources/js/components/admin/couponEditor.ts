import { trans } from 'laravel-vue-i18n';
import { couponTargetKindLabel } from '../../lib/labels';

// local-type: form state of the coupon editor, shared by its page and cards
export type CouponFormFields = {
    name: string;
    kind: string;
    value: string;
    combinable: boolean;
    startsAt: string;
    endsAt: string;
    minOrderGross: string;
    maxUses: number | null;
    maxUsesPerPerson: number | null;
    maxUnitsPerOrder: number | null;
    targets: Konventix.Commerce.Data.CouponEditorTargetData[];
    audiences: Konventix.Commerce.Data.CouponEditorAudienceData[];
};

/** A target or event the directory can no longer name stays listed as unknown. */
export function couponTargetDisplay(
    kind: string,
    id: string,
    label: string | null,
): string {
    return (
        label ??
        trans('Unknown (:kind · :id)', {
            kind: couponTargetKindLabel(kind),
            id,
        })
    );
}
