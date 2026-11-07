<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { Plus } from '@lucide/vue';
import { ref, watch } from 'vue';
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
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useConsoleSelection } from '@/composables/useConsoleSelection';
import { preselectBrandId } from '@/lib/selectionFilters';
import { store as storeEntry } from '@/routes/admin/content';
import { contentTypeLabel } from '../../lib/labels';
/**
 * The "New entry" button and its dialog. A new entry starts as a draft; the
 * body is written on the next screen.
 */
const props = defineProps<{
    brands: { id: string; name: string }[];
    types: Konventix.Content.Enums.ContentType[];
}>();

const selection = useConsoleSelection();

const open = ref(false);

const form = useForm({
    brand_id: preselectBrandId(props.brands, selection.value?.brandId),
    type: 'news',
    title: '',
    slug: '',
    teaser: null as string | null,
    body: null as string | null,
    audience: 'everyone',
    urgency: null as string | null,
    eventId: null as string | null,
    commentsEnabled: false,
});

/**
 * The slug follows the title until someone types their own; after that the
 * field is theirs. An editor renaming a headline should not silently break a
 * published URL, so this only ever fills a slug that is still untouched.
 */
const slugTouched = ref(false);

watch(
    () => form.title,
    (title) => {
        if (!slugTouched.value) {
            form.slug = title
                .toLowerCase()
                .normalize('NFKD')
                .replace(/[^a-z0-9]+/g, '-')
                .replace(/^-+|-+$/g, '');
        }
    },
);

function submit(): void {
    form.post(storeEntry().url, {
        onSuccess: () => {
            form.reset();
            slugTouched.value = false;
            open.value = false;
        },
    });
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogTrigger as-child>
            <Button>
                <Plus class="size-4" />
                {{ $t('New entry') }}
            </Button>
        </DialogTrigger>
        <DialogContent>
            <DialogHeader>
                <DialogTitle>{{ $t('Create entry') }}</DialogTitle>
            </DialogHeader>
            <form class="flex flex-col gap-4" @submit.prevent="submit">
                <div class="grid gap-2">
                    <Label for="entry-brand">{{ $t('Brand') }}</Label>
                    <Select v-model="form.brand_id">
                        <SelectTrigger id="entry-brand">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem
                                v-for="brand in props.brands"
                                :key="brand.id"
                                :value="brand.id"
                            >
                                {{ brand.name }}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                    <InputError :message="form.errors.brand_id" />
                </div>
                <div class="grid gap-2">
                    <Label for="entry-type">{{ $t('Type') }}</Label>
                    <Select v-model="form.type">
                        <SelectTrigger id="entry-type">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem
                                v-for="type in props.types"
                                :key="type"
                                :value="type"
                            >
                                {{ contentTypeLabel(type) }}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                    <InputError :message="form.errors.type" />
                </div>
                <div class="grid gap-2">
                    <Label for="entry-title">{{ $t('Title') }}</Label>
                    <Input id="entry-title" v-model="form.title" />
                    <InputError :message="form.errors.title" />
                </div>
                <div class="grid gap-2">
                    <Label for="entry-slug">{{ $t('Slug') }}</Label>
                    <Input
                        id="entry-slug"
                        v-model="form.slug"
                        @input="slugTouched = true"
                    />
                    <InputError :message="form.errors.slug" />
                </div>
                <p class="text-sm text-text-muted">
                    {{
                        $t(
                            'New entries start as drafts — write the body on the next screen, then publish from there.',
                        )
                    }}
                </p>
                <Button type="submit" :disabled="form.processing">
                    {{ $t('Create') }}
                </Button>
            </form>
        </DialogContent>
    </Dialog>
</template>
