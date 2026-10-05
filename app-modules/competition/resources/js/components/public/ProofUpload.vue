<script setup lang="ts">
import { useHttp } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { ref, useId } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { store } from '@/routes/competition/proofs';
import { ACCEPT_ATTRIBUTE, refuseProofFile } from './proofFile';

/**
 * The proof image of a result (design §8.7, #322): the file goes to
 * `competition.proofs.store` the moment it is chosen — that endpoint refuses
 * a competition without proofs *before* a byte is stored — and the returned
 * media id is what the surrounding form submits as `proofMediaId`. The proof
 * is protected media: only the two teams and the desk can open it.
 *
 * A removed attachment leaves its upload behind as an unreferenced, still
 * protected item; there is no sweep for those yet.
 */
const props = defineProps<{
    competitionId: string;
    entrantId: string;
    required: boolean;
}>();

const proofMediaId = defineModel<string | null>({ required: true });

const inputId = useId();
const error = ref<string | null>(null);
const attachedName = ref<string | null>(null);

const upload = useHttp<
    { entrant_id: string; file: File | null },
    { proofMediaId: string }
>({ entrant_id: props.entrantId, file: null });

function pick(event: Event): void {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0] ?? null;

    if (file === null) {
        return;
    }

    error.value = refuseProofFile(file);

    if (error.value !== null) {
        input.value = '';

        return;
    }

    upload.entrant_id = props.entrantId;
    upload.file = file;

    upload.post(store(props.competitionId).url, {
        onSuccess: (response) => {
            proofMediaId.value = response.proofMediaId;
            attachedName.value = file.name;
        },
        onError: (errors) => {
            const first = Object.values(errors as Record<string, string>)[0];

            error.value = first ?? trans('The upload was refused.');
        },
        onNetworkError: () => {
            error.value = trans(
                'The upload did not reach the server. Try again.',
            );

            return false;
        },
        onHttpException: () => {
            error.value = trans('The upload failed on the server. Try again.');

            return false;
        },
        onFinish: () => {
            upload.file = null;
            input.value = '';
        },
    });
}

function remove(): void {
    proofMediaId.value = null;
    attachedName.value = null;
    error.value = null;
}
</script>

<template>
    <div class="flex flex-col gap-1">
        <Label :for="inputId">{{
            props.required
                ? $t('Proof image (required)')
                : $t('Proof image (optional)')
        }}</Label>

        <template v-if="proofMediaId === null">
            <input
                :id="inputId"
                type="file"
                :accept="ACCEPT_ATTRIBUTE"
                class="text-sm"
                :disabled="upload.processing"
                :aria-describedby="`${inputId}-hint`"
                :aria-invalid="error ? 'true' : undefined"
                @change="pick"
            />
            <p :id="`${inputId}-hint`" class="text-sm text-text-muted">
                {{
                    $t(
                        'Screenshot as JPEG, PNG, GIF or WebP, up to 8 MB. Only the two teams and the organizers can see it.',
                    )
                }}
            </p>
        </template>

        <div v-else class="flex flex-wrap items-center gap-2 text-sm text-text">
            <span role="status">{{
                $t('Attached: :file', { file: attachedName ?? '' })
            }}</span>
            <Button type="button" variant="outline" size="sm" @click="remove">
                {{ $t('Remove proof image') }}
            </Button>
        </div>

        <p
            v-if="upload.processing"
            role="status"
            class="text-sm text-text-muted"
        >
            {{ $t('Uploading…') }}
        </p>
        <InputError :message="error ?? undefined" role="alert" />
    </div>
</template>
