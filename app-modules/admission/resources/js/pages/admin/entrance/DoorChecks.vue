<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { ArrowDown, ArrowUp, Plus, Trash2 } from '@lucide/vue';
import { computed } from 'vue';
import DoorCheckController from '@/actions/Konventix/Admission/Http/Controllers/Admin/DoorCheckController';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { focusFirstInvalid, useFormField } from '@/composables/useFormField';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import EntranceTabs from '../../../components/entrance/EntranceTabs.vue';

type Check = Konventix.Admission.Data.EventDoorCheckData;
type Scope = Check['scope'];

/**
 * The event-wide door checks (spec §4.4, D-ENT-05): what every guest is asked
 * at the door and at the console desk on top of what their ticket type
 * declares (ADR-0066). `first_entry` checks (wristband, deposit) are owed
 * until the guest has entered once; `every_entry` at every entry. "Not done"
 * is recorded and the guest is still let in.
 *
 * The list is saved as a whole. A row keeps its `key` through renames and
 * reorders — the server minted it, and answers on past check-ins are stored
 * under it — while a new row has none until saved. `uid` is client-only: it
 * keys the `v-for` so a reorder does not swap the inputs' contents, and is
 * stripped before posting.
 */
const props = defineProps<{
    tabs: Konventix.Admission.Data.EntranceTabsData;
    event: { id: string; name: string };
    checks: Check[];
    limits: { max: number; labelMax: number };
}>();

// local-type: the editable row of the form: a client-only `uid` and a `key` that is null until the server mints it
type Row = { uid: string; key: string | null; label: string; scope: Scope };

function rowsOf(checks: Check[]): Row[] {
    return checks.map((check) => ({
        uid: check.key,
        key: check.key,
        label: check.label,
        scope: check.scope,
    }));
}

const form = useForm<{ checks: Row[] }>({ checks: rowsOf(props.checks) });

useUnsavedChanges(() => form.isDirty);

const atLimit = computed(() => form.checks.length >= props.limits.max);

function add(): void {
    if (atLimit.value) {
        return;
    }

    form.checks.push({
        uid: crypto.randomUUID(),
        key: null,
        label: '',
        scope: 'first_entry',
    });
}

function remove(index: number): void {
    form.clearErrors();
    form.checks.splice(index, 1);
}

function move(index: number, by: -1 | 1): void {
    form.clearErrors();
    const target = index + by;

    if (target < 0 || target >= form.checks.length) {
        return;
    }

    const [row] = form.checks.splice(index, 1);
    form.checks.splice(target, 0, row);
}

function fieldFor(index: number, name: string) {
    return useFormField(name, { scope: `check-${index}` });
}

function errorOf(index: number, name: string): string | undefined {
    return (form.errors as Record<string, string>)[`checks.${index}.${name}`];
}

/**
 * The label input's wiring: a row-level `key` refusal (stale editor) has no
 * field of its own, so the label input carries it too — invalid, and
 * described by both messages.
 */
function labelAttrs(index: number) {
    const label = fieldFor(index, 'label');
    const attrs = label.inputAttrs(
        errorOf(index, 'label') ?? errorOf(index, 'key'),
    );
    const ids = [
        errorOf(index, 'label') ? label.errorId : null,
        errorOf(index, 'key') ? fieldFor(index, 'key').errorId : null,
    ].filter((id): id is string => id !== null);

    return {
        ...attrs,
        'aria-describedby': ids.length > 0 ? ids.join(' ') : undefined,
    };
}

function submit(): void {
    form.transform((data) => ({
        checks: data.checks.map(({ key, label, scope }) => ({
            key,
            label,
            scope,
        })),
    })).put(DoorCheckController.update(props.event.id).url, {
        preserveScroll: true,
        onError: () => void focusFirstInvalid(),
        onSuccess: () => {
            // The redirect re-rendered the page with the saved keys.
            form.defaults({ checks: rowsOf(props.checks) });
            form.reset();
        },
    });
}
</script>

