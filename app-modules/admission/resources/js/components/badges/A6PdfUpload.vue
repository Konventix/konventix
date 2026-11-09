<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

/**
 * The A6 badge PDF of a level (#759, D-BDG-14): one file of two A6 pages,
 * front and back, the same for everybody and without personal data. Leave
 * room on the front for the label (about 103 x 56 mm). A form of its own, so
 * a file is stored without touching the rules form.
 */
defineProps<{
    idPrefix: string;
    uploaded: boolean;
    uploadUrl: string;
    removeUrl: string;
    /** Where the PDF in force comes from, when this level has none of its own. */
    inheritedFrom?: 'event' | 'brand' | null;
}>();

const form = useForm<{ file: File | null }>({ file: null });

function upload(url: string): void {
    form.post(url, {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => form.reset(),
    });
}
</script>

<template>
    <div class="grid gap-2" :data-test="`${idPrefix}-pdf`">
        <Label :for="`${idPrefix}-pdf-file`">{{ $t('A6 badge PDF') }}</Label>
        <p class="text-sm text-text-muted">
            {{
                $t(
                    'Two A6 pages, front and back, the same for everybody and without personal data. Leave about 103 x 56 mm free on the front for the label.',
                )
            }}
        </p>
        <p v-if="uploaded" class="text-sm" data-test="pdf-uploaded">
            {{ $t('A PDF is uploaded.') }}
        </p>
        <p
            v-else-if="inheritedFrom"
            class="text-sm text-text-muted"
            data-test="pdf-inherited"
        >
            {{ $t('No PDF of its own: the one of the brand is used.') }}
        </p>
        <p v-else class="text-sm text-warning" data-test="pdf-missing">
            {{
                $t('No PDF uploaded yet: nothing can be printed or downloaded.')
            }}
        </p>
        <div class="flex flex-wrap items-center gap-3">
            <Input
                :id="`${idPrefix}-pdf-file`"
                type="file"
                accept="application/pdf"
                class="max-w-sm"
                @change="
                    form.file =
                        ($event.target as HTMLInputElement).files?.[0] ?? null
                "
            />
            <Button
                type="button"
                variant="outline"
                size="sm"
                :disabled="form.processing || form.file === null"
                @click="upload(uploadUrl)"
            >
                {{ $t('Upload PDF') }}
            </Button>
            <Button
                v-if="uploaded"
                type="button"
                variant="ghost"
                size="sm"
                :disabled="form.processing"
                @click="form.delete(removeUrl, { preserveScroll: true })"
            >
                {{ $t('Remove PDF') }}
            </Button>
        </div>
        <InputError :message="form.errors.file" />
    </div>
</template>
