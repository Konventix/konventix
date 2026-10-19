<script setup lang="ts">
import { trans, transChoice } from 'laravel-vue-i18n';
import { useConfirm } from '@/composables/useConfirm';

/**
 * The lock-out warning for turning a provider's log-in off (#533, R9): a note
 * that says how many accounts have no other way in, and `confirmTurnOff()`,
 * which asks before the save when there are any. A UI confirmation — the
 * server does not require a flag. Used by the console card and the brand card.
 */
const props = defineProps<{
    providerLabel: string;
    count: number;
}>();

const ask = useConfirm();

/** Resolves true when nobody depends on the provider or the person agrees. */
async function confirmTurnOff(): Promise<boolean> {
    if (props.count <= 0) {
        return true;
    }

    return ask({
        title: transChoice(
            '{1} One account can only sign in with :provider. Turn signing in with :provider off anyway?|[2,*] :count accounts can only sign in with :provider. Turn signing in with :provider off anyway?',
            props.count,
            { provider: props.providerLabel, count: String(props.count) },
        ),
        confirmLabel: trans('Turn off'),
        destructive: true,
    });
}

defineExpose({ confirmTurnOff });
</script>

<template>
    <p
        v-if="count > 0"
        class="text-xs text-text-muted"
        data-test="lock-out-count"
    >
        {{
            transChoice(
                '{1} One account has no other way in.|[2,*] :count accounts have no other way in.',
                count,
                { count: String(count) },
            )
        }}
    </p>
</template>
