<script setup lang="ts">
import { computed } from 'vue';
import InputError from '@/components/InputError.vue';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { useFormField } from '@/composables/useFormField';

/**
 * Resources' contribution to `registration.type-editor.seating-fields`
 * (design §7.1, §9.3): which categories a seating grant may choose from,
 * and whether the registrant picks or the operator assigns. The
 * categories arrive as closure props resolved for the type's event; the
 * grant itself is Registration's and travels as `modelValue`, edited by
 * emitting a copy — this component never mutates what it was handed.
 *
 * The quantity input in the grant row above is the maximum number of
 * places (§7.1); it is not repeated here.
 *
 * **Whole row** (#611, ADR-0090, D-REG-27, D-REG-29): the switch makes the
 * grant a row grant — one whole row of `rowSeatsMin` to `rowSeatsMax` seats
 * for the type's admissions, which the card above hands in as `admissions`
 * so the sentence can say what the buyer gets ("6 people, one row of 6 to
 * 10 seats"). Turning it on starts the range at the admissions (and at two
 * at least), sets the mode to pick and the grant's quantity to one row —
 * what Registration's guards require; turning it off clears the range. The
 * guards' refusals arrive in `errors` (the grant row's own keys, prefix
 * stripped) and are shown at their fields.
 *
 * `bookablePlaces` (#282, design §12b) rides alongside each category —
 * not on `CategoryData` itself, which the picker also uses and has no
 * business showing an operator-only figure to a registrant. It is the
 * same count the category console labels "Bookable places": published,
 * not blocked, not deleted, resolved by `ResourcesServiceProvider`'s slot
 * closure from this module's own tables. It sits next to the quota
 * checkboxes' consumed/capacity figures on the same screen so an operator
 * sizing a category's Registration quota (the ceiling is now a hand-typed
 * quota capacity, not a computed one) has both numbers in view at once.
 */
type Grant = Konventix.Registration.Data.GrantData;
type Category = Konventix.Resources.Data.CategoryData & {
    bookablePlaces: number;
};

const props = withDefaults(
    defineProps<{
        modelValue: Grant;
        categories: Category[];
        disabled?: boolean;
        /** The type's admissions per registration: the people a row seats. */
        admissions?: number;
        /** This grant row's errors, keyed by field (`rowSeatsMin`, …). */
        errors?: Record<string, string>;
        /** The form path of this grant (`grants.0`), for field ids. */
        fieldPrefix?: string;
    }>(),
    { disabled: false, admissions: 0, errors: () => ({}), fieldPrefix: '' },
);

const emit = defineEmits<{
    (e: 'update:modelValue', value: Grant): void;
}>();

const selected = computed(() => props.modelValue.resourceTypeIds ?? []);

const wholeRow = computed(
    () =>
        props.modelValue.rowSeatsMin !== null ||
        props.modelValue.rowSeatsMax !== null,
);

const prefix = computed(
    () => props.fieldPrefix || `grant-${props.modelValue.role || 'seating'}`,
);
const modeField = computed(() => useFormField(`${prefix.value}.seatingMode`));
const minField = computed(() => useFormField(`${prefix.value}.rowSeatsMin`));
const maxField = computed(() => useFormField(`${prefix.value}.rowSeatsMax`));
const rowField = computed(() =>
    useFormField(`${prefix.value}.wholeRow`, { hint: true }),
);

function toggle(id: string, checked: boolean): void {
    emit('update:modelValue', {
        ...props.modelValue,
        resourceTypeIds: checked
            ? [...new Set([...selected.value, id])]
            : selected.value.filter((existing) => existing !== id),
    });
}

function setMode(mode: string): void {
    emit('update:modelValue', {
        ...props.modelValue,
        seatingMode: mode as Grant['seatingMode'],
    });
}

function setWholeRow(on: boolean): void {
    if (!on) {
        emit('update:modelValue', {
            ...props.modelValue,
            rowSeatsMin: null,
            rowSeatsMax: null,
        });

        return;
    }

    const smallest = Math.max(2, props.admissions);

    emit('update:modelValue', {
        ...props.modelValue,
        quantity: 1,
        seatingMode: 'pick' as Grant['seatingMode'],
        rowSeatsMin: smallest,
        rowSeatsMax: smallest,
    });
}

function setBound(
    bound: 'rowSeatsMin' | 'rowSeatsMax',
    raw: string | number | null,
): void {
    const value =
        raw === null || raw === '' ? null : Number.parseInt(String(raw), 10);

    emit('update:modelValue', {
        ...props.modelValue,
        [bound]: value === null || Number.isNaN(value) ? null : value,
    });
}
</script>

