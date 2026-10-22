<script setup lang="ts">
import { useId } from 'vue';
import InputError from '@/components/InputError.vue';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import type { BlockEditorProps } from '@/types/blocks';

type Data = Konventix.Platform.Data.Blocks.InstanceVersionBlockData;

const props = defineProps<BlockEditorProps<Data>>();
const emit = defineEmits<{ 'update:modelValue': [value: Data] }>();

const id = useId();
</script>

<template>
    <div class="grid gap-2">
        <Label :for="`${id}-prefix`">{{ $t('Text before the version') }}</Label>
        <Input
            :id="`${id}-prefix`"
            :model-value="props.modelValue.prefix ?? ''"
            :placeholder="$t('Version')"
            :aria-describedby="`${id}-prefix-hint`"
            @update:model-value="
                (v) =>
                    emit('update:modelValue', {
                        ...props.modelValue,
                        prefix: String(v) || null,
                    })
            "
        />
        <p :id="`${id}-prefix-hint`" class="text-sm text-text-muted">
            {{
                $t(
                    'Shows the version of this instance as visitors see it: the major and minor number only, for example 0.34.',
                )
            }}
        </p>
        <InputError :message="props.errors.prefix" />
    </div>
</template>
