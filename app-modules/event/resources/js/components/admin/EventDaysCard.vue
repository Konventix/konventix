<script setup lang="ts">
import { Plus, Trash2 } from '@lucide/vue';
import DateField from '@/components/datetime/DateField.vue';
import TimeField from '@/components/datetime/TimeField.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { nextEventDay } from '../../lib/eventDays';
import type { EventDayRow } from '../../lib/eventDays';
/**
 * The day set (D-ADM-04). `day_ends_at` is the wire key, posted verbatim:
 * `HH:MM` when the day ends after midnight (D-HUB-01), null for 00:00 of the
 * next day. The rows live in the page's form; this edits them in place.
 */
const days = defineModel<EventDayRow[]>('days', { required: true });

const props = defineProps<{
    startsAt: string;
    endsAt: string;
    errors: Partial<Record<string, string>>;
}>();

/**
 * #668: the new row starts on the likely day, so a multi-day event is entered
 * by pressing the button, not by typing every date. The operator's own dates
 * are never rewritten; this only builds the row that is added.
 */
function addDay(): void {
    days.value.push(nextEventDay(days.value, props.startsAt, props.endsAt));
}

function removeDay(index: number): void {
    days.value.splice(index, 1);
}
</script>

<template>
    <Card class="border-border bg-surface">
        <CardHeader
            ><CardTitle>{{ $t('Days') }}</CardTitle></CardHeader
        >
        <CardContent class="flex flex-col gap-3">
            <div
                v-for="(day, index) in days"
                :key="index"
                class="flex items-end gap-2"
            >
                <DateField
                    :id="`edit-day-${index}-date`"
                    v-model="day.date"
                    :label="$t('Date')"
                    class="w-44"
                />
                <div class="grid flex-1 gap-2">
                    <Label :for="`edit-day-${index}-label`">
                        {{ $t('Label (optional)') }}
                    </Label>
                    <Input
                        :id="`edit-day-${index}-label`"
                        :model-value="day.label ?? ''"
                        @update:model-value="day.label = String($event) || null"
                    />
                </div>
                <TimeField
                    :id="`edit-day-${index}-ends`"
                    :model-value="day.day_ends_at ?? ''"
                    :label="$t('Day ends at')"
                    class="w-32"
                    :error="errors[`days.${index}.day_ends_at`]"
                    @update:model-value="
                        day.day_ends_at = String($event) || null
                    "
                />
                <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    @click="removeDay(index)"
                >
                    <Trash2 class="size-4 text-danger" />
                </Button>
            </div>
            <Button
                type="button"
                variant="secondary"
                size="sm"
                class="self-start"
                @click="addDay"
            >
                <Plus class="size-4" />
                {{ $t('Add day') }}
            </Button>
            <p class="text-xs text-text-muted">
                {{
                    $t(
                        'Empty = 00:00. Times before 12:00 mean the night after this day (03:00 = 3 a.m. after the date).',
                    )
                }}
            </p>
            <InputError :message="errors.days" />
        </CardContent>
    </Card>
</template>
