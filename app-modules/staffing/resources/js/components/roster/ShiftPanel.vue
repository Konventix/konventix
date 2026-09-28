<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { useFormField } from '@/composables/useFormField';
import { actingShift } from '../../lib/rosterActions';
import RoleSlots from './RoleSlots.vue';

/**
 * The expanded shift (design §4.1): its roles with their chips, and the
 * lead's Edit / Publish / Cancel. Shared by the list and the timeline.
 *
 * A refusal of any action taken in this panel — `shift` (cancelled),
 * `role` (take), `assignment` (confirm, decline) — is shown once, above the
 * roles, and read out when it appears; the buttons it is about point at it.
 */
const props = defineProps<{
    shift: Konventix.Staffing.Data.RosterShiftData;
    roster: Konventix.Staffing.Data.RosterData;
}>();

const emit = defineEmits<{ edit: []; publish: []; cancel: [] }>();

const page = usePage();
const field = useFormField('action', { scope: `shift-${props.shift.id}` });

const refusal = computed(() => {
    if (actingShift.value !== props.shift.id) {
        return undefined;
    }

    const errors = page.props.errors as Record<string, string | undefined>;

    return errors.shift ?? errors.role ?? errors.assignment;
});

const describedBy = computed(() => field.describedBy(refusal.value));
const manages = computed(() => props.roster.can.manageShifts);
const cancelled = computed(() => props.shift.state === 'cancelled');
</script>

<template>
    <div class="flex flex-col gap-4 border-t border-border p-4">
        <div aria-live="polite">
            <InputError :id="field.errorId" :message="refusal" />
        </div>

        <p v-if="shift.roles.length === 0" class="text-sm text-text-muted">
            {{ $t('This shift has no roles yet.') }}
        </p>
        <RoleSlots
            v-for="role in shift.roles"
            :key="role.id"
            :role="role"
            :shift="shift"
            :roster="roster"
            :described-by="describedBy"
        />

        <div v-if="manages && !cancelled" class="flex flex-wrap gap-2">
            <Button
                type="button"
                size="sm"
                variant="outline"
                :aria-describedby="describedBy"
                @click="emit('edit')"
            >
                {{ $t('Edit') }}
            </Button>
            <Button
                v-if="shift.state === 'draft'"
                type="button"
                size="sm"
                :aria-describedby="describedBy"
                @click="emit('publish')"
            >
                {{ $t('Publish') }}
            </Button>
            <Button
                type="button"
                size="sm"
                variant="ghost"
                :aria-describedby="describedBy"
                @click="emit('cancel')"
            >
                {{ $t('Cancel shift') }}
            </Button>
        </div>
    </div>
</template>
