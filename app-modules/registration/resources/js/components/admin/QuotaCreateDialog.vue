<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { Plus } from '@lucide/vue';
import { computed, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { useConsoleSelection } from '@/composables/useConsoleSelection';
import { preselectBrandId } from '@/lib/selectionFilters';
import { store as storeQuota } from '@/routes/admin/quotas';
import { categoryLabel } from '../../lib/quotaCategories';
import type { CategoryOption } from '../../lib/quotaCategories';
/** The "New quota" button and its dialog. */
const props = defineProps<{
    brands: { id: string; name: string }[];
    categoriesByBrand: Record<string, CategoryOption[]>;
}>();

const selection = useConsoleSelection();

const createOpen = ref(false);

const createForm = useForm({
    brand_id: preselectBrandId(props.brands, selection.value?.brandId),
    name: '',
    capacity: 100,
    resourceTypeId: null as string | null,
});

const createCategories = computed<CategoryOption[]>(
    () => props.categoriesByBrand[createForm.brand_id] ?? [],
);

function create(): void {
    createForm.post(storeQuota().url, {
        preserveScroll: true,
        onSuccess: () => {
            createForm.reset();
            createOpen.value = false;
        },
    });
}
</script>

<template>
    <Dialog v-model:open="createOpen">
        <DialogTrigger as-child>
            <Button>
                <Plus class="size-4" />
                {{ $t('New quota') }}
            </Button>
        </DialogTrigger>
        <DialogContent>
            <DialogHeader>
                <DialogTitle>{{ $t('Create quota') }}</DialogTitle>
            </DialogHeader>
            <form class="flex flex-col gap-4" @submit.prevent="create">
                <div class="grid gap-2">
                    <Label for="quota-brand">{{ $t('Brand') }}</Label>
                    <NativeSelect
                        id="quota-brand"
                        v-model="createForm.brand_id"
                    >
                        <option
                            v-for="brand in brands"
                            :key="brand.id"
                            :value="brand.id"
                        >
                            {{ brand.name }}
                        </option>
                    </NativeSelect>
                    <InputError :message="createForm.errors.brand_id" />
                </div>
                <div class="grid gap-2">
                    <Label for="quota-name">{{ $t('Name') }}</Label>
                    <Input id="quota-name" v-model="createForm.name" />
                    <InputError :message="createForm.errors.name" />
                </div>
                <div class="grid gap-2">
                    <Label for="quota-category">{{ $t('Category') }}</Label>
                    <NativeSelect
                        id="quota-category"
                        v-model="createForm.resourceTypeId"
                    >
                        <option :value="null">
                            {{ $t('No category — a plain quota') }}
                        </option>
                        <option
                            v-for="category in createCategories"
                            :key="category.id"
                            :value="category.id"
                        >
                            {{ categoryLabel(category) }}
                        </option>
                    </NativeSelect>
                    <InputError :message="createForm.errors.resourceTypeId" />
                </div>
                <div class="grid gap-2">
                    <Label for="quota-capacity">{{ $t('Capacity') }}</Label>
                    <Input
                        id="quota-capacity"
                        v-model.number="createForm.capacity"
                        type="number"
                        min="0"
                    />
                    <InputError :message="createForm.errors.capacity" />
                </div>
                <Button type="submit" :disabled="createForm.processing">
                    {{ $t('Create') }}
                </Button>
            </form>
        </DialogContent>
    </Dialog>
</template>
