<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { computed } from 'vue';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import { useInitials } from '@/composables/useInitials';
import type { SocialLinks } from './connect';
import { socialEntries } from './connect';

/**
 * One row of "My contacts" (#655, D-BDG-05): the person, a link to their
 * profile and the social handles the connection unlocks, plus remove and block.
 * A request in the lists above uses the same card with its own actions.
 */
const props = defineProps<{
    contact: {
        id: string;
        username: string;
        displayName: string;
        avatarUrl: string | null;
        profileUrl: string;
        tagline?: string | null;
        socialLinks?: SocialLinks;
    };
    removeUrl?: string;
    blockUrl?: string;
    acceptUrl?: string;
    declineUrl?: string;
    withdrawUrl?: string;
}>();

const { getInitials } = useInitials();

const handles = computed(() => socialEntries(props.contact.socialLinks ?? {}));

function send(method: 'post' | 'delete', url: string | undefined): void {
    if (url) {
        router[method](url, {}, { preserveScroll: true });
    }
}
</script>

<template>
    <li class="flex flex-col gap-2 py-3">
        <div class="flex items-center gap-3">
            <Avatar class="size-10">
                <AvatarImage
                    v-if="contact.avatarUrl"
                    :src="contact.avatarUrl"
                    :alt="contact.displayName"
                />
                <AvatarFallback>{{
                    getInitials(contact.displayName)
                }}</AvatarFallback>
            </Avatar>
            <div class="flex min-w-0 flex-col">
                <a
                    :href="contact.profileUrl"
                    class="truncate font-medium text-accent hover:underline"
                >
                    {{ contact.displayName }}
                </a>
                <span class="text-sm text-text-muted"
                    >@{{ contact.username }}</span
                >
            </div>
            <div class="ml-auto flex items-center gap-1">
                <Button
                    v-if="acceptUrl"
                    type="button"
                    size="sm"
                    @click="send('post', acceptUrl)"
                >
                    {{ $t('Accept') }}
                </Button>
                <Button
                    v-if="declineUrl"
                    type="button"
                    variant="ghost"
                    size="sm"
                    @click="send('post', declineUrl)"
                >
                    {{ $t('Decline') }}
                </Button>
                <Button
                    v-if="withdrawUrl"
                    type="button"
                    variant="ghost"
                    size="sm"
                    @click="send('delete', withdrawUrl)"
                >
                    {{ $t('Withdraw') }}
                </Button>
                <Button
                    v-if="removeUrl"
                    type="button"
                    variant="ghost"
                    size="sm"
                    @click="send('delete', removeUrl)"
                >
                    {{ $t('Remove') }}
                </Button>
                <Button
                    v-if="blockUrl"
                    type="button"
                    variant="ghost"
                    size="sm"
                    @click="send('post', blockUrl)"
                >
                    {{ $t('Block') }}
                </Button>
            </div>
        </div>

        <p v-if="contact.tagline" class="text-sm text-text">
            {{ contact.tagline }}
        </p>

        <ul v-if="handles.length > 0" class="flex flex-wrap gap-x-4 gap-y-1">
            <li
                v-for="entry in handles"
                :key="entry.key"
                class="flex items-center gap-2 text-sm"
            >
                <span class="text-text-muted capitalize">{{ entry.key }}</span>
                <a
                    v-if="entry.href"
                    :href="entry.href"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="text-accent hover:underline"
                >
                    {{ entry.value }}
                </a>
                <span v-else class="text-text">{{ entry.value }}</span>
            </li>
        </ul>
    </li>
</template>
