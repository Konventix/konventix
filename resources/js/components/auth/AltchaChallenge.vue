<script setup lang="ts">
/**
 * The ALTCHA proof-of-work widget for a form (#770): sign-up always, sign-in
 * only once the server says a challenge is due.
 *
 * Self-contained on purpose: a form drops `<AltchaChallenge purpose="…" />`
 * between its fields and its button and wires nothing else. It reads the
 * page's `altchaRequired` (the server's answer: the sign-up switch, or three
 * failed sign-ins for this IP or address) and `errors.altcha` (the server's
 * refusal, which also shows it on a login page that did not know it was due).
 *
 * - The widget starts by itself (`auto="onload"`), solves in workers, and
 *   needs no click. Its payload is posted in the hidden `altcha` field this
 *   component owns.
 * - A submit before the solution is ready is held, not refused: the form is
 *   submitted by itself the moment the check completes.
 * - SSR: nothing of the widget is imported at module level (it is a web
 *   component and touches `window`); `loadAltcha()` runs in the browser only,
 *   so the server renders just the status line.
 * - Inertia: the page component outlives a failed submission, and a solution
 *   is single use on the server, so every finished visit resets the widget and
 *   solves a fresh one instead of leaving the form holding a spent solution.
 * - Accessibility: the status line is a polite live region that names the
 *   state; the widget's own markup is a labelled control, and the refusal is
 *   tied to the field through `useFormField` like every other one (#180).
 */
import { router, usePage } from '@inertiajs/vue3';
import {
    computed,
    nextTick,
    onBeforeUnmount,
    onMounted,
    ref,
    useTemplateRef,
    watch,
} from 'vue';
import InputError from '@/components/InputError.vue';
import { useFormField } from '@/composables/useFormField';
import { loadAltcha } from '@/lib/altcha';
import { challenge } from '@/routes/captcha';

const props = defineProps<{
    /** Which form the challenge is issued for; the server binds it to the solution. */
    purpose: 'signup' | 'login';
}>();

type WidgetState =
    'loading' | 'unverified' | 'verifying' | 'verified' | 'error' | 'expired';

type Widget = HTMLElement & {
    reset?: () => void;
    verify?: () => Promise<unknown>;
};

const page = usePage<{
    altchaRequired?: boolean;
    errors: Record<string, string>;
}>();
const error = computed(() => page.props.errors.altcha);
const shown = computed(
    () => page.props.altchaRequired === true || error.value !== undefined,
);

const field = useFormField('altcha');
const host = useTemplateRef<HTMLElement>('host');
const payload = ref('');
const state = ref<WidgetState>('loading');

let widget: Widget | null = null;
let form: HTMLFormElement | null = null;
let held: HTMLElement | null | undefined;

function onStateChange(event: Event): void {
    const detail = (event as CustomEvent<{ state: string; payload?: string }>)
        .detail;

    state.value = detail.state as WidgetState;
    payload.value = detail.state === 'verified' ? (detail.payload ?? '') : '';

    // A submit that came in before the solution did goes out now.
    if (detail.state === 'verified' && held !== undefined) {
        const submitter = held;

        held = undefined;
        // The hidden field takes the payload on the next render; the form
        // reads its fields the moment it is submitted.
        void nextTick(() => form?.requestSubmit(submitter));
    }
}

function holdSubmit(event: SubmitEvent): void {
    if (payload.value !== '' || event.target !== form) {
        return;
    }

    event.preventDefault();
    event.stopImmediatePropagation();
    held = event.submitter ?? null;
}

async function start(): Promise<void> {
    // Hold submits from the moment the check is on screen, not from the moment
    // the widget has loaded. On the document, capture phase: it runs before any
    // listener on the form itself, whatever order those were registered in.
    if (form === null) {
        form = host.value?.closest('form') ?? null;
        document.addEventListener('submit', holdSubmit, true);
    }

    await loadAltcha(document.documentElement.lang || navigator.language);
    await nextTick();

    if (host.value === null || widget !== null) {
        return;
    }

    const element = document.createElement('altcha-widget') as Widget;

    element.setAttribute(
        'challenge',
        challenge({ query: { purpose: props.purpose } }).url,
    );
    element.setAttribute('auto', 'onload');
    element.setAttribute('display', 'standard');
    // The widget's own hidden input lives in its shadow tree and never
    // reaches the form; the payload is posted from the input below.
    element.setAttribute('name', 'altcha-widget');
    element.addEventListener('statechange', onStateChange);
    host.value.appendChild(element);
    widget = element;
}

function stop(): void {
    document.removeEventListener('submit', holdSubmit, true);
    widget?.removeEventListener('statechange', onStateChange);
    widget?.remove();
    widget = null;
    form = null;
    held = undefined;
    payload.value = '';
    state.value = 'loading';
}

// Browser only: `onMounted` never runs during SSR, and a `watch` with
// `immediate` would.
onMounted(() => {
    if (shown.value) {
        void start();
    }
});

watch(
    shown,
    (visible) => {
        if (visible) {
            void start();
        } else {
            stop();
        }
    },
    { flush: 'post' },
);

// A solution is single use, whatever the submission's outcome: once the visit
// is over, a form that stays on screen (a refusal, a wrong password) needs a
// new one, or its next submit would be refused as replayed.
const stopFinishListener = router.on('finish', () => {
    if (widget === null || payload.value === '') {
        return;
    }

    payload.value = '';
    widget.reset?.();
    void widget.verify?.();
});

onBeforeUnmount(() => {
    stopFinishListener();
    stop();
});
</script>

<template>
    <div v-if="shown" class="grid gap-2" data-test="altcha">
        <div ref="host" />
        <input type="hidden" name="altcha" :value="payload" />
        <p class="sr-only" role="status" data-test="altcha-status">
            <template v-if="state === 'verifying'">{{
                $t('Running the security check…')
            }}</template>
            <template v-else-if="state === 'verified'">{{
                $t('Security check complete.')
            }}</template>
            <template v-else-if="state === 'error'">{{
                $t('The security check failed. Reload the page and try again.')
            }}</template>
            <template v-else-if="state === 'expired'">{{
                $t('The security check expired. Reload the page and try again.')
            }}</template>
            <template v-else>{{
                $t('Preparing the security check…')
            }}</template>
        </p>
        <InputError :id="field.errorId" :message="error" />
    </div>
</template>
