<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { ref } from 'vue';
import { Button } from '@/components/ui/button';
import type { ConnectProp } from './connect';

/**
 * "Connect" on a profile (#655, D-BDG-04): connect, pending (with a withdraw),
 * respond (accept or decline, when they asked first), connected, or the signed
 * out viewer's link to the login. The request is sent by the server's rules; a
 * refusal comes back as `errors.connect` and is shown under the button.
 */
defineProps<{ connect: ConnectProp }>();

const sending = ref(false);
const error = ref<string | null>(null);

function send(method: 'post' | 'delete', url: string | null | undefined): void {
    if (!url) {
        return;
    }

    sending.value = true;
    error.value = null;

    router[method](
        url,
        {},
        {
            preserveScroll: true,
            onError: (errors) => {
                error.value = errors.connect ?? null;
            },
            onFinish: () => {
                sending.value = false;
            },
        },
    );
}
</script>

<template>
    <div class="flex flex-col items-start gap-2 sm:items-end">
        <Button v-if="connect.state === 'guest'" as-child size="sm">
            <a :href="connect.loginUrl">{{ $t('Connect') }}</a>
        </Button>

        <Button
            v-else-if="connect.state === 'none'"
            type="button"
            size="sm"
            :disabled="sending"
            @click="send('post', connect.requestUrl)"
        >
            {{ $t('Connect') }}
        </Button>

        <div
            v-else-if="connect.state === 'pending'"
            class="flex items-center gap-2"
        >
            <span class="text-sm text-text-muted" role="status">{{
                $t('Request sent')
            }}</span>
            <Button
                type="button"
                variant="ghost"
                size="sm"
                :disabled="sending"
                @click="send('delete', connect.withdrawUrl)"
            >
                {{ $t('Withdraw') }}
            </Button>
        </div>

        <div
            v-else-if="connect.state === 'incoming'"
            class="flex flex-wrap items-center gap-2"
        >
            <span class="text-sm text-text-muted">{{
                $t('Wants to connect with you')
            }}</span>
            <Button
                type="button"
                size="sm"
                :disabled="sending"
                @click="send('post', connect.acceptUrl)"
            >
                {{ $t('Accept') }}
            </Button>
            <Button
                type="button"
                variant="ghost"
                size="sm"
                :disabled="sending"
                @click="send('post', connect.declineUrl)"
            >
                {{ $t('Decline') }}
            </Button>
        </div>

        <a
            v-else-if="connect.state === 'connected'"
            :href="connect.contactsUrl"
            class="text-sm text-accent hover:underline"
        >
            {{ $t('Connected') }}
        </a>

        <span
            v-else-if="connect.state === 'blocked'"
            class="text-sm text-text-muted"
        >
            {{ $t('You blocked this person') }}
        </span>

        <p v-if="error" class="max-w-xs text-sm text-danger" role="alert">
            {{ error }}
        </p>
    </div>
</template>