<template>
    <Head :title="$t('Door checks · :event', { event: event.name })" />

    <EntranceTabs :tabs="tabs">
        <div class="flex flex-col gap-6">
            <AdminPageHeader
                :title="$t('Door checks')"
                :description="
                    $t(
                        'Asked of every guest at the door, on top of what their ticket type declares. A check answered as not done is recorded, and the guest is still let in.',
                    )
                "
            />

            <form
                class="flex flex-col gap-4"
                data-test="door-checks-form"
                novalidate
                @submit.prevent="submit"
            >
                <p
                    v-if="form.checks.length === 0"
                    class="text-sm text-text-muted"
                >
                    {{ $t('No event-wide checks yet.') }}
                </p>

                <Card v-for="(check, index) in form.checks" :key="check.uid">
                    <CardContent class="flex flex-col gap-4 pt-6">
                        <div
                            class="grid grid-cols-1 gap-4 md:grid-cols-[1fr_16rem]"
                        >
                            <div class="grid gap-2">
                                <Label :for="fieldFor(index, 'label').id">{{
                                    $t('Check :position', {
                                        position: String(index + 1),
                                    })
                                }}</Label>
                                <Input
                                    v-model="check.label"
                                    :maxlength="limits.labelMax"
                                    :placeholder="
                                        $t('e.g. Wristband handed out')
                                    "
                                    v-bind="labelAttrs(index)"
                                />
                                <InputError
                                    :id="fieldFor(index, 'label').errorId"
                                    :message="errorOf(index, 'label')"
                                />
                            </div>
                            <div class="grid gap-2">
                                <Label :for="fieldFor(index, 'scope').id">{{
                                    $t('Asked')
                                }}</Label>
                                <Select v-model="check.scope">
                                    <SelectTrigger
                                        v-bind="
                                            fieldFor(index, 'scope').inputAttrs(
                                                errorOf(index, 'scope'),
                                            )
                                        "
                                    >
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="first_entry">{{
                                            $t('At the first entry only')
                                        }}</SelectItem>
                                        <SelectItem value="every_entry">{{
                                            $t('At every entry')
                                        }}</SelectItem>
                                    </SelectContent>
                                </Select>
                                <InputError
                                    :id="fieldFor(index, 'scope').errorId"
                                    :message="errorOf(index, 'scope')"
                                />
                            </div>
                        </div>
                        <InputError
                            :id="fieldFor(index, 'key').errorId"
                            :message="errorOf(index, 'key')"
                        />
                        <div class="flex gap-2">
                            <Button
                                type="button"
                                variant="outline"
                                size="icon-sm"
                                :disabled="index === 0"
                                :aria-label="
                                    $t('Move check :position up', {
                                        position: String(index + 1),
                                    })
                                "
                                @click="move(index, -1)"
                            >
                                <ArrowUp class="size-4" />
                            </Button>
                            <Button
                                type="button"
                                variant="outline"
                                size="icon-sm"
                                :disabled="index === form.checks.length - 1"
                                :aria-label="
                                    $t('Move check :position down', {
                                        position: String(index + 1),
                                    })
                                "
                                @click="move(index, 1)"
                            >
                                <ArrowDown class="size-4" />
                            </Button>
                            <Button
                                type="button"
                                variant="outline"
                                size="icon-sm"
                                :aria-label="
                                    $t('Remove check :position', {
                                        position: String(index + 1),
                                    })
                                "
                                @click="remove(index)"
                            >
                                <Trash2 class="size-4" />
                            </Button>
                        </div>
                    </CardContent>
                </Card>

                <InputError
                    :message="(form.errors as Record<string, string>).checks"
                />

                <div class="flex flex-wrap items-center gap-3">
                    <Button
                        type="button"
                        variant="outline"
                        :disabled="atLimit"
                        data-test="add-door-check"
                        @click="add"
                    >
                        <Plus class="size-4" />
                        {{ $t('Add check') }}
                    </Button>
                    <span class="text-sm text-text-muted">
                        {{
                            $t(':count of :max checks', {
                                count: String(form.checks.length),
                                max: String(limits.max),
                            })
                        }}
                    </span>
                </div>

                <div class="flex items-center gap-3">
                    <Button type="submit" :disabled="form.processing">
                        {{ $t('Save') }}
                    </Button>
                    <p
                        v-if="form.isDirty"
                        role="status"
                        class="text-sm text-warning"
                    >
                        {{ $t('Unsaved changes') }}
                    </p>
                </div>
            </form>
        </div>
    </EntranceTabs>
</template>
