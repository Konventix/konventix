<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { Trash2 } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { useConfirm } from '@/composables/useConfirm';
import { destroy as destroyCategory } from '@/routes/admin/faq/categories';

const props = defineProps<{
    category: Konventix.Faq.Data.FaqCategoryEditData;
    entryCount: number;
}>();

const page = usePage();

const ask = useConfirm();

async function destroy(): Promise<void> {
    if (
        !(await ask({
            title:
                props.entryCount > 0
                    ? trans(
                          'Delete this category with all its questions? This cannot be undone.',
                      )
                    : trans('Delete this category? This cannot be undone.'),
            confirmLabel: trans('Delete'),
            cancelLabel: trans('Keep it'),
            destructive: true,
        }))
    ) {
        return;
    }

    router.delete(destroyCategory(props.category.id).url, {
        data: { with_entries: props.entryCount > 0 },
        preserveScroll: true,
    });
}
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Delete') }}</CardTitle>
        </CardHeader>
        <CardContent class="grid gap-3">
            <p class="text-sm text-text-muted">
                {{
                    $t('Deleting the category also deletes all its questions.')
                }}
            </p>
            <div>
                <Button type="button" variant="destructive" @click="destroy">
                    <Trash2 class="size-4" />
                    {{ $t('Delete category') }}
                </Button>
            </div>
            <InputError
                :message="
                    (page.props.errors as Record<string, string>).category
                "
            />
        </CardContent>
    </Card>
</template>
