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
import { useConsoleSelection } from '@/composables/useConsoleSelection';
import { preselectBrandId } from '@/lib/selectionFilters';
import { store as storeGame } from '@/routes/admin/game-ops/games';

/**
 * Creating a game asks for what it *is* — brand, name, slug, engine. Its
 * modes are the editor's, on the next screen (design §11 "Games"). The slug
 * follows the name until it is edited by hand, like every slug field in the
 * console.
 */
const props = defineProps<{
    brands: { id: string; name: string }[];
    engines: string[];
}>();

const open = ref(false);
const slugTouched = ref(false);
const selection = useConsoleSelection();

const form = useForm({
    brand_id: preselectBrandId(props.brands, selection.value?.brandId),
    name: '',
    slug: '',
    engine: props.engines[0] ?? 'cs2',
});

function slugify(value: string): string {
    return value
        .toLowerCase()
        .normalize('NFD')
        .replace(/[̀-ͯ]/g, '')
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '');
}

watch(
    () => form.name,
    (name) => {
        if (!slugTouched.value) {
            form.slug = slugify(name);
        }
    },
);

function submit(): void {
    form.post(storeGame().url, {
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
                {{ $t('New game') }}
            </Button>
        </DialogTrigger>
        <DialogContent class="max-h-[85vh] overflow-y-auto">
            <DialogHeader>
                <DialogTitle>{{ $t('Create game') }}</DialogTitle>
            </DialogHeader>
            <form class="flex flex-col gap-4" @submit.prevent="submit">
                <div class="grid gap-2">
                    <Label for="game-brand">{{ $t('Brand') }}</Label>
                    <select
                        id="game-brand"
                        v-model="form.brand_id"
                        class="h-9 rounded-md border border-border bg-surface px-3 text-sm"
                    >
                        <option
                            v-for="brand in props.brands"
                            :key="brand.id"
                            :value="brand.id"
                        >
                            {{ brand.name }}
                        </option>
                    </select>
                    <InputError :message="form.errors.brand_id" />
                </div>
                <div class="grid gap-2">
                    <Label for="game-name">{{ $t('Name') }}</Label>
                    <Input id="game-name" v-model="form.name" />
                    <InputError :message="form.errors.name" />
                </div>
                <div class="grid gap-2">
                    <Label for="game-slug">{{ $t('Slug') }}</Label>
                    <Input
                        id="game-slug"
                        v-model="form.slug"
                        @input="slugTouched = true"
                    />
                    <InputError :message="form.errors.slug" />
                </div>
                <div class="grid gap-2">
                    <Label for="game-engine">{{ $t('Engine') }}</Label>
                    <select
                        id="game-engine"
                        v-model="form.engine"
                        class="h-9 rounded-md border border-border bg-surface px-3 text-sm"
                    >
                        <option
                            v-for="engine in props.engines"
                            :key="engine"
                            :value="engine"
                        >
                            {{ engine }}
                        </option>
                    </select>
                    <InputError :message="form.errors.engine" />
                </div>
                <Button type="submit" :disabled="form.processing">
                    {{ $t('Create') }}
                </Button>
            </form>
        </DialogContent>
    </Dialog>
</template>
