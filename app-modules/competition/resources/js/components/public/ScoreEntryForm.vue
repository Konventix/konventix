<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { store } from '@/routes/competition/score-entries';
import ProofUpload from './ProofUpload.vue';

/**
 * A leaderboard score for the viewer's own team (design §8.3). It counts
 * once the desk has verified it; a new number for the same heat replaces an
 * unverified one. The entrant is never sent — the server takes the viewer's
 * own from their roster.
 *
 * Proof: where the competition takes proofs the form carries the upload
 * control and, where one is required, waits for it (#322).
 */
const props = defineProps<{
    competition: Konventix.Competition.Data.CompetitionDetailData;
    entrantId: string | null;
}>();

const form = useForm<{
    value: string;
    heat: string;
    note: string;
    proofMediaId: string | null;
}>({
    value: '',
    heat: props.competition.heats === null ? '' : '1',
    note: '',
    proofMediaId: null,
});

useUnsavedChanges(() => form.isDirty);

// A proof still travelling must not be left behind by a Submit pressed meanwhile.
const proofUploading = ref(false);

function submit(): void {
    form.transform((data) => ({
        value: data.value.replace(',', '.'),
        heat: data.heat === '' ? null : Number(data.heat),
        note: data.note === '' ? null : data.note,
        proofMediaId: data.proofMediaId,
    })).post(store(props.competition.id).url, {
        preserveScroll: true,
        onSuccess: () => form.reset(),
    });
}
</script>

<template>
    <form
        class="flex flex-col gap-3 rounded-surfaces edge-surfaces border-border bg-surface-raised p-4 shadow-surfaces-flat"
        aria-labelledby="score-heading"
        @submit.prevent="submit"
    >
        <h2 id="score-heading" class="text-lg font-medium text-text">
            {{ $t('Submit a result') }}
        </h2>

        <div class="flex flex-wrap gap-3">
            <div class="flex flex-col gap-1">
                <Label for="score-value"
                    >{{ $t('Score')
                    }}<template v-if="props.competition.unit">
                        ({{ props.competition.unit }})</template
                    ></Label
                >
                <Input
                    id="score-value"
                    v-model="form.value"
                    inputmode="decimal"
                    class="w-40"
                    :aria-invalid="form.errors.value ? 'true' : undefined"
                    :aria-describedby="
                        form.errors.value ? 'score-value-error' : undefined
                    "
                />
                <InputError
                    id="score-value-error"
                    :message="form.errors.value"
                />
            </div>

            <div
                v-if="props.competition.heats !== null"
                class="flex flex-col gap-1"
            >
                <Label for="score-heat">{{ $t('Heat') }}</Label>
                <select
                    id="score-heat"
                    v-model="form.heat"
                    class="rounded-controls edge-controls border-input bg-surface px-3 py-2 text-sm text-text shadow-controls-flat"
                    :aria-invalid="form.errors.heat ? 'true' : undefined"
                    :aria-describedby="
                        form.errors.heat ? 'score-heat-error' : undefined
                    "
                >
                    <option
                        v-for="heat in props.competition.heats"
                        :key="heat"
                        :value="String(heat)"
                    >
                        {{ $t('Heat :heat', { heat: String(heat) }) }}
                    </option>
                </select>
                <InputError id="score-heat-error" :message="form.errors.heat" />
            </div>
        </div>

        <div class="flex flex-col gap-1">
            <Label for="score-note">{{ $t('Note (optional)') }}</Label>
            <Input id="score-note" v-model="form.note" maxlength="255" />
        </div>

        <ProofUpload
            v-if="props.competition.proofAccepted && props.entrantId"
            v-model="form.proofMediaId"
            v-model:uploading="proofUploading"
            :refused="form.errors.proofMediaId"
            :competition-id="props.competition.id"
            :entrant-id="props.entrantId"
            :required="props.competition.proofRequired"
        />
        <p
            v-if="props.competition.proofRequired"
            class="text-sm text-text-muted"
        >
            {{ $t('This tournament needs a proof image with every result.') }}
        </p>
        <InputError :message="form.errors.proofMediaId" />

        <div class="flex flex-wrap items-center gap-3">
            <Button
                type="submit"
                :disabled="
                    form.processing ||
                    proofUploading ||
                    form.value === '' ||
                    (props.competition.proofRequired &&
                        form.proofMediaId === null)
                "
            >
                {{ $t('Submit') }}
            </Button>
            <span
                v-if="form.isDirty"
                role="status"
                class="text-sm text-warning"
                >{{ $t('Unsaved changes') }}</span
            >
        </div>
    </form>
</template>
