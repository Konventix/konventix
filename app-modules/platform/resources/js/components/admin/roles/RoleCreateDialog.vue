<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { Plus } from '@lucide/vue';
import { ref } from 'vue';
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
import { store as storeRole } from '@/routes/admin/roles';

/** The "New role" dialog: a role is created for the brand the page shows. */
const props = defineProps<{
    selectedBrandId: string | null;
}>();

const createOpen = ref(false);

const createForm = useForm({
    brand_id: props.selectedBrandId ?? '',
    name: '',
});

function submitCreate(): void {
    createForm.brand_id = props.selectedBrandId ?? '';
    createForm.post(storeRole().url, {
        onSuccess: () => {
            createForm.reset('name');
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
                {{ $t('New role') }}
            </Button>
        </DialogTrigger>
        <DialogContent>
            <DialogHeader>
                <DialogTitle>{{ $t('Create role') }}</DialogTitle>
            </DialogHeader>
            <form class="flex flex-col gap-4" @submit.prevent="submitCreate">
                <div class="grid gap-2">
                    <Label for="new-role-name">{{ $t('Name') }}</Label>
                    <Input id="new-role-name" v-model="createForm.name" />
                    <InputError :message="createForm.errors.name" />
                </div>
                <p class="text-xs text-text-muted">
                    {{
                        $t(
                            'Created for the selected brand — you grant its capabilities on the next screen.',
                        )
                    }}
                </p>
                <Button type="submit" :disabled="createForm.processing">
                    {{ $t('Create') }}
                </Button>
            </form>
        </DialogContent>
    </Dialog>
</template>