<template>
    <div class="grid gap-4 rounded-md bg-subtle/40 p-3 sm:grid-cols-2">
        <fieldset class="grid gap-2">
            <legend class="text-sm font-medium">
                {{ $t('Seat categories') }}
            </legend>
            <p
                v-if="props.categories.length === 0"
                class="text-sm text-text-muted"
            >
                {{
                    $t(
                        'This event has no categories yet — create them under Categories first.',
                    )
                }}
            </p>
            <div
                v-for="category in props.categories"
                :key="category.id"
                class="flex items-center gap-2"
            >
                <Checkbox
                    :id="`seating-category-${category.id}`"
                    :model-value="selected.includes(category.id)"
                    :disabled="props.disabled"
                    @update:model-value="
                        (value: boolean | 'indeterminate') =>
                            toggle(category.id, value === true)
                    "
                />
                <Label
                    :for="`seating-category-${category.id}`"
                    class="flex flex-1 items-center gap-2"
                >
                    <span
                        class="size-3 shrink-0 rounded-full border border-border"
                        :style="{ backgroundColor: `var(--${category.token})` }"
                        aria-hidden="true"
                    />
                    <span>{{ category.name }}</span>
                    <span
                        v-if="category.symbol"
                        class="text-xs text-text-muted"
                    >
                        {{ category.symbol }}
                    </span>
                    <span class="ml-auto text-xs text-text-muted">
                        {{
                            $t(':count bookable', {
                                count: String(category.bookablePlaces),
                            })
                        }}
                    </span>
                </Label>
            </div>
        </fieldset>

        <div class="grid content-start gap-2">
            <Label :for="modeField.id">
                {{ $t('Seating mode') }}
            </Label>
            <NativeSelect
                :value="props.modelValue.seatingMode ?? 'pick'"
                :disabled="props.disabled || wholeRow"
                v-bind="modeField.inputAttrs(props.errors.seatingMode)"
                @change="setMode(($event.target as HTMLSelectElement).value)"
            >
                <option value="pick">
                    {{ $t('pick — the registrant chooses') }}
                </option>
                <option value="assign">
                    {{ $t('assign — the operator seats them') }}
                </option>
            </NativeSelect>
            <InputError
                :id="modeField.errorId"
                :message="props.errors.seatingMode"
            />
            <p v-if="!wholeRow" class="text-xs text-text-muted">
                {{
                    $t(
                        'The quantity in this row is the maximum number of places. Categories freeze with the other terms once anyone has registered.',
                    )
                }}
            </p>
        </div>

        <fieldset class="grid gap-3 sm:col-span-2" data-test="whole-row">
            <legend class="sr-only">{{ $t('Whole row') }}</legend>
            <div class="flex items-center gap-2">
                <Checkbox
                    :id="rowField.id"
                    :model-value="wholeRow"
                    :disabled="props.disabled"
                    :aria-describedby="rowField.hintId"
                    @update:model-value="
                        (value: boolean | 'indeterminate') =>
                            setWholeRow(value === true)
                    "
                />
                <Label :for="rowField.id">{{ $t('Whole row') }}</Label>
            </div>
            <p :id="rowField.hintId" class="text-xs text-text-muted">
                {{
                    wholeRow
                        ? $tChoice(
                              '{1} :count person, one row of :min to :max seats. The whole row is blocked for them; holders pick their own seat in it.|[0,*] :count people, one row of :min to :max seats. The whole row is blocked for them; holders pick their own seat in it.',
                              props.admissions,
                              {
                                  min: String(
                                      props.modelValue.rowSeatsMin ?? '—',
                                  ),
                                  max: String(
                                      props.modelValue.rowSeatsMax ?? '—',
                                  ),
                              },
                          )
                        : $t(
                              'A row ticket books one whole row of the plan for its admissions, which may have more seats than people.',
                          )
                }}
            </p>
            <div v-if="wholeRow" class="grid gap-3 sm:grid-cols-2">
                <div class="grid gap-1">
                    <Label :for="minField.id">{{
                        $t('Smallest row (seats)')
                    }}</Label>
                    <Input
                        type="number"
                        min="2"
                        :model-value="props.modelValue.rowSeatsMin"
                        :disabled="props.disabled"
                        v-bind="minField.inputAttrs(props.errors.rowSeatsMin)"
                        @update:model-value="
                            (value: string | number | null) =>
                                setBound('rowSeatsMin', value)
                        "
                    />
                    <InputError
                        :id="minField.errorId"
                        :message="props.errors.rowSeatsMin"
                    />
                </div>
                <div class="grid gap-1">
                    <Label :for="maxField.id">{{
                        $t('Largest row (seats)')
                    }}</Label>
                    <Input
                        type="number"
                        min="2"
                        :model-value="props.modelValue.rowSeatsMax"
                        :disabled="props.disabled"
                        v-bind="maxField.inputAttrs(props.errors.rowSeatsMax)"
                        @update:model-value="
                            (value: string | number | null) =>
                                setBound('rowSeatsMax', value)
                        "
                    />
                    <InputError
                        :id="maxField.errorId"
                        :message="props.errors.rowSeatsMax"
                    />
                </div>
            </div>
        </fieldset>
    </div>
</template>
