<script setup lang="ts">
import { computed, useId } from 'vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';

/**
 * "Who gets this place?" on the seat assignment's plan (F3c, D-RES-04): the
 * control that sits in a tapped place's details when the place is free. The
 * orga picks the person (a claim that still needs seats) and asks for the
 * existing placement dialog with this place put on the first free row — the
 * dialog and the server stay the one way a seat is assigned (`place` emits
 * the claim, the page opens `PlaceClaimDialog`). The person stays chosen
 * from one tap to the next, so one group is seated place after place. With
 * one person waiting there is nothing to choose.
 *
 * A place somebody holds, or that is not free, offers nothing: the details
 * above it already say who has it. Without `book-on-behalf` (`canPlace`) it
 * is not offered either — the table's row action is not, and the server would
 * refuse.
 */
type Claim = Pick<
    Konventix.Resources.Data.UnplacedClaimRowData,
    'id' | 'registrantName' | 'registrationId' | 'quantity'
>;

const props = defineProps<{
    claims: Claim[];
    /** The tapped place's state in the live occupancy; `undefined` while it is not known yet. */
    state: string | undefined;
    canPlace: boolean;
}>();

const claimId = defineModel<string>('claimId', { default: '' });

defineEmits<{ assign: [claimId: string] }>();

const id = useId();

const offered = computed(
    () => props.canPlace && props.state === 'free' && props.claims.length > 0,
);

/** The one person waiting, or the one chosen before. */
const target = computed(() =>
    props.claims.length === 1
        ? props.claims[0].id
        : props.claims.some((claim) => claim.id === claimId.value)
          ? claimId.value
          : '',
);

function nameOf(claim: Claim): string {
    return claim.registrantName ?? claim.registrationId;
}
</script>

<template>
    <div
        v-if="offered"
        class="flex flex-wrap items-end gap-2"
        data-test="place-assign"
    >
        <div v-if="claims.length > 1" class="flex min-w-0 flex-col gap-1">
            <Label :for="id">{{ $t('Give this place to') }}</Label>
            <NativeSelect
                :id="id"
                class="min-w-56"
                :model-value="target"
                @update:model-value="claimId = String($event ?? '')"
            >
                <option value="">{{ $t('Choose a person') }}</option>
                <option
                    v-for="claim in claims"
                    :key="claim.id"
                    :value="claim.id"
                >
                    {{ nameOf(claim) }} (×{{ claim.quantity }})
                </option>
            </NativeSelect>
        </div>
        <p v-else class="self-center text-text">
            {{ $t('For :name', { name: nameOf(claims[0]) }) }}
        </p>
        <Button
            type="button"
            :disabled="target === ''"
            data-test="assign-here"
            @click="$emit('assign', target)"
        >
            {{ $t('Assign this place…') }}
        </Button>
    </div>
</template>
