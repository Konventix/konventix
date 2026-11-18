<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { useConfirm } from '@/composables/useConfirm';
import { formatDateTime } from '@/lib/datetime';
import { destroy as unlinkAccount } from '@/routes/admin/users/social-accounts';

/** #800: the social accounts linked to this account (Steam, Discord, …), read-only. */
const props = defineProps<{
    userId: string;
    accounts: Konventix.Identity.Data.UserLinkedAccountLineData[];
    canUnlink: boolean;
}>();

const ask = useConfirm();

async function unlink(
    account: Konventix.Identity.Data.UserLinkedAccountLineData,
): Promise<void> {
    const confirmed = await ask({
        title: trans('Remove the linked :provider account?', {
            provider: account.label,
        }),
        body: trans(
            'The person can no longer sign in with it. An account whose only way in this is cannot be unlinked.',
        ),
        confirmLabel: trans('Remove link'),
        destructive: true,
    });

    if (!confirmed) {
        return;
    }

    router.delete(
        unlinkAccount({ user: props.userId, identity: account.id }).url,
        { preserveScroll: true },
    );
}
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
                        <Button
                            v-if="canUnlink"
                            type="button"
                            variant="ghost"
                            size="sm"
                            data-test="unlink-account"
                            @click="unlink(account)"
                        >
                            {{ $t('Remove link') }}
                        </Button>
                    </span>
                </li>
            </ul>
        </CardContent>
    </Card>
</template>
