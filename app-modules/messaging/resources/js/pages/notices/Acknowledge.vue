<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { ExternalLink } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { formatDateTime } from '@/lib/datetime';
import NoticeAcknowledgement from '../../components/notices/NoticeAcknowledgement.vue';

/**
 * The page behind a notice mail's acknowledgement link (#649 AP3,
 * D-NTF-04). Reached without a session: the signed link names the account.
 * Opening it acknowledges nothing — mail scanners open every link — the
 * button does, posting to the signed twin the server built with the same
 * expiry. After the post the page shows who acknowledged and when, which is
 * what every other recipient sees too.
 */
const props = defineProps<{
    notice: {
        title: string;
        type: string;
        url: string | null;
        raisedAt: string;
    };
    state: Konventix.Messaging.Data.NoticeStateData;
    acknowledgeUrl: string;
}>();
</script>

<template>
    <Head :title="$t('Acknowledge notice')" />

    <div class="mx-auto flex w-full max-w-xl flex-col gap-6 px-4 py-10">
        <header class="flex flex-col gap-1">
            <p class="text-sm text-text-muted">{{ props.notice.type }}</p>
            <h1 class="text-2xl font-semibold text-text">
                {{ props.notice.title }}
            </h1>
            <p class="text-sm text-text-muted">
                {{ $t('Raised') }}
                <time :datetime="props.notice.raisedAt">{{
                    formatDateTime(props.notice.raisedAt)
                }}</time>
            </p>
        </header>

        <div class="flex flex-wrap items-center gap-3">
            <NoticeAcknowledgement
                :state="props.state"
                :url="props.acknowledgeUrl"
            />
            <p
                v-if="
                    !props.state.acknowledgedAt && !props.state.canAcknowledge
                "
                class="text-sm text-text-muted"
            >
                {{ $t('You can no longer acknowledge this notice.') }}
            </p>
            <Button v-if="props.notice.url" variant="outline" as-child>
                <a :href="props.notice.url">
                    <ExternalLink class="size-4" aria-hidden="true" />
                    {{ $t('Open the subject') }}
                </a>
            </Button>
        </div>
    </div>
</template>
