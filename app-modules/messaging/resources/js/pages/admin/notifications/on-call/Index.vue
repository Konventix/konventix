<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { AlertTriangle, X } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, reactive } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import UserSearchCombobox from '@/components/admin/UserSearchCombobox.vue';
import InputError from '@/components/InputError.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useConfirm } from '@/composables/useConfirm';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { formatEventDateTime, formatEventRange } from '@/lib/datetime';
import {
    index as chainsIndex,
    members as membersRoute,
} from '@/routes/admin/notifications/chains';
import { pattern as savePattern } from '@/routes/admin/notifications/on-call';
import {
    destroy as destroyOverride,
    store as storeOverride,
} from '@/routes/admin/notifications/on-call/overrides';
import { rememberMember } from '../../../../components/notices/chainStages';
import type { MemberInfoMap } from '../../../../components/notices/chainStages';
import {
    WEEKDAYS,
    WEEKDAY_NAMES,
    addPerson,
    addSlot,
    crossesMidnight,
    draftSlots,
    removePerson,
    removeSlot,
    slotError,
    slotsOfDay,
    toPayload,
} from '../../../../components/notices/onCallRoster';
import type { SlotDraft } from '../../../../components/notices/onCallRoster';

/**
 * Notifications → On call (#649 AP6, D-NTF-10/-11): the operator's one
 * roster. The weekly pattern is edited as a grid of weekdays and saved as a
 * whole; exceptions (swap, holiday, event weekend) replace the pattern in
 * their range and are added and removed one by one, an exception without a
 * person being an explicit gap. Times are on the roster's clock (`zone`). A
 * stage with the "on call" target reads this plan when it fires; a gap makes
 * the stage reach nobody and the next stage follow at once.
 */
type Props = {
    zone: string;
    slots: Konventix.Messaging.Data.OnCallSlotData[];
    overrides: Konventix.Messaging.Data.OnCallOverrideData[];
    onCall: {
        members: Konventix.Messaging.Data.ChainMemberData[];
        overridden: boolean;
        asOf: string;
    };
    gaps: { startsAt: string; endsAt: string }[];
    limits: { maxSlots: number; maxPeople: number };
};

const props = defineProps<Props>();
const ask = useConfirm();

const info = reactive<MemberInfoMap>({});

