<script setup lang="ts">
import { computed } from 'vue';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { useInitials } from '@/composables/useInitials';
import type { AuthenticatedUser } from '@/types';

type Props = {
    user: AuthenticatedUser;
};

const props = defineProps<Props>();

const { getInitials } = useInitials();

// Compute whether we should show the avatar image
const showAvatar = computed(
    () => props.user.avatarUrl && props.user.avatarUrl !== '',
);
</script>

<template>
    <Avatar class="h-8 w-8 overflow-hidden rounded-surfaces-panel">
        <AvatarImage
            v-if="showAvatar"
            :src="user.avatarUrl!"
            :alt="`@${user.username}`"
        />
        <AvatarFallback class="rounded-surfaces-panel text-text">
            {{ getInitials(user.username) }}
        </AvatarFallback>
    </Avatar>

    <!-- The handle, not the real name: it is what everyone else sees too
         (ADR-0065), and it is how the person is known at the party. -->
    <div class="grid flex-1 text-left text-sm leading-tight">
        <span class="truncate font-medium">@{{ user.username }}</span>
    </div>
</template>
