<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { useConfirm } from '@/composables/useConfirm';
import { formatDateTime } from '@/lib/datetime';
import { token as rotateToken } from '@/routes/admin/game-ops/servers/chat';

/**
 * A Minecraft server's chat plugin setup on the chat page (#760, D-GOP-21):
 * the webhook URL, when the last line came in and the token. The token is
 * generated or rotated here and is shown once, right after: it arrives as
 * flashed data and lives only in this component's memory, so reloading or
 * leaving the page forgets it.
 */
const props = defineProps<{
    server: Konventix.GameOps.Data.ServerChatServerData;
}>();

const token = ref<string | null>(null);
let stopListening: (() => void) | undefined;

onMounted(() => {
    stopListening = router.on('flash', (event) => {
        const flash = (event as CustomEvent).detail?.flash;

        if (typeof flash?.chatToken === 'string') {
            token.value = flash.chatToken;
        }
    });
});

onBeforeUnmount(() => stopListening?.());

const ask = useConfirm();

// Rotating a token the plugin already uses silences the chat until the new
// one is in its config (#763): ask first. Generating the first one breaks
// nothing, so it goes straight through.
async function rotate(): Promise<void> {
    if (
        props.server.tokenSet &&
        !(await ask({
            title: trans('Rotate the chat token?'),
            body: trans(
                "The old token stops working at once. The chat stays silent until the new token is entered in the plugin's config on the server.",
            ),
            confirmLabel: trans('Rotate token'),
            destructive: true,
        }))
    ) {
        return;
    }

    router.post(rotateToken(props.server.id).url, {}, { preserveScroll: true });
}

const lastLine = computed(() =>
    props.server.lastLineAt === null
        ? '—'
        : formatDateTime(props.server.lastLineAt),
);
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Chat plugin') }}</CardTitle>
        </CardHeader>
        <CardContent class="grid gap-4 text-sm">
            <div class="grid gap-1">
                <span class="text-text-muted">{{ $t('Webhook URL') }}</span>
                <code
                    class="font-mono text-xs break-all"
                    data-test="webhook-url"
                    >{{ server.webhookUrl }}</code
                >
            </div>
            <div class="grid gap-1">
                <span class="text-text-muted">{{
                    $t('Last line received')
                }}</span>
                <span data-test="last-line">{{ lastLine }}</span>
            </div>
            <div class="grid gap-2">
                <span class="text-text-muted">{{ $t('Token') }}</span>
                <div
                    v-if="token !== null"
                    role="status"
                    class="grid gap-1 rounded-controls border border-border p-2"
                    data-test="new-token"
                >
                    <code class="font-mono text-xs break-all">{{ token }}</code>
                    <span class="text-warning">{{
                        $t(
                            'Copy it now: it is shown once and cannot be shown again.',
                        )
                    }}</span>
                </div>
                <span v-else-if="server.tokenSet">{{
                    $t('Set, rotated :time', {
                        time: formatDateTime(server.tokenRotatedAt),
                    })
                }}</span>
                <span v-else>{{ $t('Not generated yet.') }}</span>
                <Button
                    type="button"
                    variant="outline"
                    data-test="rotate-token"
                    @click="rotate"
                >
                    {{
                        server.tokenSet
                            ? $t('Rotate token')
                            : $t('Generate token')
                    }}
                </Button>
                <p v-if="server.tokenSet" class="text-text-muted">
                    {{
                        $t(
                            'Rotating stops the old token at once: put the new one into the plugin.',
                        )
                    }}
                </p>
            </div>
        </CardContent>
    </Card>
</template>
