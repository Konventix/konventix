<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ArrowLeft, Trash2 } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { useConfirm } from '@/composables/useConfirm';
import { focusFirstInvalid, useFormField } from '@/composables/useFormField';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { edit as editCategory } from '@/routes/admin/faq/categories';
import {
    destroy as destroyEntry,
    store as storeEntry,
    update as updateEntry,
} from '@/routes/admin/faq/entries';
import MarkdownEditor from '../../../components/admin/MarkdownEditor.vue';

/**
 * One question, new or existing: the question, its link part, the Markdown
 * answer (with image upload and preview), who may read it, the category it
 * sits in and the publish switch.
 */
const props = defineProps<{
    brand: { id: string; name: string };
    category: { id: string; title: string };
    entry: Konventix.Faq.Data.FaqEntryEditData | null;
    categories: { id: string; title: string }[];
    canUploadImages: boolean;
}>();

const form = useForm({
    question: props.entry?.question ?? '',
    slug: props.entry?.slug ?? '',
    answer: props.entry?.answer ?? '',
    visibility: (props.entry?.visibility ?? 'public') as string,
    published: props.entry?.published ?? false,
    categoryId: props.entry?.categoryId ?? props.category.id,
});

useUnsavedChanges(() => form.isDirty);

const questionField = useFormField('question', { scope: 'faq-entry' });
const slugField = useFormField('slug', { scope: 'faq-entry', hint: true });
const answerField = useFormField('answer', { scope: 'faq-entry' });
const visibilityField = useFormField('visibility', {
    scope: 'faq-entry',
    hint: true,
});
const categoryField = useFormField('categoryId', { scope: 'faq-entry' });

function submit(): void {
    const options = {
        preserveScroll: true,
        onError: () => void focusFirstInvalid(),
    };

    if (props.entry === null) {
        form.post(storeEntry(props.category.id).url, options);

        return;
    }

    form.put(updateEntry(props.entry.id).url, options);
}

const ask = useConfirm();

async function destroy(): Promise<void> {
    if (
        props.entry === null ||
        !(await ask({
            title: trans('Delete this question? This cannot be undone.'),
            confirmLabel: trans('Delete'),
            cancelLabel: trans('Keep it'),
            destructive: true,
        }))
    ) {
        return;
    }

    router.delete(destroyEntry(props.entry.id).url, { preserveScroll: true });
}
</script>

<template>
    <Head :title="props.entry?.question ?? $t('New question')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="props.entry?.question ?? $t('New question')"
            :description="`${props.brand.name} · ${props.category.title}`"
        >
            <Button variant="outline" as-child>
                <Link :href="editCategory(props.category.id).url">
                    <ArrowLeft class="size-4" />
                    {{ props.category.title }}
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
                        <Label :for="questionField.id">{{
                            $t('Question')
                        }}</Label>
                        <Input
                            v-model="form.question"
                            v-bind="
                                questionField.inputAttrs(form.errors.question)
                            "
                            maxlength="300"
                        />
                        <InputError
                            :id="questionField.errorId"
                            :message="form.errors.question"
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
                                    'Lowercase letters, digits and hyphens; part of the link to this question.',
                                )
                            }}
                        </p>
                        <InputError
                            :id="slugField.errorId"
                            :message="form.errors.slug"
                        />
                    </div>
                    <div class="grid gap-2">
                        <Label :for="answerField.id">{{ $t('Answer') }}</Label>
                        <MarkdownEditor
                            v-model="form.answer"
                            :brand-id="props.brand.id"
                            :can-upload-images="props.canUploadImages"
                            :field-attrs="
                                answerField.inputAttrs(form.errors.answer)
                            "
                        />
                        <InputError
                            :id="answerField.errorId"
                            :message="form.errors.answer"
                        />
                    </div>
                    <div class="grid gap-2">
                        <Label :for="visibilityField.id">{{
                            $t('Visible to')
                        }}</Label>
                        <NativeSelect
                            v-model="form.visibility"
                            v-bind="
                                visibilityField.inputAttrs(
                                    form.errors.visibility,
                                )
                            "
                        >
                            <option value="public">{{ $t('Everyone') }}</option>
                            <option value="members">
                                {{ $t('Signed-in members of the brand') }}
                            </option>
                        </NativeSelect>
                        <p
                            :id="visibilityField.hintId"
                            class="text-xs text-text-muted"
                        >
                            {{
                                $t(
                                    'Members means people who are signed in to this brand; everybody else does not see the question at all.',
                                )
                            }}
                        </p>
                        <InputError
                            :id="visibilityField.errorId"
                            :message="form.errors.visibility"
                        />
                    </div>
                    <div v-if="props.entry !== null" class="grid gap-2">
                        <Label :for="categoryField.id">{{
                            $t('Category')
                        }}</Label>
                        <NativeSelect
                            v-model="form.categoryId"
                            v-bind="
                                categoryField.inputAttrs(form.errors.categoryId)
                            "
                        >
                            <option
                                v-for="option in props.categories"
                                :key="option.id"
                                :value="option.id"
                            >
                                {{ option.title }}
                            </option>
                        </NativeSelect>
                        <InputError
                            :id="categoryField.errorId"
                            :message="form.errors.categoryId"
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

        <Card v-if="props.entry !== null" class="max-w-3xl">
            <CardHeader>
                <CardTitle>{{ $t('Delete') }}</CardTitle>
            </CardHeader>
            <CardContent>
                <Button type="button" variant="destructive" @click="destroy">
                    <Trash2 class="size-4" />
                    {{ $t('Delete question') }}
                </Button>
            </CardContent>
        </Card>
    </div>
</template>
