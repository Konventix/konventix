<script setup lang="ts">
import { AlertTriangle } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import {
    AlertDialog,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatEventRange } from '@/lib/datetime';
import { nameMatches, planTransition } from '../lib/transitionConfirm';
import type { TransitionEvent } from '../lib/transitionConfirm';

/**
 * The confirmation before an event changes state (#672). Not the shared
 * `ConfirmHost`: that one answers a yes/no and has no typed input, while this
 * one has to carry two (the event's name, and Cancel's reason code), a list of
 * consequences and a warning. Built on the same `AlertDialog` parts, so it
 * keeps what the shared one gets from them: focus lands on Cancel when it
 * opens, Esc and a click outside cancel, and focus returns to the button that
 * opened it.
 *
 * Nothing here submits on Enter: the only way to confirm is to press the
 * confirm button, which stays disabled until the typed name (and the reason)
 * are in. `confirm` is emitted at most once per opening.
 */
const props = defineProps<{
    /** The transition being asked about, or null while the dialog is closed. */
    transition: string | null;
    event: TransitionEvent;
}>();

const emit = defineEmits<{
    cancel: [];
    confirm: [payload: { reason_code?: string }];
}>();

const typedName = ref('');
const reason = ref('');
let answered = false;
/** What had the focus when the dialog opened: the lifecycle button pressed. */
let opener: HTMLElement | null = null;

/** The last transition asked about, so the text does not blank while the dialog fades out. */
const shown = ref<string | null>(props.transition);

watch(
    () => props.transition,
    (transition) => {
        if (transition !== null) {
            opener =
                typeof document === 'undefined'
                    ? null
                    : (document.activeElement as HTMLElement | null);
            shown.value = transition;
            typedName.value = '';
            reason.value = '';
            answered = false;
        }
    },
);

const open = computed(() => props.transition !== null);
const plan = computed(() =>
    shown.value === null ? null : planTransition(shown.value, props.event),
);
const range = computed(() =>
    formatEventRange(
        props.event.startsAt,
        props.event.endsAt,
        props.event.timezone,
    ),
);

const canConfirm = computed(
    () =>
        plan.value !== null &&
        (!plan.value.requireName ||
            nameMatches(typedName.value, props.event.name)) &&
        (!plan.value.askReason || reason.value.trim() !== ''),
);

function confirm(): void {
    if (!canConfirm.value || answered) {
        return;
    }

    answered = true;
    emit(
        'confirm',
        plan.value?.askReason ? { reason_code: reason.value.trim() } : {},
    );
}

/**
 * There is no `AlertDialogTrigger` to hand the focus back to (the button sits
 * on the page, not in this component), so reka's own close-auto-focus has
 * nowhere to go and the focus fell to the body. Return it to the button that
 * opened the dialog, if it is still there.
 */
function restoreFocus(event: Event): void {
    event.preventDefault();

    if (opener?.isConnected) {
        opener.focus();
    }

    opener = null;
}

function onOpenChange(value: boolean): void {
    if (!value && !answered) {
        emit('cancel');
    }
}
</script>

<template>
    <AlertDialog :open="open" @update:open="onOpenChange">
        <AlertDialogContent
            v-if="plan !== null"
            data-test="transition-dialog"
            @close-auto-focus="restoreFocus"
        >
            <AlertDialogHeader>
                <AlertDialogTitle>{{ plan.title }}</AlertDialogTitle>
                <AlertDialogDescription>
                    {{ props.event.name }} · {{ range }}
                </AlertDialogDescription>
            </AlertDialogHeader>

            <Alert v-if="plan.warning !== null">
                <AlertTriangle class="size-4" />
                <AlertDescription
                    class="font-medium text-warning"
                    data-test="transition-warning"
                >
                    {{ plan.warning }}
                </AlertDescription>
            </Alert>

            <ul class="list-disc space-y-1 pl-5 text-sm">
                <li v-for="line in plan.consequences" :key="line">
                    {{ line }}
                </li>
            </ul>

            <div v-if="plan.askReason" class="grid gap-2">
                <Label for="transition-reason">{{
                    $t('Reason code for the cancellation')
                }}</Label>
                <Input
                    id="transition-reason"
                    v-model="reason"
                    maxlength="64"
                    autocomplete="off"
                    @keydown.enter.prevent
                />
            </div>

            <div v-if="plan.requireName" class="grid gap-2">
                <Label for="transition-name">{{
                    $t('Type the event’s name to confirm: :name', {
                        name: props.event.name,
                    })
                }}</Label>
                <Input
                    id="transition-name"
                    v-model="typedName"
                    autocomplete="off"
                    @keydown.enter.prevent
                />
            </div>

            <AlertDialogFooter>
                <AlertDialogCancel>{{ $t('Cancel') }}</AlertDialogCancel>
                <Button
                    :variant="plan.destructive ? 'destructive' : 'default'"
                    :disabled="!canConfirm"
                    data-test="transition-confirm"
                    @click="confirm"
                >
                    {{ plan.confirmLabel }}
                </Button>
            </AlertDialogFooter>
        </AlertDialogContent>
    </AlertDialog>
</template>
