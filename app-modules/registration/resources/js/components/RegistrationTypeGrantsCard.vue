<script setup lang="ts">
import { Plus, Trash2 } from '@lucide/vue';
import { computed } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { NativeSelect } from '@/components/ui/native-select';
import { useFormField } from '@/composables/useFormField';
import { resolveRegisteredComponent } from '@/lib/moduleComponents';
import { grantKindLabel } from '../lib/labels';

/**
 * The grants a confirmed registration of a type is entitled to (ADR-0005),
 * extracted from the type editor page (design §7.1). One row per grant:
 * kind, role, quantity. A `seating` grant additionally renders whatever
 * the `registration.type-editor.seating-fields` slot contributes —
 * Resources' category picker and mode select — bound to the grant with
 * `modelValue`/`update:modelValue`, so this module never knows what a
 * category is (ADR-0004). No contribution means Resources is off for the
 * brand, and the row says so.
 *
 * The slot also gets the type's admissions per registration (what a row
 * ticket seats), the grant row's own errors and its form path (#611): a row
 * grant's refusals belong at the slot's own fields.
 */
type Grant = Konventix.Registration.Data.GrantData;

type SlotContribution = {
    module: string;
    component: string;
    props: Record<string, unknown>;
};

const model = defineModel<Grant[]>({ required: true });

const props = defineProps<{
    kinds: string[];
    disabled: boolean;
    error?: string;
    /** The form's whole error bag; the card reads its `grants.N.field` keys. */
    errors?: Record<string, string>;
    seatingSlots: SlotContribution[];
}>();

function emptyGrant(): Grant {
    return {
        kind: 'admission',
        role: '',
        quantity: 1,
        resourceTypeId: null,
        resourceTypeIds: null,
        seatingMode: null,
        rowSeatsMin: null,
        rowSeatsMax: null,
    } as Grant;
}

const ROW_FIELDS = ['kind', 'role', 'quantity'];

/**
 * The seating grant's fields the slot shows its own errors at (#611): a row
 * grant's size range and the mode. Listed here only while a slot renders
 * the grant, so no refusal is ever lost and none is shown twice.
 */
const SLOT_FIELDS = ['seatingMode', 'rowSeatsMin', 'rowSeatsMax'];

/** The people one registration of the type admits — what a row seats. */
const admissions = computed(() =>
    model.value
        .filter((grant) => grant.kind === 'admission')
        .reduce((sum, grant) => sum + (Number(grant.quantity) || 0), 0),
);

function slotRendersFields(index: number): boolean {
    return (
        model.value[index]?.kind === 'seating' && props.seatingSlots.length > 0
    );
}

/** A grant row's errors keyed by field, for the seating slot. */
function rowErrors(index: number): Record<string, string> {
    const prefix = `grants.${index}.`;

    return Object.fromEntries(
        Object.entries(props.errors ?? {})
            .filter(([key]) => key.startsWith(prefix))
            .map(([key, message]) => [key.slice(prefix.length), message]),
    );
}

function rowError(index: number, field: string): string | undefined {
    return props.errors?.[`grants.${index}.${field}`];
}

/** Errors of a row's other fields (categories, seating mode, …). */
function rowOtherErrors(index: number): string[] {
    const prefix = `grants.${index}.`;

    return Object.entries(props.errors ?? {})
        .filter(
            ([key]) =>
                key.startsWith(prefix) &&
                !ROW_FIELDS.includes(key.slice(prefix.length)) &&
                !(
                    slotRendersFields(index) &&
                    SLOT_FIELDS.includes(key.slice(prefix.length))
                ),
        )
        .map(([, message]) => message);
}

const hasRowErrors = computed(() =>
    Object.keys(props.errors ?? {}).some((key) => key.startsWith('grants.')),
);

function rowField(index: number, field: string) {
    return useFormField(`grants.${index}.${field}`);
}

function addGrant(): void {
    model.value = [...model.value, emptyGrant()];
}

function removeGrant(index: number): void {
    model.value = model.value.filter((_, position) => position !== index);
}

function replaceGrant(index: number, next: Grant): void {
    model.value = model.value.map((grant, position) =>
        position === index ? next : grant,
    );
}

