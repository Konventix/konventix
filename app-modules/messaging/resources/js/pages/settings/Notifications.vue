<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { computed, onMounted, ref } from 'vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { edit, update } from '@/routes/notification-preferences';
import {
    browserSupportsPush,
    usePushSubscription,
} from '../../components/usePushSubscription';
import { channelLabel } from '../../lib/labels';

/**
 * Rendered from the topic registry (ADR-0041): a new notification kind
 * appears here by declaration alone. Non-suppressible topics render as
 * always-on — security notices deliberately offer no choice.
 */
type TopicChannel = { channel: string; enabled: boolean };
type TopicRow = {
    key: string;
    label: string;
    suppressible: boolean;
    channels: TopicChannel[];
};

const props = defineProps<{
    topics: TopicRow[];
    vapidPublicKey: string | null;
}>();

// The breadcrumb title is an English catalog key, translated where it is
// rendered (`Breadcrumbs.vue` calls `$t(item.title)`), so it can sit in the
// hoisted `defineOptions` like every other settings page — a `setLayoutProps`
// call from `setup` never reached the server-rendered trail (ADR-0068).
defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Notification settings',
                href: edit(),
            },
        ],
    },
});

const form = useForm({
    preferences: props.topics.flatMap((topic) =>
        topic.channels.map((channel) => ({
            topic: topic.key,
            channel: channel.channel,
            enabled: channel.enabled,
        })),
    ),
});

useUnsavedChanges(() => form.isDirty);

function entry(topic: string, channel: string) {
    return form.preferences.find(
        (p) => p.topic === topic && p.channel === channel,
    );
}

function submit(): void {
    form.put(update().url, { preserveScroll: true });
}

/**
 * Push on this device (ADR-0041 point 7, #294): the logic — permission
 * handling, subscription, live permission updates — lives in the shared
 * composable, which the prompt banner uses too (#433).
 */
const {
    permission,
    enabled: pushEnabled,
    busy: pushBusy,
    promptDismissed,
    error: pushError,
    refresh: refreshPushState,
    enable,
    disable: disablePush,
} = usePushSubscription();

// What the browser can do is only known once there is one: the server render
// and the first client render must agree, so the block that depends on it
// appears on mount and the one reason that is settled by props alone (no VAPID
// keys on this deployment) is told from the start (#653, SSR).
const mounted = ref(false);
const browserSupports = ref(false);

onMounted(() => {
    browserSupports.value = browserSupportsPush();
    mounted.value = true;
});

const pushSupported = computed(
    () => browserSupports.value && props.vapidPublicKey !== null,
);

// Runs from the click itself, with no await before the prompt.
function enablePush(): Promise<void> {
    return props.vapidPublicKey
        ? enable(props.vapidPublicKey)
        : Promise.resolve();
}
</script>

<template>
    <Head :title="$t('Notification settings')" />

    <h1 class="sr-only">{{ $t('Notification settings') }}</h1>

    <div class="flex flex-col space-y-6">
        <Heading
            variant="small"
            :title="$t('Notifications')"
            :description="
                $t('Choose how each kind of notification reaches you')
            "
        />

        <p v-if="props.topics.length === 0" class="text-sm text-text-muted">
            {{
                $t(
                    'Nothing to configure yet — notification kinds appear here as features start sending them.',
                )
            }}
        </p>

        <form v-else class="flex flex-col gap-6" @submit.prevent="submit">
            <fieldset
                v-for="topic in props.topics"
                :key="topic.key"
                class="flex flex-col gap-2 rounded-surfaces-inset edge-surfaces border-border p-4"
            >
                <legend class="px-1 text-sm font-medium text-text">
                    {{ topic.label }}
                </legend>

                <p v-if="!topic.suppressible" class="text-xs text-text-muted">
                    {{ $t('Security-relevant — always delivered.') }}
                </p>

                <div class="flex flex-wrap gap-6">
                    <div
                        v-for="channel in topic.channels"
                        :key="channel.channel"
                        class="flex items-center gap-2"
                    >
                        <Checkbox
                            :id="`${topic.key}-${channel.channel}`"
                            :model-value="
                                entry(topic.key, channel.channel)?.enabled
                            "
                            :disabled="!topic.suppressible"
                            @update:model-value="
                                (value: boolean | 'indeterminate') => {
                                    const row = entry(
                                        topic.key,
                                        channel.channel,
                                    );
                                    if (row) row.enabled = value === true;
                                }
                            "
                        />
                        <Label :for="`${topic.key}-${channel.channel}`">
                            {{ channelLabel(channel.channel) }}
                        </Label>
                    </div>
                </div>
            </fieldset>

            <div class="flex items-center gap-3">
                <Button type="submit" :disabled="form.processing">{{
                    $t('Save preferences')
                }}</Button>
                <span
                    v-if="form.isDirty"
                    role="status"
                    class="text-sm text-warning"
                >
                    {{ $t('Unsaved changes') }}
                </span>
            </div>
        </form>

        <div
            v-if="pushSupported"
            class="flex flex-col gap-2 rounded-surfaces-inset edge-surfaces border-border p-4"
        >
            <h2 class="text-sm font-medium text-text">
                {{ $t('Push on this device') }}
            </h2>
            <p class="text-xs text-text-muted">
                {{
                    $t(
                        'Browser notifications reach this device even while the site is closed. Each device is enabled separately.',
                    )
                }}
            </p>
            <template v-if="permission === 'denied'">
                <p class="text-sm text-text" role="status">
                    {{
                        $t(
                            'Notifications are blocked for this site. The browser will not ask again by itself — allow them in the site settings (the lock or tune icon next to the address bar, then “Notifications”), and check again here.',
                        )
                    }}
                </p>
                <div>
                    <Button
                        type="button"
                        variant="outline"
                        :disabled="pushBusy"
                        @click="refreshPushState"
                    >
                        {{ $t('Check again') }}
                    </Button>
                </div>
            </template>
            <template v-else>
                <p
                    v-if="promptDismissed"
                    class="text-sm text-text-muted"
                    role="status"
                >
                    {{
                        $t(
                            'The browser closed the permission prompt without an answer. Try again and choose “Allow”.',
                        )
                    }}
                </p>
                <div>
                    <Button
                        v-if="!pushEnabled"
                        type="button"
                        variant="outline"
                        :disabled="pushBusy"
                        @click="enablePush"
                    >
                        {{
                            permission === 'granted'
                                ? $t('Enable on this device')
                                : $t('Allow notifications on this device')
                        }}
                    </Button>
                    <Button
                        v-else
                        type="button"
                        variant="outline"
                        :disabled="pushBusy"
                        @click="disablePush"
                    >
                        {{ $t('Disable on this device') }}
                    </Button>
                </div>
            </template>
            <p v-if="pushError" class="text-sm text-danger" role="alert">
                {{ pushError }}
            </p>
        </div>
        <!--
            Two reasons for no push, told apart, so the person testing the
            cutover does not read "no VAPID keys on this deployment" as "my
            browser cannot do this" — or the other way round.
        -->
        <p
            v-else-if="props.vapidPublicKey === null"
            class="text-xs text-text-muted"
        >
            {{ $t('Push notifications are not set up on this installation.') }}
        </p>
        <p v-else-if="mounted" class="text-xs text-text-muted">
            {{ $t('This browser does not support push notifications.') }}
        </p>
    </div>
</template>
