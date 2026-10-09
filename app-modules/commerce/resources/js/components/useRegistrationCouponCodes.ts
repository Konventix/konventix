import { useHttp } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, getCurrentScope, onScopeDispose, ref } from 'vue';

/** Platform's `CouponQuoteResult::toArray()`, as the preview returns it. */
export type CouponPreview = {
    ok: boolean;
    refusals: Record<string, string>;
    discountGross: string;
    totalGross: string;
};

/** Every refusal of a preview, one `CODE: reason` line each (a re-price can fail several codes at once). */
export function refusalLines(answer: CouponPreview): string {
    const entries = Object.entries(answer.refusals);

    if (entries.length === 0) {
        return trans('This code cannot be used here.');
    }

    return entries.map(([code, reason]) => `${code}: ${reason}`).join('\n');
}

/** How long a quantity edit settles before the applied codes are priced again. */
export const REQUANTIFY_DELAY_MS = 400;

/** The server's `CouponCode::normalize()`: trimmed, no inner spaces, upper case. */
export function normalizeCouponCode(raw: string): string {
    return raw.replace(/\s+/g, '').toUpperCase();
}

/**
 * The applied codes of an invoice-type registration form (coupons spec §6)
 * and their preview. A code joins the list only once the server accepted
 * it together with the ones already applied; the list is what the form
 * posts as `couponCodes[]`, and the submission re-checks it under lock.
 *
 * `useHttp().post()` rejects after a non-422 failure, so the rejection is
 * swallowed here and the callback's sentence is the answer (the
 * `useProofUpload` shape).
 */
export function useRegistrationCouponCodes(options: {
    previewUrl: () => string;
    quantity: () => number;
    inviteToken: () => string | null;
    max: number;
}) {
    const codes = ref<string[]>([]);
    const preview = ref<CouponPreview | null>(null);
    const error = ref<string | null>(null);

    const http = useHttp<
        {
            couponCodes: string[];
            quantity: number;
            inviteToken: string | null;
        },
        CouponPreview
    >({ couponCodes: [], quantity: 1, inviteToken: null });

    const processing = computed(() => http.processing);

    async function check(next: string[]): Promise<CouponPreview | null> {
        http.couponCodes = next;
        http.quantity = options.quantity();
        http.inviteToken = options.inviteToken();

        const failed = (): void => {
            error.value = trans('The code could not be checked. Try again.');
        };

        const body = await http
            .post(options.previewUrl(), {
                onError: (errors) => {
                    error.value =
                        Object.values(errors as Record<string, string>)[0] ??
                        trans('This code cannot be used here.');
                },
                onHttpException: failed,
                onNetworkError: failed,
            })
            .catch(() => undefined);

        return (body as CouponPreview | undefined) ?? null;
    }

    async function apply(raw: string): Promise<boolean> {
        const code = normalizeCouponCode(raw);
        error.value = null;

        if (code === '') {
            return false;
        }

        if (codes.value.includes(code)) {
            error.value = trans('This code is already applied.');

            return false;
        }

        if (codes.value.length >= options.max) {
            error.value = trans('At most :max codes.', {
                max: String(options.max),
            });

            return false;
        }

        const answer = await check([...codes.value, code]);

        if (answer === null) {
            return false;
        }

        if (!answer.ok) {
            error.value =
                answer.refusals[code] ??
                Object.values(answer.refusals)[0] ??
                trans('This code cannot be used here.');

            return false;
        }

        codes.value = [...codes.value, code];
        preview.value = answer;

        return true;
    }

    let requantifyTimer: ReturnType<typeof setTimeout> | null = null;

    /**
     * The quantity input belongs to the form around this component and the
     * discount depends on it (per-order amounts, unit caps), so a changed
     * number re-prices the applied codes — debounced, so typing "12" asks once.
     */
    function requantified(): void {
        if (requantifyTimer !== null) {
            clearTimeout(requantifyTimer);
        }

        requantifyTimer = setTimeout(async () => {
            requantifyTimer = null;

            if (codes.value.length === 0) {
                return;
            }

            error.value = null;
            const answer = await check(codes.value);

            if (answer === null) {
                return;
            }

            if (answer.ok) {
                preview.value = answer;

                return;
            }

            error.value = refusalLines(answer);
        }, REQUANTIFY_DELAY_MS);
    }

    if (getCurrentScope() !== undefined) {
        onScopeDispose(() => {
            if (requantifyTimer !== null) {
                clearTimeout(requantifyTimer);
            }
        });
    }

    async function remove(code: string): Promise<void> {
        codes.value = codes.value.filter((applied) => applied !== code);
        error.value = null;
        preview.value =
            codes.value.length === 0 ? null : await check(codes.value);
    }

    return { codes, preview, error, processing, apply, remove, requantified };
}
