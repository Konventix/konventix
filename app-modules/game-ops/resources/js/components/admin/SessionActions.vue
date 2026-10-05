<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { ref } from 'vue';
import { toast } from 'vue-sonner';
import { Button } from '@/components/ui/button';
import { useConfirm } from '@/composables/useConfirm';
import {
    abandon,
    configureAnyway,
    release,
    retry,
    start,
} from '@/routes/admin/game-ops/sessions';
import ManualServerDialog from './ManualServerDialog.vue';

/**
 * The desk's buttons for one session (spec §11). Which ones show is the
 * server's answer (`can`, from the dispatcher and the session's state);
 * this component only asks before the two that end a live match's server
 * and posts. A refused or stale press comes back as a toast.
 */
const props = defineProps<{
    sessionId: string;
    live: boolean;
    can: {
        start: boolean;
        retry: boolean;
        manualServer: boolean;
        configureAnyway: boolean;
        release: boolean;
        abandon: boolean;
    };
    staticServers: Konventix.GameOps.Data.StaticServerOptionData[];
}>();

const ask = useConfirm();
const manualOpen = ref(false);
const busy = ref(false);

function post(url: string, data: Record<string, boolean> = {}): void {
    busy.value = true;
    router.post(url, data, {
        preserveScroll: true,
        // A refusal (the server insists on a confirmation for a live match)
        // is said out loud, and the page's props are reloaded: a page up to
        // 15 s stale then knows the match is live and asks next time.
        onError: (errors) => {
            toast.error(
                Object.values(errors)[0] ??
                    trans(
                        'Something went wrong on our side. Please try again.',
                    ),
            );
            router.reload({
                only: ['session', 'can', 'live', 'staticServers'],
            });
        },
        onFinish: () => (busy.value = false),
    });
}

async function confirmThenPost(
    url: string,
    title: string,
    confirmLabel: string,
): Promise<void> {
    if (
        props.live &&
        !(await ask({
            title,
            body: trans(
                'The match is live. Players on this server are disconnected.',
            ),
            confirmLabel,
            destructive: true,
        }))
    ) {
        return;
    }

    post(url, { confirmed: props.live });
}
</script>

<template>
    <div class="flex flex-wrap gap-2" data-test="session-actions">
        <Button
            v-if="can.start"
            :disabled="busy"
            @click="post(start(sessionId).url)"
        >
            {{ $t('Start server now') }}
        </Button>
        <Button
            v-if="can.retry"
            :disabled="busy"
            @click="post(retry(sessionId).url)"
        >
            {{ $t('Retry') }}
        </Button>
        <Button
            v-if="can.configureAnyway"
            variant="secondary"
            :disabled="busy"
            @click="post(configureAnyway(sessionId).url)"
        >
            {{ $t('Set up anyway') }}
        </Button>
        <Button
            v-if="can.manualServer"
            variant="secondary"
            :disabled="busy"
            @click="manualOpen = true"
        >
            {{ $t('Attach manual server') }}
        </Button>
        <Button
            v-if="can.release"
            variant="outline"
            :disabled="busy"
            @click="
                confirmThenPost(
                    release(sessionId).url,
                    $t('Release this server?'),
                    $t('Release server'),
                )
            "
        >
            {{ $t('Release server') }}
        </Button>
        <Button
            v-if="can.abandon"
            variant="destructive"
            :disabled="busy"
            @click="
                confirmThenPost(
                    abandon(sessionId).url,
                    $t('Abandon this session?'),
                    $t('Abandon session'),
                )
            "
        >
            {{ $t('Abandon session') }}
        </Button>

        <ManualServerDialog
            v-model:open="manualOpen"
            :session-id="sessionId"
            :static-servers="staticServers"
        />
    </div>
</template>
