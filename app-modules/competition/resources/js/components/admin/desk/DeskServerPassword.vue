<script setup lang="ts">
import { Copy, Eye, EyeOff } from '@lucide/vue';
import { onUnmounted, ref } from 'vue';
import { Button } from '@/components/ui/button';
import { displayPassword } from './deskPassword';

/**
 * The join password of a match's game server on the desk board (#424):
 * masked, with reveal and copy. The server decides who gets one at all
 * (`DeskMatchData.serverPassword`, `competition.record-results`); this only
 * renders what it is given. Copying is a convenience: `navigator.clipboard`
 * is missing over plain HTTP, and a failed copy just leaves the reveal.
 */
const props = defineProps<{ password: string }>();

const revealed = ref(false);
const copied = ref(false);

let resetTimer: ReturnType<typeof setTimeout> | null = null;

function clearCopied(): void {
    if (resetTimer !== null) {
        clearTimeout(resetTimer);
        resetTimer = null;
    }

    copied.value = false;
}

async function copy(): Promise<void> {
    clearCopied();

    try {
        await navigator.clipboard.writeText(props.password);
        copied.value = true;
        resetTimer = setTimeout(clearCopied, 2000);
    } catch {
        copied.value = false;
    }
}

onUnmounted(clearCopied);
</script>

<template>
    <span
        class="flex flex-wrap items-center gap-1 text-xs text-text-muted"
        data-test="desk-server-password"
    >
        {{ $t('Join password') }}:
        <code class="font-mono text-text">{{
            displayPassword(props.password, revealed)
        }}</code>
        <Button
            type="button"
            size="icon"
            variant="ghost"
            :aria-label="revealed ? $t('Hide') : $t('Show')"
            :aria-pressed="revealed"
            @click="revealed = !revealed"
        >
            <EyeOff v-if="revealed" class="size-4" />
            <Eye v-else class="size-4" />
        </Button>
        <Button
            type="button"
            size="icon"
            variant="ghost"
            :aria-label="$t('Copy the join password')"
            @click="copy"
        >
            <Copy class="size-4" />
        </Button>
        <span v-if="copied" role="status">{{ $t('Copied') }}</span>
    </span>
</template>
