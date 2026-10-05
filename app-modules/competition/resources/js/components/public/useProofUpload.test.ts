import { beforeEach, describe, expect, it, vi } from 'vitest';
import { reactive, ref } from 'vue';

/**
 * `useHttp` stand-in with the real one's contract (Inertia v3, `useHttp.ts`):
 * 2xx calls `onSuccess` and resolves with the body; 422 calls `onError` and
 * resolves `undefined`; any other HTTP failure calls `onHttpException` and
 * *rejects*; a network failure calls `onNetworkError` and *rejects*;
 * `onFinish` always runs last. Whatever a callback returns changes nothing.
 */
type Outcome =
    | { kind: 'ok'; body: { proofMediaId: string } }
    | { kind: 'invalid'; errors: Record<string, string> }
    | { kind: 'http' }
    | { kind: 'network' };

type Options = {
    onSuccess?: (body: { proofMediaId: string }) => unknown;
    onError?: (errors: Record<string, string>) => unknown;
    onHttpException?: () => unknown;
    onNetworkError?: (error: Error) => unknown;
    onFinish?: () => unknown;
};

type Fake = { processing: boolean; entrant_id: unknown; file: unknown };

const server = {
    outcome: { kind: 'network' } as Outcome,
    posts: [] as unknown[],
};

vi.mock('@inertiajs/vue3', () => ({
    useHttp: (data: Record<string, unknown>) =>
        reactive({
            ...data,
            processing: false,
            async post(this: Fake, url: string, options: Options) {
                server.posts.push({
                    url,
                    entrant_id: this.entrant_id,
                    file: this.file,
                });
                this.processing = true;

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

                    if (outcome.kind === 'http') {
                        options.onHttpException?.();

                        throw new Error('HTTP 500');
                    }

                    const error = new Error('offline');
                    options.onNetworkError?.(error);

                    throw error;
                } finally {
                    this.processing = false;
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

const { useProofUpload } = await import('./useProofUpload');

const png = (name = 'scoreboard.png'): File =>
    new File(['x'], name, { type: 'image/png' });

function mounted() {
    const proofMediaId = ref<string | null>(null);
    const proof = useProofUpload({
        url: () => '/tournaments/c1/proofs',
        entrantId: () => 'e1',
        proofMediaId,
    });

    return { proofMediaId, proof };
}

describe('useProofUpload', () => {
    beforeEach(() => {
        server.posts = [];
    });

    it('attaches the returned media id and remembers the file name', async () => {
        server.outcome = { kind: 'ok', body: { proofMediaId: 'M1' } };
        const { proofMediaId, proof } = mounted();

        await proof.upload(png());

        expect(proofMediaId.value).toBe('M1');
        expect(proof.attachedName.value).toBe('scoreboard.png');
        expect(proof.error.value).toBeNull();
        expect(proof.processing.value).toBe(false);
        expect(server.posts).toHaveLength(1);
        expect(server.posts[0]).toMatchObject({
            url: '/tournaments/c1/proofs',
            entrant_id: 'e1',
        });
    });

    it('shows the first validation error and attaches nothing on a 422', async () => {
        server.outcome = {
            kind: 'invalid',
            errors: { file: 'This tournament does not take proof images.' },
        };
        const { proofMediaId, proof } = mounted();

        await proof.upload(png());

        expect(proofMediaId.value).toBeNull();
        expect(proof.attachedName.value).toBeNull();
        expect(proof.error.value).toBe(
            'This tournament does not take proof images.',
        );
    });

    it('answers a network error with a sentence and no unhandled rejection', async () => {
        server.outcome = { kind: 'network' };
        const { proofMediaId, proof } = mounted();

        await expect(proof.upload(png())).resolves.toBeUndefined();

        expect(proofMediaId.value).toBeNull();
        expect(proof.error.value).toBe(
            'The upload did not reach the server. Try again.',
        );
        expect(proof.processing.value).toBe(false);
    });

    it('answers a server failure with a sentence and no unhandled rejection', async () => {
        server.outcome = { kind: 'http' };
        const { proof } = mounted();

        await expect(proof.upload(png())).resolves.toBeUndefined();

        expect(proof.error.value).toBe(
            'The upload failed on the server. Try again.',
        );
    });

    it('refuses a file of the wrong type without sending it', async () => {
        server.outcome = { kind: 'ok', body: { proofMediaId: 'M1' } };
        const { proofMediaId, proof } = mounted();

        await proof.upload(
            new File(['x'], 'doc.pdf', { type: 'application/pdf' }),
        );

        expect(server.posts).toHaveLength(0);
        expect(proofMediaId.value).toBeNull();
        expect(proof.error.value).toMatch(/not a JPEG/);
    });

    it('removes an attachment and clears what was shown about it', async () => {
        server.outcome = { kind: 'ok', body: { proofMediaId: 'M1' } };
        const { proofMediaId, proof } = mounted();

        await proof.upload(png());
        proof.remove();

        expect(proofMediaId.value).toBeNull();
        expect(proof.attachedName.value).toBeNull();
        expect(proof.error.value).toBeNull();
    });

    it('drops a stale attachment the server refused on submit', async () => {
        server.outcome = { kind: 'ok', body: { proofMediaId: 'M1' } };
        const { proofMediaId, proof } = mounted();

        await proof.upload(png());
        proof.dropRefused();

        expect(proofMediaId.value).toBeNull();
        expect(proof.attachedName.value).toBeNull();
    });
});
