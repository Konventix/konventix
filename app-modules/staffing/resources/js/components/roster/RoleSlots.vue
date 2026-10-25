<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import { useConfirm } from '@/composables/useConfirm';
import {
    confirm as confirmAssignment,
    decline as declineAssignment,
    giveBack as giveBackAssignment,
    release as releaseAssignment,
} from '@/routes/admin/events/staffing/assignments';
import { take } from '@/routes/admin/events/staffing/roles';
import { rosterAction } from '../../lib/rosterActions';
import AssignDialog from './AssignDialog.vue';
import AssignmentChip from './AssignmentChip.vue';

type Assignment = Konventix.Staffing.Data.RosterAssignmentData;

/**
 * One role of a shift (design §4.1): one chip per required slot, filled
 * ones first, then one per offer beyond the headcount. Every destructive
 * answer goes through `useConfirm()`, whose copy names the crew badge.
 */
const props = defineProps<{
    role: Konventix.Staffing.Data.RosterRoleData;
    shift: Konventix.Staffing.Data.RosterShiftData;
    roster: Konventix.Staffing.Data.RosterData;
    describedBy?: string;
}>();

const eventId = computed(() => props.roster.event.id);
const published = computed(() => props.shift.state === 'published');
const requiresApproval = computed(
    () =>
        props.roster.teams.find((team) => team.id === props.shift.teamId)
            ?.requiresApproval ?? false,
);

/** The server refuses a second slot on one shift, so the button is not offered. */
const holdsSlot = computed(() =>
    props.shift.roles.some((role) =>
        role.assignments.some((assignment) => assignment.mine),
    ),
);

const slots = computed<(Assignment | null)[]>(() => {
    const ordered = [
        ...props.role.assignments.filter((a) => a.state === 'accepted'),
        ...props.role.assignments.filter((a) => a.state === 'offered'),
    ];
    const count = Math.max(props.role.requiredHeadcount, ordered.length);

    return Array.from({ length: count }, (_, index) => ordered[index] ?? null);
});

/** Only the first open slot carries the buttons; the rest just say "Open". */
const firstOpen = computed(() => slots.value.indexOf(null));

const canTake = computed(
    () =>
        props.roster.can.claimOwnShifts && published.value && !holdsSlot.value,
);
const canAssign = computed(
    () => props.roster.can.manageAssignments && published.value,
);

const assigning = ref(false);

const ask = useConfirm();

function nameOf(assignment: Assignment): string {
    return (
        assignment.displayName ?? assignment.username ?? trans('Unnamed member')
    );
}

function post(url: string): void {
    rosterAction(props.shift.id, url);
}

function onTake(): void {
    post(take({ event: eventId.value, role: props.role.id }).url);
}

async function onGiveBack(assignment: Assignment): Promise<void> {
    if (
        !(await ask({
            title: trans('Give this shift back?'),
            body: trans(
                'Giving the shift back revokes the crew badge for this shift.',
            ),
            confirmLabel: trans('Give back'),
            cancelLabel: trans('Keep'),
            destructive: true,
        }))
    ) {
        return;
    }

    post(
        giveBackAssignment({
            event: eventId.value,
            assignment: assignment.id,
        }).url,
    );
}

function onWithdraw(assignment: Assignment): void {
    post(
        giveBackAssignment({ event: eventId.value, assignment: assignment.id })
            .url,
    );
}

async function onRelease(assignment: Assignment): Promise<void> {
    if (
        !(await ask({
            title: trans('Release :name from this shift?', {
                name: nameOf(assignment),
            }),
            body: trans('Releasing revokes the crew badge for this shift.'),
            confirmLabel: trans('Release from shift'),
            cancelLabel: trans('Keep'),
            destructive: true,
        }))
    ) {
        return;
    }

    post(
        releaseAssignment({
            event: eventId.value,
            assignment: assignment.id,
        }).url,
    );
}

function onConfirm(assignment: Assignment): void {
    post(
        confirmAssignment({ event: eventId.value, assignment: assignment.id })
            .url,
    );
}

async function onDecline(assignment: Assignment): Promise<void> {
    if (
        !(await ask({
            title: trans('Decline :name’s request?', {
                name: nameOf(assignment),
            }),
            body: trans(
                'They are not put on this shift. No crew badge was issued for a request, so none is revoked.',
            ),
            confirmLabel: trans('Decline'),
            cancelLabel: trans('Keep'),
            destructive: true,
        }))
    ) {
        return;
    }

    post(
        declineAssignment({
            event: eventId.value,
            assignment: assignment.id,
        }).url,
    );
}
</script>

<template>
    <div class="flex flex-col gap-2">
        <h4 class="text-sm font-medium">
            {{ role.name }}
            <span class="font-normal text-text-muted">
                ·
                {{ $t('badge role :role', { role: role.admissionRole }) }}
            </span>
        </h4>
        <ul class="flex flex-wrap gap-2">
            <AssignmentChip
                v-for="(assignment, index) in slots"
                :key="assignment?.id ?? `open-${index}`"
                :assignment="assignment"
                :can-give-back="roster.can.claimOwnShifts"
                :can-manage="roster.can.manageAssignments"
                :can-take="index === firstOpen && canTake"
                :can-assign="index === firstOpen && canAssign"
                :requires-approval="requiresApproval"
                :described-by="describedBy"
                @take="onTake"
                @assign="assigning = true"
                @give-back="assignment && onGiveBack(assignment)"
                @withdraw="assignment && onWithdraw(assignment)"
                @release="assignment && onRelease(assignment)"
                @confirm="assignment && onConfirm(assignment)"
                @decline="assignment && onDecline(assignment)"
            />
        </ul>
        <AssignDialog
            v-if="canAssign"
            v-model:open="assigning"
            :event-id="eventId"
            :shift-id="shift.id"
            :role="role"
        />
    </div>
</template>
