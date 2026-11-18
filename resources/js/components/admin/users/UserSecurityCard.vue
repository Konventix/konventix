<script setup lang="ts">
import { Badge } from '@/components/ui/badge';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { formatDateTime } from '@/lib/datetime';

/**
 * #800: how the account signs in and how well it is secured, read-only. No
 * secrets: the page only says whether a password and a second factor exist.
 */
defineProps<{
    security: Konventix.Identity.Data.UserSecurityDetailData;
}>();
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
            </div>
        </CardContent>
    </Card>
</template>
