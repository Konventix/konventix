<script setup lang="ts">
import { useId } from 'vue';
import InputError from '@/components/InputError.vue';

/**
 * The invisible half of the sign-up guard (#767, D-BOT-02): a hidden field a
 * person never fills and the signed time stamp the server issued with the
 * page. Both go out with the form's other fields; the server refuses a filled
 * field and a stamp that is missing, replayed or younger than a few seconds.
 *
 * The same component sits in the e-mail form and the social completion form,
 * and renders nothing while the server has the guard switched off (`guard` is
 * null). A refusal comes back as one error under `signup_guard`, shown here
 * so the page itself needs nothing beyond this tag.
 *
 * The field is off the tab order, off every autofill and without a label a
 * screen reader would read out (the support form's honeypot, D-SUP-05); the
 * wrapper is `aria-hidden`. It is a plain input, not a `ui/input`, so no brand
 * styling and no `useFormField` wiring: nobody is meant to reach it.
 */
const props = defineProps<{
    guard: Konventix.Identity.Data.BotGuardData | null;
    error?: string;
}>();

const id = useId();
</script>

<template>
    <div v-if="props.guard" class="grid gap-2">
        <div aria-hidden="true" class="sr-only">
            <label :for="`${id}-hp`">{{ $t('Leave this field empty') }}</label>
            <input
                :id="`${id}-hp`"
                :name="props.guard.honeypot"
                type="text"
                value=""
                tabindex="-1"
                autocomplete="off"
                data-1p-ignore
                data-lpignore="true"
            />
        </div>
        <input
            type="hidden"
            :name="props.guard.stampField"
            :value="props.guard.stamp"
        />
        <InputError :message="props.error" role="alert" />
    </div>
</template>
