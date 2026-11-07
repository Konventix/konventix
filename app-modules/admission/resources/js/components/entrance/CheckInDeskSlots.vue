<script setup lang="ts">
import { resolveRegisteredComponent } from '@/lib/moduleComponents';

/**
 * Other modules' panels for the check-in desk (`admission.entrance.check-in`
 * UI slot, ADR-0003), told which guest the desk has selected. Admission knows
 * nothing of what a panel shows and renders nothing for a slot nobody fills.
 */
defineProps<{
    slots: {
        module: string;
        component: string;
        props: Record<string, unknown>;
    }[];
    selectedGuest: { admissionId: string; name: string } | null;
}>();
</script>

<template>
    <template v-for="slot in slots" :key="`${slot.module}-${slot.component}`">
        <component
            :is="resolveRegisteredComponent(slot.component)"
            v-if="resolveRegisteredComponent(slot.component)"
            v-bind="slot.props"
            :subject-ids="
                selectedGuest === null ? [] : [selectedGuest.admissionId]
            "
            :subject-names="
                selectedGuest === null
                    ? {}
                    : {
                          [selectedGuest.admissionId]: selectedGuest.name,
                      }
            "
            :heading="$t('Seat of the guest')"
        />
    </template>
</template>
