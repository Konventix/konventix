<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { X } from '@lucide/vue';
import { computed } from 'vue';
import UserSearchCombobox from '@/components/admin/UserSearchCombobox.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { pattern as savePattern } from '@/routes/admin/notifications/on-call';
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
} from '../../notices/onCallRoster';
import type { SlotDraft } from '../../notices/onCallRoster';

/**
 * The weekly pattern of the on-call roster (#649 AP6): a grid of weekdays
 * edited as a whole and saved as a whole. Names and the member lookup belong
 * to the page, which shares them with the exceptions form.
 */
const props = defineProps<{
    slots: Konventix.Messaging.Data.OnCallSlotData[];
    zone: string;
    limits: Konventix.Messaging.Data.OnCallLimitsData;
    nameOf: (userId: string) => string;
    remember: (hit: {
        id: string;
        name: string;
        email: string;
        lacksAccess?: string[];
    }) => void;
    searchUrl: (term: string) => string;
}>();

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

function addMember(
    key: string,
    hit: { id: string; name: string; email: string; lacksAccess?: string[] },
): void {
    props.remember(hit);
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
</script>

<template>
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
                    <CardTitle class="text-base">{{ $t(day.name) }}</CardTitle>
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
                            pattern.slots = addSlot(pattern.slots, day.weekday)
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
</template>
