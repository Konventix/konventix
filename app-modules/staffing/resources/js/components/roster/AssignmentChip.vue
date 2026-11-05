<script setup lang="ts">
import { computed } from 'vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';

/**
 * One slot of a role (design §4.1). Filled: the person — display name with
 * the handle beside it, never an email (ADR-0065) — and what the viewer may
 * do with the row. Empty: "Open", and on the role's first open slot the
 * ways to fill it. The parent decides what is allowed; the chip only offers
 * it and says which button was pressed. A long name or handle breaks inside
 * the word and the chip never grows past its row, so the panel of a phone
 * does not scroll sideways (#674).
 */
const props = defineProps<{
    assignment: Konventix.Staffing.Data.RosterAssignmentData | null;
    /** The viewer may give back their own chip. */
    canGiveBack: boolean;
    /** The viewer may confirm, decline and release chips, their own included. */
    canManage: boolean;
    /** Show "Take this" / "Request" on this empty slot. */
    canTake: boolean;
    /** Show "Assign" on this empty slot. */
    canAssign: boolean;
    /** Approval team: taking a slot is a request a lead confirms. */
    requiresApproval: boolean;
    /** The panel's refusal, when there is one (`useFormField`). */
    describedBy?: string;
}>();

const emit = defineEmits<{
    take: [];
    assign: [];
    giveBack: [];
    withdraw: [];
    release: [];
    confirm: [];
    decline: [];
}>();

const offered = computed(() => props.assignment?.state === 'offered');
</script>

<template>
    <li
        class="flex max-w-full flex-wrap items-center gap-2 rounded-md border px-2 py-1 text-sm"
        :class="
            assignment === null
                ? 'border-dashed border-border text-text-muted'
                : offered
                  ? 'border-warning'
                  : 'border-border'
        "
    >
        <template v-if="assignment !== null">
            <span
                class="min-w-0 font-medium [overflow-wrap:anywhere] text-text"
            >
                {{ assignment.displayName ?? $t('Unnamed member') }}
            </span>
            <span
                v-if="assignment.username"
                class="min-w-0 [overflow-wrap:anywhere] text-text-muted"
            >
                @{{ assignment.username }}
            </span>
            <Badge v-if="offered" variant="outline" class="border-warning">
                {{ $t('Requested') }}
            </Badge>
            <Badge v-if="assignment.mine" variant="secondary">
                {{ $t('You') }}
            </Badge>

            <template v-if="assignment.mine && canGiveBack">
                <Button
                    v-if="offered"
                    type="button"
                    size="sm"
                    variant="ghost"
                    :aria-describedby="describedBy"
                    @click="emit('withdraw')"
                >
                    {{ $t('Withdraw request') }}
                </Button>
                <Button
                    v-else
                    type="button"
                    size="sm"
                    variant="ghost"
                    :aria-describedby="describedBy"
                    @click="emit('giveBack')"
                >
                    {{ $t('Give back') }}
                </Button>
            </template>
            <template v-else-if="canManage">
                <template v-if="offered">
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        :aria-describedby="describedBy"
                        @click="emit('confirm')"
                    >
                        {{ $t('Confirm') }}
                    </Button>
                    <Button
                        type="button"
                        size="sm"
                        variant="ghost"
                        :aria-describedby="describedBy"
                        @click="emit('decline')"
                    >
                        {{ $t('Decline') }}
                    </Button>
                </template>
                <Button
                    v-else
                    type="button"
                    size="sm"
                    variant="ghost"
                    :aria-describedby="describedBy"
                    @click="emit('release')"
                >
                    {{ $t('Release from shift') }}
                </Button>
            </template>
        </template>

        <template v-else>
            <span>{{ $t('Open') }}</span>
            <Button
                v-if="canTake"
                type="button"
                size="sm"
                variant="outline"
                :aria-describedby="describedBy"
                @click="emit('take')"
            >
                {{ requiresApproval ? $t('Request') : $t('Take this') }}
            </Button>
            <Button
                v-if="canAssign"
                type="button"
                size="sm"
                variant="outline"
                :aria-describedby="describedBy"
                @click="emit('assign')"
            >
                {{ $t('Assign') }}
            </Button>
        </template>
    </li>
</template>
