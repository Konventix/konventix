import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';

type Body = {
    ok: boolean;
    refusals: Record<string, string>;
    discountGross: string;
    totalGross: string;
};

type Outcome =
    | { kind: 'ok'; body: Body }
    | { kind: 'invalid'; errors: Record<string, string> }
    | { kind: 'http' };

type Options = {
    onSuccess?: (body: Body) => unknown;
    onError?: (errors: Record<string, string>) => unknown;
    onHttpException?: () => unknown;
    onNetworkError?: (error: Error) => unknown;
    onFinish?: () => unknown;
};

const server = {
    outcome: { kind: 'http' } as Outcome,
    posts: [] as Array<{
        url: string;
        couponCodes: unknown;
        quantity: unknown;
    }>,
};

vi.mock('@inertiajs/vue3', () => ({
    useHttp: (data: Record<string, unknown>) =>
        reactive({
            ...data,
            processing: false,
            async post(
                this: { couponCodes: unknown; quantity: unknown },
                url: string,
                options: Options,
            ) {
                server.posts.push({
                    url,
                    couponCodes: this.couponCodes,
                    quantity: this.quantity,
                });

                try {
                    const outcome = server.outcome;

                    if (outcome.kind === 'ok') {
                        options.onSuccess?.(outcome.body);

                        return outcome.body;
                    }

                    if (outcome.kind === 'invalid') {
                        options.onError?.(outcome.errors);

                        return undefined;
                    }

                    options.onHttpException?.();

                    throw new Error('HTTP 500');
                } finally {
                    options.onFinish?.();
                }
            },
        }),
}));

vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string, replacements?: Record<string, string>) =>
        Object.entries(replacements ?? {}).reduce(
            (text, [name, value]) => text.replace(`:${name}`, value),
            key,
        ),
}));

const { REQUANTIFY_DELAY_MS, normalizeCouponCode, useRegistrationCouponCodes } =
    await import('./useRegistrationCouponCodes');

let quantityNow = 2;

function make(quantity = 2) {
    quantityNow = quantity;

    return useRegistrationCouponCodes({
        previewUrl: () => '/events/e/register/t/coupon-preview',
        quantity: () => quantityNow,
        inviteToken: () => null,
        max: 2,
    });
}

describe('useRegistrationCouponCodes', () => {
    beforeEach(() => {
        server.posts = [];
        server.outcome = { kind: 'http' };
    });

    it('normalises a typed code the way the server does', () => {
        expect(normalizeCouponCode('  early 20 ')).toBe('EARLY20');
    });

    it('applies an accepted code and keeps the preview', async () => {
        server.outcome = {
            kind: 'ok',
            body: {
                ok: true,
                refusals: {},
                discountGross: '59.50',
                totalGross: '238.00',
            },
        };
        const codes = make();

        expect(await codes.apply('early20')).toBe(true);
        expect(codes.codes.value).toEqual(['EARLY20']);
        expect(codes.preview.value?.totalGross).toBe('238.00');
        expect(server.posts[0]).toEqual({
            url: '/events/e/register/t/coupon-preview',
            couponCodes: ['EARLY20'],
            quantity: 2,
        });
    });

    it('keeps a refused code out and names the refusal', async () => {
        server.outcome = {
            kind: 'ok',
            body: {
                ok: false,
                refusals: { NOPE: 'This code is not valid.' },
                discountGross: '0.00',
                totalGross: '297.50',
            },
        };
        const codes = make();

        expect(await codes.apply('nope')).toBe(false);
        expect(codes.codes.value).toEqual([]);
        expect(codes.error.value).toBe('This code is not valid.');
    });

    it('names every refused code when a re-price fails several at once', async () => {
        vi.useFakeTimers();

        try {
            server.outcome = {
                kind: 'ok',
                body: {
                    ok: true,
                    refusals: {},
                    discountGross: '10.00',
                    totalGross: '287.50',
                },
            };
            const codes = make();
            await codes.apply('one');
            await codes.apply('two');

            server.outcome = {
                kind: 'ok',
                body: {
                    ok: false,
                    refusals: {
                        ONE: 'This code has expired.',
                        TWO: 'This code has been used up.',
                    },
                    discountGross: '0.00',
                    totalGross: '297.50',
                },
            };
            codes.requantified();
            await vi.advanceTimersByTimeAsync(REQUANTIFY_DELAY_MS + 10);

            expect(codes.error.value).toBe(
                'ONE: This code has expired.\nTWO: This code has been used up.',
            );
        } finally {
            vi.useRealTimers();
        }
    });

    it('refuses a duplicate and a code beyond the limit without asking the server', async () => {
        server.outcome = {
            kind: 'ok',
            body: {
                ok: true,
                refusals: {},
                discountGross: '1.00',
                totalGross: '2.00',
            },
        };
        const codes = make();
        await codes.apply('A1B2');
        await codes.apply('C3D4');
        const before = server.posts.length;

        expect(await codes.apply('a1b2')).toBe(false);
        expect(await codes.apply('E5F6')).toBe(false);
        expect(server.posts.length).toBe(before);
    });

    it('says the check failed when the server does not answer', async () => {
        const codes = make();

        expect(await codes.apply('EARLY20')).toBe(false);
        expect(codes.error.value).toBe(
            'The code could not be checked. Try again.',
        );
    });

    describe('when the quantity changes', () => {
        beforeEach(() => vi.useFakeTimers());
        afterEach(() => vi.useRealTimers());

        const body = (discountGross: string, totalGross: string) => ({
            kind: 'ok' as const,
            body: { ok: true, refusals: {}, discountGross, totalGross },
        });

        it('prices the applied codes again once, after the number settles', async () => {
            server.outcome = body('10.00', '100.00');
            const codes = make(1);
            await codes.apply('early20');
            server.posts = [];

            server.outcome = body('30.00', '300.00');
            quantityNow = 3;
            codes.requantified();
            quantityNow = 4;
            codes.requantified();

            await vi.advanceTimersByTimeAsync(399);
            expect(server.posts).toHaveLength(0);

            await vi.advanceTimersByTimeAsync(1);
            expect(server.posts).toHaveLength(1);
            expect(server.posts[0]).toMatchObject({
                couponCodes: ['EARLY20'],
                quantity: 4,
            });
            expect(codes.preview.value?.totalGross).toBe('300.00');
        });

        it('asks nothing while no code is applied', async () => {
            const codes = make(1);

            codes.requantified();
            await vi.advanceTimersByTimeAsync(1000);

            expect(server.posts).toHaveLength(0);
        });
    });
});