for (const slot of props.slots) {
    for (const member of slot.members) {
        info[member.id] = {
            name: member.name,
            email: member.email,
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
    lacksAccess?: string[];
}): void {
    Object.assign(info, rememberMember(info, hit));
}

const pattern = useForm<{ slots: SlotDraft[] }>({
    slots: draftSlots(props.slots),
});

useUnsavedChanges(() => pattern.isDirty);

const days = computed(() =>
    WEEKDAYS.map((weekday) => ({
        weekday,
        name: WEEKDAY_NAMES[weekday],
        entries: slotsOfDay(pattern.slots, weekday),
    })),
);

function nameOf(userId: string): string {
    return info[userId]?.name ?? trans('Deleted account');
}

function addMember(
    key: string,
    hit: { id: string; name: string; email: string; lacksAccess?: string[] },
): void {
    remember(hit);
    pattern.slots = addPerson(pattern.slots, key, hit.id);
}

function savePatternForm(): void {
    pattern
        .transform(() => toPayload(pattern.slots))
        .put(savePattern().url, {
            preserveScroll: true,
            onSuccess: () => pattern.defaults(),
        });
}

const exception = useForm<{
    startsAt: string;
    endsAt: string;
    userIds: string[];
    note: string;
}>({ startsAt: '', endsAt: '', userIds: [], note: '' });

function addExceptionMember(hit: {
    id: string;
    name: string;
    email: string;
    lacksAccess?: string[];
}): void {
    remember(hit);

    if (!exception.userIds.includes(hit.id)) {
        exception.userIds.push(hit.id);
    }
}

function addException(): void {
    exception.post(storeOverride().url, {
        preserveScroll: true,
        onSuccess: () => exception.reset(),
    });
}

async function removeException(
    override: Konventix.Messaging.Data.OnCallOverrideData,
): Promise<void> {
    const confirmed = await ask({
        title: trans('Remove this exception?'),
        confirmLabel: trans('Remove'),
        destructive: true,
    });

    if (confirmed) {
        router.delete(destroyOverride(override.id).url, {
            preserveScroll: true,
        });
    }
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
                            <span class="font-medium">{{
                                member.name ?? $t('Deleted account')
                            }}</span>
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

        <form class="flex flex-col gap-4" @submit.prevent="savePatternForm">
            <h2 class="text-lg font-semibold">{{ $t('Weekly pattern') }}</h2>
            <p class="text-sm text-text-muted">
                {{
                    $t(
                        'Times are on the clock of :zone. A slot that ends at or before its start runs past midnight into the next day.',
                        { zone },
                    )
                }}
            </p>

            <div class="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-4">
                <Card v-for="day in days" :key="day.weekday">
                    <CardHeader>
                        <CardTitle class="text-base">{{
                            $t(day.name)
                        }}</CardTitle>
                    </CardHeader>
                    <CardContent class="flex flex-col gap-4">
                        <p
                            v-if="day.entries.length === 0"
                            class="text-sm text-text-muted"
                        >
                            {{ $t('No slot starts on this day.') }}
                        </p>

                        <div
                            v-for="{ slot, index } in day.entries"
                            :key="slot.key"
                            class="flex flex-col gap-2 rounded-md border p-3"
                        >
                            <div class="flex items-end gap-2">
                                <div class="grid gap-1">
                                    <Label :for="`slot-start-${slot.key}`">{{
                                        $t('From')
                                    }}</Label>
                                    <Input
                                        :id="`slot-start-${slot.key}`"
                                        v-model="slot.startsAt"
                                        type="time"
                                        required
                                    />
                                </div>
                                <div class="grid gap-1">
                                    <Label :for="`slot-end-${slot.key}`">{{
                                        $t('To')
                                    }}</Label>
                                    <Input
                                        :id="`slot-end-${slot.key}`"
                                        v-model="slot.endsAt"
                                        type="time"
                                        required
                                    />
                                </div>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    :aria-label="
                                        $t('Remove the slot from :time', {
                                            time: slot.startsAt,
                                        })
                                    "
                                    @click="
                                        pattern.slots = removeSlot(
                                            pattern.slots,
                                            slot.key,
                                        )
                                    "
                                >
                                    <X class="size-4" />
                                </Button>
                            </div>
                            <p
                                v-if="crossesMidnight(slot)"
                                class="text-xs text-text-muted"
                            >
                                {{ $t('Ends the next day.') }}
                            </p>
                            <InputError
                                :message="
                                    slotError(pattern.errors, index, 'startsAt')
                                "
                            />
                            <InputError
                                :message="
                                    slotError(pattern.errors, index, 'endsAt')
                                "
                            />

                            <ul class="flex flex-col gap-1">
                                <li
                                    v-for="userId in slot.userIds"
                                    :key="userId"
                                    class="flex items-center justify-between gap-2 text-sm"
                                >
                                    <span class="truncate">{{
                                        nameOf(userId)
                                    }}</span>
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="icon"
                                        :aria-label="
                                            $t('Remove :name from the slot', {
                                                name: nameOf(userId),
                                            })
                                        "
                                        @click="
                                            pattern.slots = removePerson(
                                                pattern.slots,
                                                slot.key,
                                                userId,
                                            )
                                        "
                                    >
                                        <X class="size-4" />
                                    </Button>
                                </li>
                            </ul>
                            <div class="grid gap-1">
                                <Label :for="`slot-add-${slot.key}`">{{
                                    $t('Add a person')
                                }}</Label>
                                <UserSearchCombobox
                                    :id="`slot-add-${slot.key}`"
                                    :model-value="''"
                                    :search-url="searchUrl"
                                    clear-on-pick
                                    @pick="(hit) => addMember(slot.key, hit)"
                                />
                            </div>
                            <InputError
                                :message="
                                    slotError(pattern.errors, index, 'userIds')
                                "
                            />
                        </div>

                        <Button
                            type="button"
                            variant="outline"
                            :disabled="pattern.slots.length >= limits.maxSlots"
                            @click="
                                pattern.slots = addSlot(
                                    pattern.slots,
                                    day.weekday,
                                )
                            "
                        >
                            {{ $t('Add a slot') }}
                        </Button>
                    </CardContent>
                </Card>
            </div>

            <p v-if="pattern.errors.slots" class="text-sm text-destructive">
                {{ pattern.errors.slots }}
            </p>

            <div class="flex flex-wrap items-center gap-3">
                <Button type="submit" :disabled="pattern.processing">
                    {{ $t('Save the weekly pattern') }}
                </Button>
                <span
                    v-if="pattern.isDirty"
                    role="status"
                    class="text-sm text-warning"
                    >{{ $t('Unsaved changes') }}</span
                >
            </div>
        </form>

        <Card>
            <CardHeader>
                <CardTitle>{{ $t('Exceptions') }}</CardTitle>
            </CardHeader>
            <CardContent class="flex flex-col gap-6">
                <p class="text-sm text-text-muted">
                    {{
                        $t(
                            'An exception replaces the weekly pattern in its time range: a swap, a holiday, an event weekend. Without a person it is an explicit gap.',
                        )
                    }}
                </p>

                <ul
                    v-if="overrides.length > 0"
                    class="flex flex-col divide-y"
                    data-test="on-call-overrides"
                >
                    <li
                        v-for="override in overrides"
                        :key="override.id"
                        class="flex items-center justify-between gap-3 py-2 text-sm"
                    >
                        <div class="flex min-w-0 flex-col">
                            <span class="font-medium">
                                {{
                                    formatEventRange(
                                        override.startsAt,
                                        override.endsAt,
                                        zone,
                                        { zoneHint: false },
                                    )
                                }}
                                <span
                                    v-if="override.active"
                                    class="ml-2 text-xs text-warning"
                                    >{{ $t('running now') }}</span
                                >
                            </span>
                            <span class="truncate">
                                {{
                                    override.member === null
                                        ? $t('Nobody (a gap)')
                                        : (override.member.name ??
                                          $t('Deleted account'))
                                }}
                                <template v-if="override.note">
                                    · {{ override.note }}
                                </template>
                            </span>
                        </div>
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            :aria-label="$t('Remove this exception')"
                            @click="removeException(override)"
                        >
                            <X class="size-4" />
                        </Button>
                    </li>
                </ul>
                <p v-else class="text-sm">
                    {{ $t('No exceptions yet.') }}
                </p>

                <form
                    class="grid max-w-xl gap-4"
                    @submit.prevent="addException"
                >
                    <h3 class="text-sm font-medium">
                        {{ $t('Add an exception') }}
                    </h3>
                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <div class="grid gap-1">
                            <Label for="exception-start">{{
                                $t('From')
                            }}</Label>
                            <Input
                                id="exception-start"
                                v-model="exception.startsAt"
                                type="datetime-local"
                                required
                            />
                            <InputError :message="exception.errors.startsAt" />
                        </div>
                        <div class="grid gap-1">
                            <Label for="exception-end">{{ $t('To') }}</Label>
                            <Input
                                id="exception-end"
                                v-model="exception.endsAt"
                                type="datetime-local"
                                required
                            />
                            <InputError :message="exception.errors.endsAt" />
                        </div>
                    </div>

                    <div class="grid gap-1">
                        <Label for="exception-person">{{
                            $t('Who is on call instead')
                        }}</Label>
                        <ul class="flex flex-col gap-1">
                            <li
                                v-for="userId in exception.userIds"
                                :key="userId"
                                class="flex items-center justify-between gap-2 text-sm"
                            >
                                <span class="truncate">{{
                                    nameOf(userId)
                                }}</span>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    :aria-label="
                                        $t('Remove :name from the exception', {
                                            name: nameOf(userId),
                                        })
                                    "
                                    @click="
                                        exception.userIds =
                                            exception.userIds.filter(
                                                (id) => id !== userId,
                                            )
                                    "
                                >
                                    <X class="size-4" />
                                </Button>
                            </li>
                        </ul>
                        <p
                            v-if="exception.userIds.length === 0"
                            class="text-xs text-text-muted"
                        >
                            {{
                                $t(
                                    'Nobody picked: nobody is on call in this range.',
                                )
                            }}
                        </p>
                        <UserSearchCombobox
                            id="exception-person"
                            :model-value="''"
                            :search-url="searchUrl"
                            clear-on-pick
                            @pick="addExceptionMember"
                        />
                        <InputError :message="exception.errors.userIds" />
                    </div>

                    <div class="grid gap-1">
                        <Label for="exception-note">{{ $t('Note') }}</Label>
                        <Input
                            id="exception-note"
                            v-model="exception.note"
                            maxlength="255"
                        />
                        <InputError :message="exception.errors.note" />
                    </div>

                    <div>
                        <Button type="submit" :disabled="exception.processing">
                            {{ $t('Add the exception') }}
                        </Button>
                    </div>
                </form>
            </CardContent>
        </Card>
    </div>
</template>
