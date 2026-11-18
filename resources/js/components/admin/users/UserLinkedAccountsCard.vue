<script setup lang="ts">
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { formatDateTime } from '@/lib/datetime';

/** #800: the social accounts linked to this account (Steam, Discord, …), read-only. */
defineProps<{
    accounts: Konventix.Identity.Data.UserLinkedAccountLineData[];
}>();
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Linked accounts') }}</CardTitle>
        </CardHeader>
        <CardContent class="text-sm">
            <p v-if="accounts.length === 0" class="text-text-muted">
                {{ $t('No linked accounts.') }}
            </p>
            <ul v-else class="flex flex-col gap-2">
                <li
                    v-for="account in accounts"
                    :key="account.id"
                    class="flex flex-wrap justify-between gap-x-4"
                >
                    <span>
                        <span class="font-medium">{{ account.label }}</span>
                        <template v-if="account.nickname">
                            · {{ account.nickname }}
                        </template>
                        <a
                            v-if="account.profileUrl"
                            :href="account.profileUrl"
                            class="ml-1 text-text-muted underline"
                            target="_blank"
                            rel="noopener noreferrer"
                            >{{ account.providerUserId }}</a
                        >
                        <span v-else class="ml-1 text-text-muted">{{
                            account.providerUserId
                        }}</span>
                    </span>
                    <span class="text-text-muted">
                        {{
                            $t('linked :date', {
                                date: formatDateTime(account.linkedAt),
                            })
                        }}
                    </span>
                </li>
            </ul>
        </CardContent>
    </Card>
</template>
