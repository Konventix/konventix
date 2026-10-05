<script setup lang="ts">
import { Copy } from '@lucide/vue';
import { computed, ref } from 'vue';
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

async function copy(): Promise<void> {
    try {
        await navigator.clipboard.writeText(command.value);
        copied.value = true;
    } catch {
        copied.value = false;
    }
}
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
            <span v-if="copied" class="text-xs text-text-muted" role="status">{{
                $t('Copied')
            }}</span>
        </div>
    </div>
</template>
