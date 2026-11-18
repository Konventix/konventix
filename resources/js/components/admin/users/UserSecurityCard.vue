<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { useConfirm } from '@/composables/useConfirm';
import { formatDateTime } from '@/lib/datetime';
import { destroy as removePasskey } from '@/routes/admin/users/passkeys';
import { destroy as endSessions } from '@/routes/admin/users/sessions';
import { reset as resetTwoFactor } from '@/routes/admin/users/two-factor';

/**
 * #800: how the account signs in and how well it is secured, read-only. No
 * secrets: the page only says whether a password and a second factor exist.
 */
const props = defineProps<{
    userId: string;
    security: Konventix.Identity.Data.UserSecurityDetailData;
    abilities: Konventix.Identity.Data.UserAccountAbilitiesData;
}>();

const ask = useConfirm();

async function confirmThen(
    options: Parameters<typeof ask>[0],
    act: () => void,
): Promise<void> {
    if (await ask(options)) {
        act();
    }
}

function reset(): Promise<void> {
    return confirmThen(
        {
            title: trans('Reset two-factor authentication?'),
            body: trans(
                'The second factor and its recovery codes are removed. The person can sign in with their password and set it up again.',
            ),
            confirmLabel: trans('Reset two-factor'),
            destructive: true,
        },
        () =>
            router.delete(resetTwoFactor(props.userId).url, {
                preserveScroll: true,
            }),
    );
}

function remove(passkey: { id: string; name: string }): Promise<void> {
    return confirmThen(
        {
            title: trans('Remove the passkey :name?', { name: passkey.name }),
            body: trans('The person can no longer sign in with this passkey.'),
            confirmLabel: trans('Remove passkey'),
            destructive: true,
        },
        () =>
            router.delete(
                removePasskey({ user: props.userId, credential: passkey.id })
                    .url,
                { preserveScroll: true },
            ),
    );
}

function endAll(): Promise<void> {
    return confirmThen(
        {
            title: trans('End all sessions?'),
            body: trans(
                'Every device is signed out and the person has to sign in again.',
            ),
            confirmLabel: trans('End all sessions'),
            destructive: true,
        },
        () =>
            router.delete(endSessions(props.userId).url, {
                preserveScroll: true,
            }),
    );
}
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Sign-in and security') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-4 text-sm">
            <dl class="grid grid-cols-[minmax(0,10rem)_1fr] gap-x-4 gap-y-2">
                <dt class="text-text-muted">{{ $t('Password') }}</dt>
                <dd>
                    {{ security.passwordSet ? $t('Set') : $t('Not set') }}
                </dd>

                <dt class="text-text-muted">{{ $t('Two-factor') }}</dt>
                <dd>
                    <Badge
                        :variant="
                            security.twoFactorEnabled ? 'secondary' : 'outline'
                        "
                    >
                        {{
                            security.twoFactorEnabled
                                ? $t('Enabled')
                                : security.twoFactorPending
                                  ? $t('Started, not confirmed')
                                  : $t('Off')
                        }}
                    </Badge>
                </dd>
            </dl>
            <Button
                v-if="
                    abilities.resetTwoFactor &&
                    (security.twoFactorEnabled || security.twoFactorPending)
                "
                type="button"
                variant="outline"
                class="w-fit"
                data-test="reset-two-factor"
                @click="reset"
            >
                {{ $t('Reset two-factor') }}
            </Button>

            <div>
                <span class="text-xs font-medium text-text-muted">{{
                    $t('Passkeys')
                }}</span>
                <p
                    v-if="security.passkeys.length === 0"
                    class="text-text-muted"
                >
                    {{ $t('No passkeys.') }}
                </p>
                <ul v-else class="mt-1 flex flex-col gap-1">
                    <li
                        v-for="passkey in security.passkeys"
                        :key="passkey.id"
                        class="flex flex-wrap justify-between gap-x-4"
                    >
                        <span>
                            {{ passkey.name }}
                            <span
                                v-if="passkey.authenticator"
                                class="text-text-muted"
                                >({{ passkey.authenticator }})</span
                            >
                        </span>
                        <span class="text-text-muted">
                            {{
                                $t('added :date', {
                                    date: formatDateTime(passkey.createdAt),
                                })
                            }}
                            <Button
                                v-if="abilities.removePasskey"
                                type="button"
                                variant="ghost"
                                size="sm"
                                data-test="remove-passkey"
                                @click="remove(passkey)"
                            >
                                {{ $t('Remove passkey') }}
                            </Button>
                        </span>
                    </li>
                </ul>
            </div>

            <div>
                <span class="text-xs font-medium text-text-muted">{{
                    $t('Active sessions')
                }}</span>
                <p v-if="!security.sessionsAvailable" class="text-text-muted">
                    {{
                        $t(
                            'This installation does not store sessions that could be listed.',
                        )
                    }}
                </p>
                <p
                    v-else-if="security.sessions.length === 0"
                    class="text-text-muted"
                >
                    {{ $t('No active sessions.') }}
                </p>
                <ul v-else class="mt-1 flex flex-col gap-1">
                    <li
                        v-for="(session, index) in security.sessions"
                        :key="index"
                        class="flex flex-wrap justify-between gap-x-4"
                    >
                        <span>
                            {{ session.device }}
                            <span
                                v-if="session.ipAddress"
                                class="text-text-muted"
                                >· {{ session.ipAddress }}</span
                            >
                        </span>
                        <span class="text-text-muted">
                            {{
                                $t('last active :date', {
                                    date: formatDateTime(session.lastActiveAt),
                                })
                            }}
                        </span>
                    </li>
                </ul>
                <Button
                    v-if="
                        abilities.revokeSessions && security.sessionsAvailable
                    "
                    type="button"
                    variant="outline"
                    class="mt-2 w-fit"
                    data-test="end-sessions"
                    @click="endAll"
                >
                    {{ $t('End all sessions') }}
                </Button>
            </div>
        </CardContent>
    </Card>
</template>
