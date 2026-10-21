<script setup lang="ts">
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { Trash2 } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import DateTimeField from '@/components/datetime/DateTimeField.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useConfirm } from '@/composables/useConfirm';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { toInstant, toLocalDateTimeInput } from '@/lib/datetime';
import {
    destroy as destroyCategory,
    index as categoriesIndex,
    update as updateCategory,
} from '@/routes/admin/product-categories';

/**
 * One shop category (F5a, D-COM-33). The default pre-order deadline is an
 * instant, typed as the reader's wall clock (`DateTimeField`) and sent as an
 * ISO instant — the shape a registration type's sales window has. A product
 * that names a deadline of its own keeps it; this one is only the default.
 */
type Category = Konventix.Commerce.Data.ProductCategoryData;

const props = defineProps<{ category: Category }>();

const form = useForm<{
    name: string;
    slug: string;
    position: number;
    description: string | null;
    defaultPreOrderDeadlineAt: string;
}>({
    name: props.category.name,
    slug: props.category.slug,
    position: props.category.position,
    description: props.category.description,
    defaultPreOrderDeadlineAt: toLocalDateTimeInput(
        props.category.defaultPreOrderDeadlineAt,
    ),
});

useUnsavedChanges(() => form.isDirty);

function submit(): void {
    form.transform((data) => ({
        ...data,
        defaultPreOrderDeadlineAt: toInstant(data.defaultPreOrderDeadlineAt),
    })).put(updateCategory(props.category.id).url, { preserveScroll: true });
}

const ask = useConfirm();

async function remove(): Promise<void> {
    if (
        !(await ask({
            title: trans('Delete “:name”? This cannot be undone.', {
                name: props.category.name,
            }),
            confirmLabel: trans('Delete'),
            destructive: true,
        }))
    ) {
        return;
    }

    router.delete(destroyCategory(props.category.id).url);
}

// The delete refusal ("still holds products") arrives under `category` in the
// page's errors — it belongs to the delete request, not to this form.
const page = usePage();
const deleteError = computed(() => page.props.errors.category);
</script>

<template>
    <Head :title="props.category.name" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="props.category.name"
            :description="
                $t('Category of :brand', { brand: props.category.brandName })
            "
        >
            <Button variant="ghost" @click="remove">
                <Trash2 class="size-4 text-danger" />
                {{ $t('Delete') }}
            </Button>
        </AdminPageHeader>

        <InputError :message="deleteError" />

        <form class="flex flex-col gap-6" @submit.prevent="submit">
            <Card>
                <CardHeader>
                    <CardTitle>{{ $t('Category') }}</CardTitle>
                </CardHeader>
                <CardContent class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div class="grid gap-2">
                        <Label for="category-name">{{ $t('Name') }}</Label>
                        <Input id="category-name" v-model="form.name" />
                        <InputError :message="form.errors.name" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="category-slug">{{ $t('Slug') }}</Label>
                        <Input id="category-slug" v-model="form.slug" />
                        <InputError :message="form.errors.slug" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="category-position">{{
                            $t('Sort position')
                        }}</Label>
                        <Input
                            id="category-position"
                            v-model.number="form.position"
                            type="number"
                            min="0"
                        />
                        <p class="text-xs text-text-muted">
                            {{
                                $t(
                                    'Categories are listed from the lowest position up; products without a category come last.',
                                )
                            }}
                        </p>
                        <InputError :message="form.errors.position" />
                    </div>
                    <div class="grid gap-2 sm:col-span-2">
                        <Label for="category-description">{{
                            $t('Description')
                        }}</Label>
                        <textarea
                            id="category-description"
                            v-model="form.description"
                            rows="3"
                            class="rounded-md border border-border bg-surface px-3 py-2 text-sm"
                        />
                        <InputError :message="form.errors.description" />
                    </div>
                    <div class="sm:col-span-2">
                        <DateTimeField
                            id="category-deadline"
                            v-model="form.defaultPreOrderDeadlineAt"
                            :label="$t('Default pre-order deadline')"
                            :hint="
                                $t(
                                    'Ordering stops at this moment for every product of the category that names no deadline of its own. Leave it empty for no deadline.',
                                )
                            "
                            :error="form.errors.defaultPreOrderDeadlineAt"
                        />
                    </div>
                </CardContent>
            </Card>

            <p class="text-sm text-text-muted">
                {{
                    $t(':count products in this category', {
                        count: String(props.category.productCount),
                    })
                }}
            </p>

            <div class="flex items-center gap-3">
                <Button type="submit" :disabled="form.processing">
                    {{ $t('Save category') }}
                </Button>
                <span
                    v-if="form.isDirty"
                    role="status"
                    class="text-sm text-warning"
                    >{{ $t('Unsaved changes') }}</span
                >
                <Link
                    :href="categoriesIndex().url"
                    class="text-sm text-text-muted hover:text-text"
                    >{{ $t('Back to categories') }}</Link
                >
            </div>
        </form>
    </div>
</template>
