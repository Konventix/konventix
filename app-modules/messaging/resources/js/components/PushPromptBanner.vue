<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, onMounted, ref } from 'vue';
import { toast } from 'vue-sonner';
import { Button } from '@/components/ui/button';
import { edit as notificationSettings } from '@/routes/notification-preferences';
import { usePushSubscription } from './usePushSubscription';

/**
 * Asks, once per device and month, whether this browser should receive push
 * (#433). The settings page was the only place the permission prompt was
 * reachable and nobody goes there, so nobody was ever asked. The banner is
 * the offer; the click on "Turn on notifications" is the user gesture the
 * browser demands for the prompt (#294).
 *
 * Everything that depends on the browser is decided in `onMounted`, so the
 * server render and the first client render agree on "nothing".
 */
const DISMISSED_KEY = 'konventix.pushPrompt.dismissedAt';
const DISMISSED_FOR_MS = 30 * 24 * 60 * 60 * 1000;

const page = usePage();
const push = usePushSubscription();

const eligible = ref(false);

const publicKey = computed(
    () =>
        (page.props.webPush as { publicKey: string | null } | undefined)
            ?.publicKey ?? null,
);

// The settings page has the full controls; a banner above them is noise.
const onSettingsPage = computed(
    () => page.url.split(/[?#]/)[0] === notificationSettings().url,
);

const visible = computed(() => eligible.value && !onSettingsPage.value);

function recentlyDismissed(): boolean {
    try {
        const stored = Number(window.localStorage.getItem(DISMISSED_KEY));

        return stored > 0 && Date.now() - stored < DISMISSED_FOR_MS;
    } catch {
        return false;
    }
}

function rememberDismissal(): void {
    try {
        window.localStorage.setItem(DISMISSED_KEY, String(Date.now()));
    } catch {
        // Storage blocked: the banner simply comes back next visit.
    }
}

onMounted(async () => {
    if (
        !page.props.auth?.user ||
        !publicKey.value ||
        !push.supported ||
        Notification.permission !== 'default' ||
        recentlyDismissed()
    ) {
        return;
    }

    await push.refresh();

    eligible.value = !push.enabled.value && push.permission.value === 'default';
});

// Called straight from the click: nothing may be awaited before the prompt.
async function turnOn(): Promise<void> {
    if (!publicKey.value) {
        return;
    }

    await push.enable(publicKey.value);

    if (push.enabled.value) {
        eligible.value = false;
        toast.success(trans('Notifications are on for this device.'));
    } else if (push.permission.value === 'denied') {
        // An answer, not a failure: do not nag.
        eligible.value = false;
    }
    // Closed without an answer, or failed: the banner stays (with the error).
}

function notNow(): void {
    rememberDismissal();
    eligible.value = false;
}
</script>

<template>
    <div
        v-if="visible"
        role="region"
        :aria-label="$t('Notifications on this device')"
        class="flex flex-wrap items-center justify-center gap-x-3 gap-y-2 bg-surface px-4 py-2 text-center text-sm text-text print:hidden"
    >
        <span>{{
            $t(
                'Get a notification on this device when your match is called — even with the tab closed.',
            )
        }}</span>
        <div class="flex gap-2">
            <Button
                type="button"
                size="sm"
                :disabled="push.busy.value"
                @click="turnOn"
            >
                {{ $t('Turn on notifications') }}
            </Button>
            <Button type="button" size="sm" variant="outline" @click="notNow">
                {{ $t('Not now') }}
            </Button>
        </div>
        <p
            v-if="push.error.value"
            role="alert"
            class="w-full text-sm text-danger"
        >
            {{ push.error.value }}
        </p>
    </div>
</template>
