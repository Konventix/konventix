<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { Upload } from '@lucide/vue';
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
import { NativeSelect } from '@/components/ui/native-select';
import { useConsoleSelection } from '@/composables/useConsoleSelection';
import { preselectBrandId } from '@/lib/selectionFilters';
import { store as storeMedia } from '@/routes/admin/media';

/** The "Upload" dialog of the media library; it owns its form. */
const props = defineProps<{
    brands: { id: string; name: string }[];
}>();

const selection = useConsoleSelection();

const uploadOpen = ref(false);

const form = useForm<{
    brand_id: string;
    file: File | null;
    alt_text: string;
}>({
    brand_id: preselectBrandId(props.brands, selection.value?.brandId),
    file: null,
    alt_text: '',
});

function submitUpload(): void {
    form.post(storeMedia().url, {
        forceFormData: true,
        onSuccess: () => {
            form.reset('file', 'alt_text');
            uploadOpen.value = false;
        },
    });
}
</script>

<template>
    <Dialog v-model:open="uploadOpen">
        <DialogTrigger as-child>
            <Button>
                <Upload class="size-4" />
                {{ $t('Upload') }}
            </Button>
        </DialogTrigger>
        <DialogContent>
            <DialogHeader>
                <DialogTitle>{{ $t('Upload file') }}</DialogTitle>
            </DialogHeader>
            <form class="flex flex-col gap-4" @submit.prevent="submitUpload">
                <div class="grid gap-2">
                    <Label for="media-brand">{{ $t('Brand') }}</Label>
                    <NativeSelect id="media-brand" v-model="form.brand_id">
                        <option
                            v-for="brand in props.brands"
                            :key="brand.id"
                            :value="brand.id"
                        >
                            {{ brand.name }}
                        </option>
                    </NativeSelect>
                    <InputError :message="form.errors.brand_id" />
                </div>
                <div class="grid gap-2">
                    <Label for="media-file">{{ $t('File') }}</Label>
                    <!-- No SVG (#252): the server refuses it, and
                         a bare image/* would still offer it here. -->
                    <input
                        id="media-file"
                        type="file"
                        accept="image/jpeg,image/png,image/gif,image/webp,application/pdf"
                        class="text-sm"
                        @change="
                            form.file =
                                ($event.target as HTMLInputElement)
                                    .files?.[0] ?? null
                        "
                    />
                    <InputError :message="form.errors.file" />
                </div>
                <div class="grid gap-2">
                    <Label for="media-alt">{{
                        $t('Alt text (optional)')
                    }}</Label>
                    <Input id="media-alt" v-model="form.alt_text" />
                    <InputError :message="form.errors.alt_text" />
                </div>
                <Button type="submit" :disabled="form.processing">
                    {{ $t('Upload') }}
                </Button>
            </form>
        </DialogContent>
    </Dialog>
</template>
