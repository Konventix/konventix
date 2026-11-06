<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { update as updateQuota } from '@/routes/admin/quotas';
import { categoryLabel } from '../../lib/quotaCategories';
import type { CategoryOption } from '../../lib/quotaCategories';
/** The edit dialog of a quota row; the list opens it by setting `quota`. */
const quota = defineModel<Konventix.Registration.Data.QuotaRowData | null>(
    'quota',
    { required: true },
);

const props = defineProps<{
    categoriesByBrand: Record<string, CategoryOption[]>;
}>();

const editForm = useForm({
    name: '',
    capacity: 0,
    resourceTypeId: null as string | null,
});

const editCategories = computed<CategoryOption[]>(() =>
    quota.value === null
        ? []
        : (props.categoriesByBrand[quota.value.brandId] ?? []),
);

/**
 * Opening the dialog (the page sets `quota`) loads the row into the form
 * before the dialog first renders with it.
 */
watch(quota, (row) => {
    if (row === null) {
        return;
    }

    editForm.defaults({
        name: row.name,
        capacity: row.capacity,
        resourceTypeId: row.resourceTypeId,
    });
    editForm.reset();
    editForm.clearErrors();
});

function saveEdit(): void {
    if (quota.value === null) {
        return;
    }

    editForm.put(updateQuota(quota.value.id).url, {
        preserveScroll: true,
        onSuccess: () => {
            quota.value = null;
        },
    });
}
</script>

<template>
    <Dialog
        :open="quota !== null"
        @update:open="(open) => !open && (quota = null)"
    >
        <DialogContent>
            <DialogHeader>
                <DialogTitle>{{
                    $t('Edit :name', { name: quota?.name ?? '' })
                }}</DialogTitle>
            </DialogHeader>
            <form class="flex flex-col gap-4" @submit.prevent="saveEdit">
                <div class="grid gap-2">
                    <Label for="edit-quota-name">{{ $t('Name') }}</Label>
                    <Input id="edit-quota-name" v-model="editForm.name" />
                    <InputError :message="editForm.errors.name" />
                </div>
                <div class="grid gap-2">
                    <Label for="edit-quota-category">{{
                        $t('Category')
                    }}</Label>
                    <NativeSelect
                        id="edit-quota-category"
                        v-model="editForm.resourceTypeId"
                    >
                        <option :value="null">
                            {{ $t('No category — a plain quota') }}
                        </option>
                        <option
                            v-for="category in editCategories"
                            :key="category.id"
                            :value="category.id"
                        >
                            {{ categoryLabel(category) }}
                        </option>
                    </NativeSelect>
                    <InputError :message="editForm.errors.resourceTypeId" />
                </div>
                <div class="grid gap-2">
                    <Label for="edit-quota-capacity">{{
                        $t('Capacity')
                    }}</Label>
                    <Input
                        id="edit-quota-capacity"
                        v-model.number="editForm.capacity"
                        type="number"
                        :min="quota?.consumed ?? 0"
                    />
                    <p class="text-xs text-text-muted">
                        {{
                            $tChoice(
                                '{1} :count place is already taken and cannot be given back by lowering this.|[0,*] :count places are already taken and cannot be given back by lowering this.',
                                quota?.consumed ?? 0,
                            )
                        }}
                    </p>
                    <InputError :message="editForm.errors.capacity" />
                </div>
                <Button type="submit" :disabled="editForm.processing">
                    {{ $t('Save') }}
                </Button>
            </form>
        </DialogContent>
    </Dialog>
</template>
