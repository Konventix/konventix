<script setup lang="ts">
import { Copy } from '@lucide/vue';
import { computed, onUnmounted, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';

/**
 * Where to play (GameOps spec §9.5): the line a player pastes into the CS2
 * console. The server decides who sees it — this component only renders
 * what it is given. Selectable text first; copying is the convenience on
 * top, and `navigator.clipboard` is missing over plain HTTP (the stance of
 * `BankTransferInstructions`), so a failed copy just leaves the text there.
 */
const props = defineProps<{
    connect: Konventix.Competition.Data.MatchConnectData;
}>();

const command = computed(() =>
    props.connect.password
        ? `connect ${props.connect.host}:${props.connect.port}; password ${props.connect.password}`
        : `connect ${props.connect.host}:${props.connect.port}`,
);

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
        await navigator.clipboard.writeText(command.value);
        copied.value = true;
        resetTimer = setTimeout(clearCopied, 2000);
    } catch {
        copied.value = false;
    }
}

// A new command (the password changed) is not what was copied.
watch(command, clearCopied);
onUnmounted(clearCopied);
</script>

<template>
    <div class="flex flex-col gap-1">
        <span class="text-sm text-text-muted">{{ $t('Game server') }}</span>
        <div class="flex flex-wrap items-center gap-2">
            <code class="font-mono text-sm break-all text-text">{{
                command
            }}</code>
            <Button
                type="button"
                size="icon"
                variant="ghost"
                :aria-label="$t('Copy the connect command')"
                @click="copy"
            >
                <Copy class="size-4" />
            </Button>
            <a
                :href="props.connect.steamUrl"
                class="text-sm font-medium text-text underline decoration-border underline-offset-4 hover:decoration-current"
                data-test="steam-join"
                >{{ $t('Join in Steam') }}</a
            >
            <span v-if="copied" class="text-xs text-text-muted" role="status">{{
                $t('Copied')
            }}</span>
        </div>
    </div>
</template>
