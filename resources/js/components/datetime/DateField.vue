<script setup lang="ts">
import { CalendarDays } from '@lucide/vue';
import { getActiveLanguage } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Calendar } from '@/components/ui/calendar';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import { fromCalendarValue, toCalendarValue } from '@/lib/calendarDate';
import { formatDate } from '@/lib/datetime';
import { numberLocale } from '@/lib/numberLocale';

/**
 * A calendar date, typed once and the same way everywhere (#242).
 *
 * The value is `YYYY-MM-DD`, which is what `<input type="date">` speaks and
 * what a `date` column stores — a due date, an issue date, a deadline. There
 * is deliberately no zone anywhere near it: a day is the same day in every
 * zone, and reading one as an instant is what put a repayment deadline a day
 * early for a reader west of Greenwich (#186/#197).
 *
 * The browser renders the control itself in its own locale and no attribute
 * changes that, so the operator's own format (`DD.MM.YYYY`, `MM/DD/YYYY`,
 * `YYYY-MM-DD`) is echoed underneath instead — which is also the shape the
 * date will have everywhere else it is printed.
 */
const model = defineModel<string>({ required: true });

const props = withDefaults(
    defineProps<{
        id: string;
        label: string;
        hint?: string;
        error?: string;
        required?: boolean;
        min?: string;
        max?: string;
    }>(),
    {
        hint: undefined,
        error: undefined,
        required: false,
        min: undefined,
        max: undefined,
    },
);

const hintId = computed(() => `${props.id}-hint`);
const errorId = computed(() => `${props.id}-error`);

// Whether there is a hint paragraph at all: an empty field has no echo, and
// pointing `aria-describedby` at an element that is not in the document is a
// dangling IDREF (harmless, but three files spelling one rule three ways is
// how the fourth gets it wrong).
const hasHint = computed(() => echo.value !== '' || props.hint !== undefined);

// Both ids, not one or the other: the hint is where the reader's zone and the
// echo live, and losing it at the moment the field is rejected takes the
// context away from exactly the person who needs it most (ADR-0055).
const describedBy = computed(() =>
    [hasHint.value ? hintId.value : null, props.error ? errorId.value : null]
        .filter((id): id is string => id !== null)
        .join(' '),
);
const echo = computed(() => formatDate(model.value));

// The picker sits next to the native input (which stays for keyboard entry and
// mobile pickers) and reads and writes the same `YYYY-MM-DD` string.
const pickerOpen = ref(false);
const calendarValue = computed(() => toCalendarValue(model.value));
const calendarLocale = computed(() => numberLocale(getActiveLanguage()));
const minValue = computed(() =>
    props.min === undefined ? undefined : toCalendarValue(props.min),
);
const maxValue = computed(() =>
    props.max === undefined ? undefined : toCalendarValue(props.max),
);

function pick(date: Parameters<typeof fromCalendarValue>[0]): void {
    model.value = fromCalendarValue(date);
    pickerOpen.value = false;
}
</script>

<template>
    <div class="grid gap-2">
        <Label :for="id">{{ label }}</Label>
        <div class="flex items-center gap-2">
            <Input
                :id="id"
                v-model="model"
                type="date"
                :min="min"
                :max="max"
                :required="required"
                :aria-invalid="error ? true : undefined"
                :aria-describedby="describedBy || undefined"
            />
            <Popover v-model:open="pickerOpen">
                <PopoverTrigger as-child>
                    <Button
                        type="button"
                        variant="outline"
                        size="icon"
                        class="shrink-0"
                        :aria-label="$t('Pick a date')"
                    >
                        <CalendarDays />
                    </Button>
                </PopoverTrigger>
                <PopoverContent class="w-auto">
                    <Calendar
                        :model-value="calendarValue"
                        :locale="calendarLocale"
                        :min-value="minValue"
                        :max-value="maxValue"
                        initial-focus
                        @update:model-value="pick"
                    />
                </PopoverContent>
            </Popover>
        </div>
        <p v-if="echo || hint" :id="hintId" class="text-xs text-text-muted">
            <template v-if="echo">= {{ echo }}. </template>
            <template v-if="hint">{{ hint }}</template>
        </p>
        <InputError :id="errorId" :message="error" />
    </div>
</template>
