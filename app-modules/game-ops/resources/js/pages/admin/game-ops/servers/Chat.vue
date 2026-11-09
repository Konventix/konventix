<script setup lang="ts">
import { Head, Link, router, useForm, usePoll } from '@inertiajs/vue3';
import {
    computed,
    nextTick,
    onBeforeUnmount,
    onMounted,
    ref,
    watch,
} from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { formatDateTime, formatTime } from '@/lib/datetime';
import { index as serversIndex } from '@/routes/admin/game-ops/servers';
import {
    hide as hideLine,
    reply as replyInChat,
    token as rotateToken,
} from '@/routes/admin/game-ops/servers/chat';

/**
 * One Minecraft server's chat in the console (#760, D-GOP-21): what players
 * said (newest last), the desk's reply box, and the plugin's setup: the
 * webhook URL and the token. The token is generated or rotated here and is
 * shown once, right after: it arrives as flashed data and lives only in
 * this page's memory, so reloading or leaving the page forgets it. Lines
 * refresh every 5 seconds while the tab is visible.
 */
type Line = Konventix.GameOps.Data.MinecraftChatLineData;

const props = defineProps<{
    server: Konventix.GameOps.Data.MinecraftChatServerData;
    lines: Line[];
}>();

usePoll(5_000, { only: ['lines', 'server'] }, { keepAlive: false });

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

function rotate(): void {
    router.post(rotateToken(props.server.id).url, {}, { preserveScroll: true });
}

const form = useForm({ text: '' });

function send(): void {
    form.post(replyInChat(props.server.id).url, {
        preserveScroll: true,
        onSuccess: () => form.reset(),
    });
}

function hide(line: Line): void {
    router.post(
        hideLine({ server: props.server.id, line: line.id }).url,
        {},
        { preserveScroll: true },
    );
}

// Newest last: keep the list scrolled to the end unless the person scrolled up.
const scroller = ref<HTMLElement | null>(null);
const pinned = ref(true);

function onScroll(): void {
    const el = scroller.value;

    if (el !== null) {
        pinned.value = el.scrollHeight - el.scrollTop - el.clientHeight < 40;
    }
}

watch(
    () => props.lines.length,
    async () => {
        await nextTick();

        if (pinned.value && scroller.value !== null) {
            scroller.value.scrollTop = scroller.value.scrollHeight;
        }
    },
    { flush: 'post' },
);

onMounted(() => {
    if (scroller.value !== null) {
        scroller.value.scrollTop = scroller.value.scrollHeight;
    }
});

const lastLine = computed(() =>
    props.server.lastLineAt === null
        ? '—'
        : formatDateTime(props.server.lastLineAt),
);
</script>

<template>
    <Head :title="$t('Chat of :name', { name: server.name })" />

    <div class="flex flex-col gap-6">
        <Link
            :href="serversIndex().url"
            class="text-sm text-text-muted hover:underline"
        >
            {{ $t('All game servers') }}
        </Link>

        <AdminPageHeader
            :title="$t('Chat of :name', { name: server.name })"
            :description="server.brandName"
        />

        <div class="grid grid-cols-1 gap-6 lg:grid-cols-[1fr_20rem]">
            <Card>
                <CardHeader>
                    <CardTitle>{{ $t('Chat') }}</CardTitle>
                </CardHeader>
                <CardContent class="grid gap-4">
                    <div
                        ref="scroller"
                        class="grid max-h-[28rem] min-h-40 content-start gap-1 overflow-y-auto rounded-controls border border-border p-3"
                        data-test="chat-lines"
                        role="log"
                        :aria-label="$t('Chat')"
                        @scroll="onScroll"
                    >
                        <p
                            v-if="lines.length === 0"
                            class="text-sm text-text-muted"
                        >
                            {{ $t('No chat lines yet.') }}
                        </p>
                        <div
                            v-for="line in lines"
                            :key="line.id"
                            class="flex items-baseline gap-2 text-sm"
                            :data-test="`chat-line-${line.direction}`"
                        >
                            <span
                                class="shrink-0 font-mono text-xs text-text-muted"
                                >{{ formatTime(line.saidAt) }}</span
                            >
                            <span class="shrink-0 font-medium"
                                >{{ line.playerName }}:</span
                            >
                            <span
                                v-if="line.isHidden"
                                class="text-text-muted italic"
                                >{{ $t('Hidden') }}</span
                            >
                            <span v-else class="break-words">{{
                                line.text
                            }}</span>
                            <Badge
                                v-if="line.direction === 'out'"
                                variant="outline"
                                >{{ $t('Desk') }}</Badge
                            >
                            <Button
                                v-if="!line.isHidden"
                                type="button"
                                variant="ghost"
                                size="sm"
                                class="ml-auto"
                                @click="hide(line)"
                            >
                                {{ $t('Hide') }}
                            </Button>
                        </div>
                    </div>

                    <form
                        class="flex flex-wrap items-start gap-2"
                        @submit.prevent="send"
                    >
                        <div class="grid min-w-60 flex-1 gap-2">
                            <Input
                                v-model="form.text"
                                maxlength="256"
                                autocomplete="off"
                                :disabled="!server.canReply"
                                :aria-label="$t('Reply in the game')"
                                :placeholder="$t('Reply in the game…')"
                                data-test="chat-reply"
                            />
                            <InputError :message="form.errors.text" />
                        </div>
                        <Button
                            type="submit"
                            :disabled="
                                form.processing ||
                                !server.canReply ||
                                form.text.trim() === ''
                            "
                        >
                            {{ $t('Send') }}
                        </Button>
                    </form>
                    <p
                        v-if="!server.canReply"
                        class="text-sm text-text-muted"
                        data-test="no-rcon"
                    >
                        {{
                            $t(
                                'Replies need an enabled server with an RCON port and password: set them in the server settings.',
                            )
                        }}
                    </p>
                </CardContent>
            </Card>

            <Card>
                <CardHeader>
                    <CardTitle>{{ $t('Chat plugin') }}</CardTitle>
                </CardHeader>
                <CardContent class="grid gap-4 text-sm">
                    <div class="grid gap-1">
                        <span class="text-text-muted">{{
                            $t('Webhook URL')
                        }}</span>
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
                            <code class="font-mono text-xs break-all">{{
                                token
                            }}</code>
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
        </div>
    </div>
</template>
