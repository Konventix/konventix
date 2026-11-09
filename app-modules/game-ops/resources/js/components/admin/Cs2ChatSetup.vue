<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { useConfirm } from '@/composables/useConfirm';
import { formatDateTime } from '@/lib/datetime';
import { token as rotateToken } from '@/routes/admin/game-ops/servers/chat';

/**
 * A CS2 server's side of the chat page (#760, D-GOP-27): what the page shows
 * (match chat), and for a "fun server" the state of the log address Konventix
 * registered on it and the rotation of its secret. The secret is never shown:
 * nobody but Konventix needs it.
 */
const props = defineProps<{
    server: Konventix.GameOps.Data.ServerChatServerData;
    lastLine: string;
}>();

const ask = useConfirm();

async function rotate(): Promise<void> {
    if (
        !(await ask({
            title: trans('Rotate the log secret?'),
            body: trans(
                'Konventix replaces its log address on the server over RCON: the old address is taken off and the new one registered. The server chat is quiet until that is confirmed.',
            ),
            confirmLabel: trans('Rotate log secret'),
            destructive: true,
        }))
    ) {
        return;
    }

    router.post(rotateToken(props.server.id).url, {}, { preserveScroll: true });
}
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('CS2 server chat') }}</CardTitle>
        </CardHeader>
        <CardContent class="grid gap-4 text-sm" data-test="cs2-chat">
            <p class="text-text-muted">
                {{
                    $t(
                        'This page shows the chat of matches played on this server. Replies are said in the game with say, also while a match runs.',
                    )
                }}
            </p>
            <template v-if="server.isFunServer">
                <div class="grid gap-1">
                    <span class="text-text-muted">{{
                        $t('Server chat (fun server)')
                    }}</span>
                    <span data-test="fun-on">{{ $t('On') }}</span>
                </div>
                <div class="grid gap-1">
                    <span class="text-text-muted">{{
                        $t('Log address on the server')
                    }}</span>
                    <span data-test="log-registered">{{
                        server.logRegisteredAt === null
                            ? $t('Not confirmed yet.')
                            : $t('Confirmed :time', {
                                  time: formatDateTime(server.logRegisteredAt),
                              })
                    }}</span>
                </div>
                <div class="grid gap-1">
                    <span class="text-text-muted">{{
                        $t('Last line received')
                    }}</span>
                    <span data-test="last-line">{{ lastLine }}</span>
                </div>
                <Button
                    type="button"
                    variant="outline"
                    data-test="rotate-token"
                    @click="rotate"
                >
                    {{ $t('Rotate log secret') }}
                </Button>
                <p class="text-text-muted">
                    {{
                        $t(
                            'Rotating replaces the secret in the log address: Konventix takes the old address off the server and registers the new one.',
                        )
                    }}
                </p>
            </template>
            <p v-else class="text-text-muted" data-test="fun-off">
                {{
                    $t(
                        'Server chat outside matches is off. Switch on "Server chat (fun server)" in the server settings to read it here; the server is then never offered to the tournament desk.',
                    )
                }}
            </p>
        </CardContent>
    </Card>
</template>
