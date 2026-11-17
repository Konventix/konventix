<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { AlertTriangle } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { reactive } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import PersonName from '@/components/PersonName.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { formatEventDateTime, formatEventRange } from '@/lib/datetime';
import { personLabel } from '@/lib/personLabel';
import {
    index as chainsIndex,
    members as membersRoute,
} from '@/routes/admin/notifications/chains';
import OnCallExceptionsCard from '../../../../components/admin/notifications/OnCallExceptionsCard.vue';
import OnCallPatternForm from '../../../../components/admin/notifications/OnCallPatternForm.vue';
import { rememberMember } from '../../../../components/notices/chainStages';
import type { MemberInfoMap } from '../../../../components/notices/chainStages';

/**
 * Notifications → On call (#649 AP6, D-NTF-10/-11): the operator's one
 * roster. The weekly pattern is edited as a grid of weekdays and saved as a
 * whole; exceptions (swap, holiday, event weekend) replace the pattern in
 * their range and are added and removed one by one, an exception without a
 * person being an explicit gap. Times are on the roster's clock (`zone`). A
 * stage with the "on call" target reads this plan when it fires; a gap makes
 * the stage reach nobody and the next stage follow at once.
 */
const props = defineProps<{
    zone: string;
    slots: Konventix.Messaging.Data.OnCallSlotData[];
    overrides: Konventix.Messaging.Data.OnCallOverrideData[];
    onCall: Konventix.Messaging.Data.OnCallStatusData;
    gaps: Konventix.Messaging.Data.OnCallGapData[];
    limits: Konventix.Messaging.Data.OnCallLimitsData;
}>();

const info = reactive<MemberInfoMap>({});

for (const slot of props.slots) {
    for (const member of slot.members) {
        info[member.id] = {
            name: member.name,
            email: member.email,
            username: member.username,
            lacksAccess: [],
        };
    }
}

const searchUrl = (term: string): string =>
    membersRoute({ query: { q: term } }).url;

function remember(hit: {
    id: string;
    name: string;
    email: string;
    username?: string;
    lacksAccess?: string[];
}): void {
    Object.assign(info, rememberMember(info, hit));
}

function nameOf(userId: string): string {
    return (
        personLabel(info[userId]?.name, info[userId]?.username) ||
        trans('Deleted account')
    );
}
</script>

<template>
    <Head :title="$t('On call')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('On call')"
            :description="
                $t(
                    'Who is on call, week by week. A chain stage with “Whoever is on call” notifies exactly these people when it fires.',
                )
            "
        >
            <Button as-child variant="outline">
                <Link :href="chainsIndex().url">{{
                    $t('Notification chains')
                }}</Link>
            </Button>
        </AdminPageHeader>

        <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
            <Card>
                <CardHeader>
                    <CardTitle>{{ $t('On call now') }}</CardTitle>
                </CardHeader>
                <CardContent class="flex flex-col gap-2 text-sm">
                    <ul
                        v-if="onCall.members.length > 0"
                        class="flex flex-col gap-1"
                    >
                        <li v-for="member in onCall.members" :key="member.id">
                            <span class="font-medium">
                                <PersonName
                                    :name="member.name"
                                    :username="member.username"
                                    :fallback="$t('Deleted account')"
                                />
                            </span>
                            <span
                                v-if="member.email"
                                class="ml-2 text-xs text-text-muted"
                                >{{ member.email }}</span
                            >
                        </li>
                    </ul>
                    <p v-else class="text-warning">
                        {{ $t('Nobody is on call right now.') }}
                    </p>
                    <p class="text-xs text-text-muted">
                        {{
                            onCall.overridden
                                ? $t('Set by an exception.')
                                : $t('Set by the weekly pattern.')
                        }}
                        ·
                        {{
                            formatEventDateTime(onCall.asOf, zone, {
                                zoneHint: false,
                            })
                        }}
                        ({{ zone }})
                    </p>
                </CardContent>
            </Card>

            <Alert v-if="gaps.length > 0" data-test="on-call-gaps">
                <AlertTriangle class="size-4" />
                <AlertTitle>{{
                    $t('Nobody is on call in the next 7 days:')
                }}</AlertTitle>
                <AlertDescription>
                    <ul class="mt-1 flex flex-col gap-1">
                        <li v-for="gap in gaps" :key="gap.startsAt">
                            {{
                                formatEventRange(
                                    gap.startsAt,
                                    gap.endsAt,
                                    zone,
                                    { zoneHint: false },
                                )
                            }}
                        </li>
                    </ul>
                    <p class="mt-2 text-xs">
                        {{
                            $t(
                                'A stage that falls into a gap reaches nobody, and the next stage follows at once.',
                            )
                        }}
                    </p>
                </AlertDescription>
            </Alert>
            <Card v-else>
                <CardHeader>
                    <CardTitle>{{ $t('Gaps') }}</CardTitle>
                </CardHeader>
                <CardContent class="text-sm">
                    {{
                        $t(
                            'Somebody is on call at every hour of the next 7 days.',
                        )
                    }}
                </CardContent>
            </Card>
        </div>

        <OnCallPatternForm
            :slots="props.slots"
            :zone="zone"
            :limits="limits"
            :name-of="nameOf"
            :remember="remember"
            :search-url="searchUrl"
        />

        <OnCallExceptionsCard
            :overrides="overrides"
            :zone="zone"
            :name-of="nameOf"
            :remember="remember"
            :search-url="searchUrl"
        />
    </div>
</template>
