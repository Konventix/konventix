<script setup lang="ts">
import { nextTick, ref, useId, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { store } from '@/routes/competition/proofs';
import { ACCEPT_ATTRIBUTE } from './proofFile';
import { useProofUpload } from './useProofUpload';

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
    /** The form's own error for the proof (`errors.proofMediaId`), when the server refused it on submit. */
    refused?: string;
}>();

const proofMediaId = defineModel<string | null>({ required: true });
/** True while a file is on its way: the surrounding form holds its submit button. */
const uploading = defineModel<boolean>('uploading', { default: false });

const inputId = useId();
const errorId = `${inputId}-error`;
const fileInput = ref<HTMLInputElement | null>(null);
const removeButton = ref<InstanceType<typeof Button> | null>(null);

const proof = useProofUpload({
    url: () => store(props.competitionId).url,
    entrantId: () => props.entrantId,
    proofMediaId,
});
const { error, attachedName, processing } = proof;

watch(processing, (value) => (uploading.value = value), { immediate: true });

// The server refused the attached proof on submit: it is no longer attached.
watch(
    () => props.refused,
    (message) => {
        if (message && proofMediaId.value !== null) {
            proof.dropRefused();
        }
    },
);

async function pick(event: Event): Promise<void> {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0] ?? null;

    if (file === null) {
        return;
    }

    await proof.upload(file);
    input.value = '';

    // The control that was focused is gone (attached) or was disabled (still
    // waiting for a file): put the focus on what the person can use next.
    await nextTick();

    if (proofMediaId.value !== null) {
        removeButton.value?.$el.focus();
    } else {
        fileInput.value?.focus();
    }
}

async function remove(): Promise<void> {
    proof.remove();

    await nextTick();
    fileInput.value?.focus();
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
                ref="fileInput"
                type="file"
                :accept="ACCEPT_ATTRIBUTE"
                class="text-sm"
                :disabled="processing"
                :aria-describedby="`${inputId}-hint ${errorId}`"
                :aria-invalid="error || props.refused ? 'true' : undefined"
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
            <Button
                ref="removeButton"
                type="button"
                variant="outline"
                size="sm"
                @click="remove"
            >
                {{ $t('Remove proof image') }}
            </Button>
        </div>

        <!-- Always rendered, so a screen reader announces the text that changes inside. -->
        <p role="status" class="text-sm text-text-muted">
            <template v-if="processing">{{ $t('Uploading…') }}</template>
            <template v-else-if="proofMediaId !== null">{{
                $t('Attached: :file', { file: attachedName ?? '' })
            }}</template>
        </p>
        <InputError :id="errorId" :message="error ?? undefined" role="alert" />
    </div>
</template>
