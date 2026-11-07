<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ArrowLeft } from '@lucide/vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { focusFirstInvalid, useFormField } from '@/composables/useFormField';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { index } from '@/routes/admin/faq';
import {
    store as storeCategory,
    update as updateCategory,
} from '@/routes/admin/faq/categories';
import FaqCategoryDeleteCard from '../../../components/admin/FaqCategoryDeleteCard.vue';
import FaqCategoryQuestionsCard from '../../../components/admin/FaqCategoryQuestionsCard.vue';
import { useOrderedList } from '../../../lib/useOrderedList';

/**
 * One category, new or existing: its title, link part and description, and
 * (once it exists) its questions in reading order with the publish switch.
 */
type EntryRow = Konventix.Faq.Data.FaqEntryRowData;

const props = defineProps<{
    brand: { id: string; name: string };
    category: Konventix.Faq.Data.FaqCategoryEditData | null;
    entries: EntryRow[];
}>();

const form = useForm({
    brand_id: props.brand.id,
    title: props.category?.title ?? '',
    slug: props.category?.slug ?? '',
    description: props.category?.description ?? '',
    published: props.category?.published ?? false,
});

const list = useOrderedList(() => props.entries);

useUnsavedChanges(() => form.isDirty || list.dirty.value);

const titleField = useFormField('title', { scope: 'faq-category' });
const slugField = useFormField('slug', { scope: 'faq-category', hint: true });
const descriptionField = useFormField('description', { scope: 'faq-category' });

function submit(): void {
    const options = {
        preserveScroll: true,
        onError: () => void focusFirstInvalid(),
    };

    if (props.category === null) {
        form.post(storeCategory().url, options);

        return;
    }

    form.put(updateCategory(props.category.id).url, options);
}
</script>

<template>
    <Head :title="props.category?.title ?? $t('New category')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="props.category?.title ?? $t('New category')"
            :description="props.brand.name"
        >
            <Button variant="outline" as-child>
                <Link :href="index({ query: { brand: props.brand.id } }).url">
                    <ArrowLeft class="size-4" />
                    {{ $t('All categories') }}
                </Link>
            </Button>
        </AdminPageHeader>

        <form
            class="flex max-w-3xl flex-col gap-6"
            novalidate
            @submit.prevent="submit"
        >
            <Card>
                <CardHeader>
                    <CardTitle>{{ $t('Details') }}</CardTitle>
                </CardHeader>
                <CardContent class="grid gap-4">
                    <div class="grid gap-2">
                        <Label :for="titleField.id">{{ $t('Title') }}</Label>
                        <Input
                            v-model="form.title"
                            v-bind="titleField.inputAttrs(form.errors.title)"
                            maxlength="120"
                        />
                        <InputError
                            :id="titleField.errorId"
                            :message="form.errors.title"
                        />
                    </div>
                    <div class="grid gap-2">
                        <Label :for="slugField.id">{{ $t('Link part') }}</Label>
                        <Input
                            v-model="form.slug"
                            v-bind="slugField.inputAttrs(form.errors.slug)"
                            maxlength="140"
                        />
                        <p
                            :id="slugField.hintId"
                            class="text-xs text-text-muted"
                        >
                            {{
                                $t(
                                    'Lowercase letters, digits and hyphens; part of the link to this category.',
                                )
                            }}
                        </p>
                        <InputError
                            :id="slugField.errorId"
                            :message="form.errors.slug"
                        />
                    </div>
                    <div class="grid gap-2">
                        <Label :for="descriptionField.id">
                            {{ $t('Description') }}
                        </Label>
                        <Textarea
                            v-model="form.description"
                            v-bind="
                                descriptionField.inputAttrs(
                                    form.errors.description,
                                )
                            "
                            rows="3"
                            maxlength="500"
                        />
                        <InputError
                            :id="descriptionField.errorId"
                            :message="form.errors.description"
                        />
                    </div>
                    <label class="flex items-center gap-2 text-sm">
                        <input
                            v-model="form.published"
                            type="checkbox"
                            class="size-4 rounded border-border"
                        />
                        {{ $t('Published') }}
                    </label>
                </CardContent>
            </Card>

            <div class="flex items-center gap-3">
                <Button type="submit" :disabled="form.processing">
                    {{ $t('Save') }}
                </Button>
                <span
                    v-if="form.isDirty"
                    role="status"
                    class="text-sm text-warning"
                >
                    {{ $t('Unsaved changes') }}
                </span>
            </div>
        </form>

        <template v-if="props.category !== null">
            <FaqCategoryQuestionsCard :category="props.category" :list="list" />

            <FaqCategoryDeleteCard
                :category="props.category"
                :entry-count="props.entries.length"
            />
        </template>
    </div>
</template>
