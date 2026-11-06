<script setup lang="ts">
import type { InertiaForm } from '@inertiajs/vue3';
import { Plus, X } from '@lucide/vue';
import { ref, computed } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { couponTargetKindLabel } from '../../lib/labels';
import { couponTargetDisplay as display } from './couponEditor';
import type { CouponFormFields } from './couponEditor';

/**
 * The "What it applies to" card of the coupon editor: the targets chosen so
 * far and the pickers to add one from Platform's target directory.
 */
const props = defineProps<{
    couponForm: InertiaForm<CouponFormFields>;
    targetKinds: string[];
    targetOptions: Konventix.Platform.Data.TargetOptionData[];
}>();
// The form is the page's to mutate; this card only binds its own fields.
const form = props.couponForm;

const pickKind = ref(props.targetKinds[0] ?? 'event');
const pickTarget = ref('');
const pickOptions = computed(() =>
    props.targetOptions.filter(
        (option) =>
            option.kind === pickKind.value &&
            !form.targets.some(
                (target) =>
                    target.kind === option.kind &&
                    target.targetId === option.id,
            ),
    ),
);

function addTarget(): void {
    const option = pickOptions.value.find((o) => o.id === pickTarget.value);

    if (!option) {
        return;
    }

    form.targets = [
        ...form.targets,
        { kind: option.kind, targetId: option.id, label: option.label },
    ];
    pickTarget.value = '';
}

function removeTarget(index: number): void {
    form.targets = form.targets.filter((_, i) => i !== index);
}

function errorFor(path: string): string | undefined {
    return (form.errors as Record<string, string>)[path];
}
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('What it applies to') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-4">
            <p v-if="form.targets.length === 0" class="text-sm text-text-muted">
                {{
                    $t(
                        'No targets: the coupon applies to everything this brand sells.',
                    )
                }}
            </p>
            <ul v-else class="flex flex-wrap gap-2">
                <li
                    v-for="(target, index) in form.targets"
                    :key="`${target.kind}:${target.targetId}`"
                    class="flex items-center gap-2 rounded-full border border-border bg-surface-raised px-3 py-1 text-sm"
                >
                    <span class="text-xs text-text-muted">{{
                        couponTargetKindLabel(target.kind)
                    }}</span>
                    <span
                        :class="
                            target.label === null ? 'text-warning' : undefined
                        "
                        >{{
                            display(target.kind, target.targetId, target.label)
                        }}</span
                    >
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        class="size-5"
                        @click="removeTarget(index)"
                    >
                        <X class="size-3" />
                        <span class="sr-only">{{ $t('Remove') }}</span>
                    </Button>
                    <InputError
                        :message="errorFor(`targets.${index}.targetId`)"
                    />
                </li>
            </ul>
            <div class="flex flex-wrap items-end gap-2">
                <div class="grid gap-1">
                    <Label for="coupon-target-kind">{{ $t('Kind') }}</Label>
                    <NativeSelect id="coupon-target-kind" v-model="pickKind">
                        <option
                            v-for="kind in props.targetKinds"
                            :key="kind"
                            :value="kind"
                        >
                            {{ couponTargetKindLabel(kind) }}
                        </option>
                    </NativeSelect>
                </div>
                <div class="grid min-w-56 gap-1">
                    <Label for="coupon-target">{{ $t('Target') }}</Label>
                    <NativeSelect id="coupon-target" v-model="pickTarget">
                        <option value="" disabled>
                            {{ $t('Pick one…') }}
                        </option>
                        <option
                            v-for="option in pickOptions"
                            :key="option.id"
                            :value="option.id"
                        >
                            {{ option.label }}
                        </option>
                    </NativeSelect>
                </div>
                <Button
                    type="button"
                    variant="outline"
                    :disabled="pickTarget === ''"
                    @click="addTarget"
                >
                    <Plus class="size-4" />
                    {{ $t('Add') }}
                </Button>
            </div>
        </CardContent>
    </Card>
</template>