/** Switching kind resets the seating fields so a stale category list or row range never rides along. */
function changeKind(index: number, kind: string): void {
    const grant = model.value[index];
    const seating = kind === 'seating';

    replaceGrant(index, {
        ...grant,
        kind: kind as Grant['kind'],
        resourceTypeIds: seating ? (grant.resourceTypeIds ?? []) : null,
        seatingMode: seating ? (grant.seatingMode ?? 'pick') : null,
        rowSeatsMin: seating ? (grant.rowSeatsMin ?? null) : null,
        rowSeatsMax: seating ? (grant.rowSeatsMax ?? null) : null,
    } as Grant);
}
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Grants') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-4">
            <p class="text-sm text-text-muted">
                {{
                    $t(
                        'What a confirmed registration of this type is entitled to. Admission grants become badges; resource claims become bookings; a seating grant lets the registrant pick places of the chosen categories after confirmation.',
                    )
                }}
            </p>

            <p v-if="hasRowErrors" role="alert" class="text-sm text-danger">
                {{
                    $t(
                        'One or more grants are incomplete. Fill in the marked fields or remove the row.',
                    )
                }}
            </p>

            <div
                v-for="(grant, index) in model"
                :key="index"
                class="grid gap-3 rounded-md border border-border p-3 sm:grid-cols-[8rem_1fr_6rem_auto]"
            >
                <div class="flex flex-col gap-1">
                    <NativeSelect
                        :value="grant.kind"
                        :disabled="props.disabled"
                        :aria-label="$t('Grant kind')"
                        v-bind="
                            rowField(index, 'kind').memberAttrs(
                                rowError(index, 'kind'),
                            )
                        "
                        @change="
                            changeKind(
                                index,
                                ($event.target as HTMLSelectElement).value,
                            )
                        "
                    >
                        <option
                            v-for="value in props.kinds"
                            :key="value"
                            :value="value"
                        >
                            {{ grantKindLabel(value) }}
                        </option>
                    </NativeSelect>
                    <InputError
                        :id="rowField(index, 'kind').errorId"
                        :message="rowError(index, 'kind')"
                    />
                </div>
                <div class="flex flex-col gap-1">
                    <Input
                        v-model="grant.role"
                        :placeholder="$t('Role (visitor, exhibitor, crew…)')"
                        :disabled="props.disabled"
                        :aria-label="$t('Role')"
                        v-bind="
                            rowField(index, 'role').memberAttrs(
                                rowError(index, 'role'),
                            )
                        "
                    />
                    <InputError
                        :id="rowField(index, 'role').errorId"
                        :message="rowError(index, 'role')"
                    />
                </div>
                <div class="flex flex-col gap-1">
                    <Input
                        v-model.number="grant.quantity"
                        type="number"
                        min="1"
                        :disabled="props.disabled"
                        :aria-label="$t('Quantity')"
                        v-bind="
                            rowField(index, 'quantity').memberAttrs(
                                rowError(index, 'quantity'),
                            )
                        "
                    />
                    <InputError
                        :id="rowField(index, 'quantity').errorId"
                        :message="rowError(index, 'quantity')"
                    />
                </div>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    :disabled="props.disabled"
                    :aria-label="$t('Remove grant')"
                    @click="removeGrant(index)"
                >
                    <Trash2 class="size-3.5" />
                </Button>

                <InputError
                    v-for="message in rowOtherErrors(index)"
                    :key="message"
                    :message="message"
                    class="sm:col-span-4"
                />

                <template v-if="grant.kind === 'seating'">
                    <template
                        v-for="slot in props.seatingSlots"
                        :key="`${slot.module}-${slot.component}`"
                    >
                        <component
                            :is="resolveRegisteredComponent(slot.component)"
                            v-if="resolveRegisteredComponent(slot.component)"
                            class="sm:col-span-4"
                            :model-value="grant"
                            :disabled="props.disabled"
                            :admissions="admissions"
                            :errors="rowErrors(index)"
                            :field-prefix="`grants.${index}`"
                            v-bind="slot.props"
                            @update:model-value="
                                (next: Grant) => replaceGrant(index, next)
                            "
                        />
                    </template>
                    <p
                        v-if="props.seatingSlots.length === 0"
                        class="text-sm text-warning sm:col-span-4"
                    >
                        {{
                            $t(
                                'Seat categories come from the Resources module, which is switched off for this brand — a seating grant cannot be configured until it is on.',
                            )
                        }}
                    </p>
                </template>
            </div>

            <p v-if="model.length === 0" class="text-sm text-text-muted">
                {{
                    $t(
                        'No grants — a registration of this type entitles its holder to nothing yet.',
                    )
                }}
            </p>

            <div>
                <Button
                    type="button"
                    variant="outline"
                    :disabled="props.disabled"
                    @click="addGrant"
                >
                    <Plus class="size-4" />
                    {{ $t('Add grant') }}
                </Button>
            </div>

            <InputError :message="props.error" />
        </CardContent>
    </Card>
</template>
