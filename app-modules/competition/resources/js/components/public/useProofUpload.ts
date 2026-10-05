import { useHttp } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import type { Ref } from 'vue';
import { refuseProofFile } from './proofFile';

/**
 * The state and the requests behind `ProofUpload.vue` (#322), kept out of the
 * component so they are testable without a DOM or Vue's compiler: the file
 * goes to the proof endpoint the moment it is chosen, and the media id that
 * comes back lands in `proofMediaId`, the model the surrounding form submits.
 *
 * `useHttp().post()` rejects on a network error and on a non-422 HTTP
 * failure *after* calling the matching callback, and a callback's `false`
 * return does not stop that; so the rejection is swallowed here, once, and
 * the sentence the callback set is the whole answer.
 *
 * `url` and `entrantId` are read at upload time so a prop that changes is
 * honoured; the route itself is the component's to pass in (Wayfinder's
 * output is not available to a plain Vitest run).
 */
export function useProofUpload(options: {
    url: () => string;
    entrantId: () => string;
    proofMediaId: Ref<string | null>;
}) {
    const error = ref<string | null>(null);
    const attachedName = ref<string | null>(null);

    const http = useHttp<
        { entrant_id: string; file: File | null },
        { proofMediaId: string }
    >({ entrant_id: options.entrantId(), file: null });

    const processing = computed(() => http.processing);

    async function upload(file: File): Promise<void> {
        error.value = refuseProofFile(file);

        if (error.value !== null) {
            return;
        }

        http.entrant_id = options.entrantId();
        http.file = file;

        await http
            .post(options.url(), {
                onSuccess: (response) => {
                    options.proofMediaId.value = response.proofMediaId;
                    attachedName.value = file.name;
                },
                onError: (errors) => {
                    const first = Object.values(
                        errors as Record<string, string>,
                    )[0];

                    error.value = first ?? trans('The upload was refused.');
                },
                onNetworkError: () => {
                    error.value = trans(
                        'The upload did not reach the server. Try again.',
                    );
                },
                onHttpException: () => {
                    error.value = trans(
                        'The upload failed on the server. Try again.',
                    );
                },
                onFinish: () => {
                    http.file = null;
                },
            })
            .catch(() => undefined);
    }

    /** Drops the attachment: the form submits no proof until another is uploaded. */
    function remove(): void {
        options.proofMediaId.value = null;
        attachedName.value = null;
        error.value = null;
    }

    /**
     * The server refused the attached proof when the report was submitted
     * (its own message is shown by the form): the "attached" state is stale.
     */
    function dropRefused(): void {
        options.proofMediaId.value = null;
        attachedName.value = null;
    }

    return { error, attachedName, processing, upload, remove, dropRefused };
}
