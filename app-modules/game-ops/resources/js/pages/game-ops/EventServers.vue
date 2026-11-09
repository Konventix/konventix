<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { Copy } from '@lucide/vue';
import { onMounted, onUnmounted, ref } from 'vue';
import Heading from '@/components/Heading.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { login } from '@/routes';
import ServerStatusBadge from '../../components/public/ServerStatusBadge.vue';

/**
 * The player's "Servers" page of one event (#760, D-GOP-19): the event's
 * visible servers with kind, live status and join data, and the spectator
 * links of running matches. The server decides who sees any of it; without a
 * live ticket there is only the explanation. While it is open the page
 * fetches its own JSON (`feedUrl`) and swaps it in, the way the hub's next
 * games card does: a failed fetch keeps what is on screen, a hidden tab
 * skips its ticks.
 */
const props = defineProps<{
    page: Konventix.GameOps.Data.EventServersPageData;
}>();

const live = ref<Konventix.GameOps.Data.EventServersPageData>(props.page);
const copied = ref<string | null>(null);

let timer: ReturnType<typeof setTimeout> | null = null;
let unmounted = false;

function schedule(): void {
    if (timer !== null) {
        clearTimeout(timer);
        timer = null;
    }

    if (!unmounted && live.value.pollSeconds !== null) {
        timer = setTimeout(refresh, live.value.pollSeconds * 1000);
    }
}

async function refresh(): Promise<void> {
    if (!document.hidden) {
        try {
            // Same-origin GET of this module's own endpoint, whose URL the
            // server put in the payload.
            // gitlab-advanced-sast-exclude
            const response = await fetch(live.value.feedUrl, {
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                credentials: 'same-origin',
            });

            if (response.ok) {
                live.value =
                    (await response.json()) as Konventix.GameOps.Data.EventServersPageData;
            }
        } catch {
            // Keep the last answer; the next tick tries again.
        }
    }

    schedule();
}

onMounted(schedule);
onUnmounted(() => {
    unmounted = true;

    if (timer !== null) {
        clearTimeout(timer);
    }
});

async function copy(key: string, text: string): Promise<void> {
    try {
        await navigator.clipboard.writeText(text);
        copied.value = key;
        setTimeout(() => {
            if (copied.value === key) {
                copied.value = null;
            }
        }, 2000);
    } catch {
        copied.value = null;
    }
}

const linkClass =
    'text-sm font-medium text-text underline decoration-border underline-offset-4 hover:decoration-current';
</script>

<template>
    <Head :title="$t('Servers – :event', { event: live.eventName })" />

    <div class="mx-auto flex w-full max-w-4xl flex-col gap-6 px-4 py-6">
        <Heading as="h1" :title="$t('Servers')" :description="live.eventName" />

        <div
            v-if="!live.hasTicket"
            class="flex flex-col gap-2 rounded-surfaces edge-surfaces border-border bg-surface-raised p-4 shadow-surfaces-flat"
            data-test="needs-ticket"
        >
            <p class="text-text">
                {{
                    $t(
                        'The game servers of this event are shown to people with a valid ticket.',
                    )
                }}
            </p>
            <p v-if="!live.signedIn" class="text-sm text-text-muted">
                <Link :href="login().url" :class="linkClass">{{
                    $t('Sign in')
                }}</Link>
                {{ $t('to see them.') }}
            </p>
        </div>

        <template v-else>
            <p
                v-if="
                    live.servers.length === 0 && live.matchServers.length === 0
                "
                class="text-sm text-text-muted"
            >
                {{ $t('No servers are listed for this event right now.') }}
            </p>

            <ul v-if="live.servers.length > 0" class="flex flex-col gap-3">
                <li
                    v-for="server in live.servers"
                    :key="server.id"
                    class="flex flex-col gap-2 rounded-surfaces edge-surfaces border-border bg-surface-raised p-4 shadow-surfaces-flat"
                    data-test="server-row"
                >
                    <div
                        class="flex flex-wrap items-baseline justify-between gap-2"
                    >
                        <h2 class="text-lg font-medium text-text">
                            {{ server.name }}
                        </h2>
                        <ServerStatusBadge :status="server.status" />
                    </div>
                    <p class="text-sm text-text-muted">
                        {{
                            server.kind === 'minecraft_java'
                                ? $t('Minecraft Java')
                                : $t('Counter-Strike 2')
                        }}
                        <template
                            v-if="server.status?.online && server.status.map"
                            >· {{ server.status.map }}</template
                        >
                        <Badge
                            v-if="server.clientVersion"
                            variant="outline"
                            class="ml-1"
                            data-test="client-version"
                            >{{
                                $t('Version :version', {
                                    version: server.clientVersion,
                                })
                            }}</Badge
                        >
                    </p>
                    <div class="flex flex-wrap items-center gap-3">
                        <code class="font-mono text-sm break-all text-text">{{
                            server.join.address
                        }}</code>
                        <Button
                            type="button"
                            size="icon"
                            variant="ghost"
                            :aria-label="$t('Copy the address')"
                            @click="copy(server.id, server.join.address)"
                        >
                            <Copy class="size-4" />
                        </Button>
                        <a
                            v-if="server.join.connectUrl"
                            :href="server.join.connectUrl"
                            :class="linkClass"
                            data-test="steam-join"
                            >{{ $t('Join in Steam') }}</a
                        >
                        <a
                            v-if="server.join.tvUrl"
                            :href="server.join.tvUrl"
                            :class="linkClass"
                            data-test="steam-tv"
                            >{{ $t('Watch on TV') }}</a
                        >
                        <span
                            v-if="copied === server.id"
                            role="status"
                            class="text-xs text-text-muted"
                            >{{ $t('Copied') }}</span
                        >
                    </div>
                    <p
                        v-if="server.join.password"
                        class="text-sm text-text-muted"
                    >
                        {{ $t('Password') }}:
                        <code class="font-mono text-text">{{
                            server.join.password
                        }}</code>
                    </p>
                </li>
            </ul>

            <section
                v-if="live.matchServers.length > 0"
                class="flex flex-col gap-3"
            >
                <h2 class="text-lg font-medium text-text">
                    {{ $t('Matches being played') }}
                </h2>
                <ul class="flex flex-col gap-2">
                    <li
                        v-for="match in live.matchServers"
                        :key="match.id"
                        class="flex flex-wrap items-center justify-between gap-2 rounded-surfaces edge-surfaces border-border bg-surface-raised p-3 shadow-surfaces-flat"
                        data-test="match-server-row"
                    >
                        <span class="text-text">{{ match.label }}</span>
                        <Badge
                            v-if="match.clientVersion"
                            variant="outline"
                            data-test="client-version"
                            >{{
                                $t('Version :version', {
                                    version: match.clientVersion,
                                })
                            }}</Badge
                        >
                        <span class="flex items-center gap-3">
                            <ServerStatusBadge :status="match.status" />
                            <a
                                :href="match.tvUrl"
                                :class="linkClass"
                                data-test="steam-tv"
                                >{{ $t('Watch on TV') }}</a
                            >
                        </span>
                    </li>
                </ul>
            </section>
        </template>
    </div>
</template>
