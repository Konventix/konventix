<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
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
import ConfirmDialog from './ConfirmDialog.vue';

type Assignment = Konventix.Staffing.Data.RosterAssignmentData;

/**
 * One role of a shift (design §4.1): one chip per required slot, filled
 * ones first, then one per offer beyond the headcount. Every destructive
 * answer goes through `ConfirmDialog`, whose copy names the crew badge.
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

type Pending = {
    title: string;
    description: string;
    confirmLabel: string;
    run: () => void;
};

const pending = ref<Pending | null>(null);
const confirming = ref(false);

function ask(next: Pending): void {
    pending.value = next;
    confirming.value = true;
}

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

function onGiveBack(assignment: Assignment): void {
    ask({
        title: trans('Give this shift back?'),
        description: trans(
            'Giving the shift back revokes your crew badge for this event.',
        ),
        confirmLabel: trans('Give back'),
        run: () =>
            post(
                giveBackAssignment({
                    event: eventId.value,
                    assignment: assignment.id,
                }).url,
            ),
    });
}

function onWithdraw(assignment: Assignment): void {
    post(
        giveBackAssignment({ event: eventId.value, assignment: assignment.id })
            .url,
    );
}

function onRelease(assignment: Assignment): void {
    ask({
        title: trans('Release :name from this shift?', {
            name: nameOf(assignment),
        }),
        description: trans(
            'Releasing revokes their crew badge for this event if it was their only shift.',
        ),
        confirmLabel: trans('Release'),
        run: () =>
            post(
                releaseAssignment({
                    event: eventId.value,
                    assignment: assignment.id,
                }).url,
            ),
    });
}

function onConfirm(assignment: Assignment): void {
    post(
        confirmAssignment({ event: eventId.value, assignment: assignment.id })
            .url,
    );
}

function onDecline(assignment: Assignment): void {
    ask({
        title: trans('Decline :name’s request?', { name: nameOf(assignment) }),
        description: trans(
            'They are not put on this shift. No crew badge was issued for a request, so none is revoked.',
        ),
        confirmLabel: trans('Decline'),
        run: () =>
            post(
                declineAssignment({
                    event: eventId.value,
                    assignment: assignment.id,
                }).url,
            ),
    });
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

        <ConfirmDialog
            v-model:open="confirming"
            :title="pending?.title ?? ''"
            :description="pending?.description ?? ''"
            :confirm-label="pending?.confirmLabel ?? ''"
            @confirm="pending?.run()"
        />
        <AssignDialog
            v-if="canAssign"
            v-model:open="assigning"
            :event-id="eventId"
            :shift-id="shift.id"
            :role="role"
        />
    </div>
</template>
