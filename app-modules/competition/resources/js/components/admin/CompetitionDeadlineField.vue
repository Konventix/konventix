<script setup lang="ts">
import DateTimeField from '@/components/datetime/DateTimeField.vue';

/**
 * The board's deadline field (board design §4.3), split out of `Edit.vue`
 * rather than grown inline: the page is already at its size budget. Just a
 * `DateTimeField` with this field's own label, hint and error wiring.
 */
defineProps<{
    error?: string;
}>();

const model = defineModel<string>({ required: true });
</script>

<template>
    <DateTimeField
        id="competition-must-finish-by"
        v-model="model"
        :label="$t('Must finish by')"
        :hint="
            $t(
                'The competition board measures slack against this. Empty means the end of the event.',
            )
        "
        :error="error"
    />
</template>
