<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { useConfirm } from '@/composables/useConfirm';
import { formatDateTime } from '@/lib/datetime';
import { destroy as unlinkConsoleOidc } from '@/routes/admin/users/console-oidc';

/**
 * The account's console single sign-on identity (#534 spec §4), read-only:
 * the identity provider's subject and when it was linked. "Verbindung
 * lösen" needs `identity.manage-console-sso`; it removes the link only —
 * the roles stay until the next single sign-on, which links again by the
 * confirmed address (R10).
 */
const props = defineProps<{
    userId: string;
    identity: Konventix.Identity.Data.ConsoleOidcIdentityData;
    canManage: boolean;
}>();

const ask = useConfirm();

async function unlink(): Promise<void> {
    const confirmed = await ask({
        title: trans('Remove the single sign-on connection?'),
        body: trans(
            'The next single sign-on links the account again by its confirmed e-mail address. Roles stay as they are until then.',
        ),
        confirmLabel: trans('Remove connection'),
        destructive: true,
    });

    if (!confirmed) {
        return;
    }

    router.delete(unlinkConsoleOidc(props.userId).url, {
        preserveScroll: true,
    });
}
</script>

<template>
    <Card data-test="console-oidc-identity">
        <CardHeader>
            <CardTitle>{{ $t('Single sign-on') }}</CardTitle>
        </CardHeader>
        <CardContent class="grid gap-3 text-sm">
            <p>
                {{
                    $t(
                        'This account signs in to the console through the identity provider.',
                    )
                }}
            </p>
            <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1">
                <dt class="text-text-muted">{{ $t('Identity') }}</dt>
                <dd class="font-mono break-all">{{ identity.subject }}</dd>
                <dt class="text-text-muted">{{ $t('Linked') }}</dt>
                <dd>{{ formatDateTime(identity.linkedAt) }}</dd>
            </dl>
            <Button
                v-if="canManage"
                type="button"
                variant="destructive"
                class="w-fit"
                @click="unlink"
            >
                {{ $t('Remove connection') }}
            </Button>
        </CardContent>
    </Card>
</template>
