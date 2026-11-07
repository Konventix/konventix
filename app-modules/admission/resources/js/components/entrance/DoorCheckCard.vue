<script setup lang="ts">
import { ArrowDown, ArrowUp, Trash2 } from '@lucide/vue';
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
import { useFormField } from '@/composables/useFormField';

/**
 * One row of the event-wide door checks form (see the DoorChecks page): its
 * label, when it is asked, and the move/remove buttons. The page owns the
 * form; this only shows a row and writes its two fields back through
 * `v-model`. `errors` is the form's error bag, read by `checks.<index>.*`.
 */
const props = defineProps<{
    index: number;
    count: number;
    labelMax: number;
    errors: Record<string, string>;
}>();

const emit = defineEmits<{ move: [by: -1 | 1]; remove: [] }>();

const label = defineModel<string>('label', { required: true });
const scope = defineModel<Konventix.Admission.Data.EventDoorCheckData['scope']>(
    'scope',
    { required: true },
);

function fieldFor(name: string) {
    return useFormField(name, { scope: `check-${props.index}` });
}

function errorOf(name: string): string | undefined {
    return props.errors[`checks.${props.index}.${name}`];
}

/**
 * The label input's wiring: a row-level `key` refusal (stale editor) has no
 * field of its own, so the label input carries it too — invalid, and
 * described by both messages.
 */
function labelAttrs() {
    const labelField = fieldFor('label');
    const attrs = labelField.inputAttrs(errorOf('label') ?? errorOf('key'));
    const ids = [
        errorOf('label') ? labelField.errorId : null,
        errorOf('key') ? fieldFor('key').errorId : null,
    ].filter((id): id is string => id !== null);

    return {
        ...attrs,
        'aria-describedby': ids.length > 0 ? ids.join(' ') : undefined,
    };
}
</script>

<template>
    <Card>
        <CardContent class="flex flex-col gap-4 pt-6">
            <div class="grid grid-cols-1 gap-4 md:grid-cols-[1fr_16rem]">
                <div class="grid gap-2">
                    <Label :for="fieldFor('label').id">{{
                        $t('Check :position', {
                            position: String(index + 1),
                        })
                    }}</Label>
                    <Input
                        v-model="label"
                        :maxlength="labelMax"
                        :placeholder="$t('e.g. Wristband handed out')"
                        v-bind="labelAttrs()"
                    />
                    <InputError
                        :id="fieldFor('label').errorId"
                        :message="errorOf('label')"
                    />
                </div>
                <div class="grid gap-2">
                    <Label :for="fieldFor('scope').id">{{ $t('Asked') }}</Label>
                    <Select v-model="scope">
                        <SelectTrigger
                            v-bind="
                                fieldFor('scope').inputAttrs(errorOf('scope'))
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
                        :id="fieldFor('scope').errorId"
                        :message="errorOf('scope')"
                    />
                </div>
            </div>
            <InputError
                :id="fieldFor('key').errorId"
                :message="errorOf('key')"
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
                    @click="emit('move', -1)"
                >
                    <ArrowUp class="size-4" />
                </Button>
                <Button
                    type="button"
                    variant="outline"
                    size="icon-sm"
                    :disabled="index === count - 1"
                    :aria-label="
                        $t('Move check :position down', {
                            position: String(index + 1),
                        })
                    "
                    @click="emit('move', 1)"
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
                    @click="emit('remove')"
                >
                    <Trash2 class="size-4" />
                </Button>
            </div>
        </CardContent>
    </Card>
</template>
