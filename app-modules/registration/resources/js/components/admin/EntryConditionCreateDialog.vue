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
import { NativeSelect } from '@/components/ui/native-select';
import { useConsoleSelection } from '@/composables/useConsoleSelection';
import { preselectBrandId } from '@/lib/selectionFilters';
import { store as storeCondition } from '@/routes/admin/entry-conditions';
import { verificationLabel } from '../../lib/labels';
/**
 * The "New condition" button and its dialog. Creation asks for the identity
 * of the condition; the document hint, verification preview and the rest are
 * the editor's job on the next screen.
 */
const props = defineProps<{
    brands: { id: string; name: string }[];
    options: Record<string, string[]>;
}>();

const selection = useConsoleSelection();

const open = ref(false);

const form = useForm({
    brand_id: preselectBrandId(props.brands, selection.value?.brandId),
    eventId: null as string | null,
    key: '',
    name: '',
    description: null as string | null,
    assertionText: '',
    documentHint: null as string | null,
    verification: 'self_declared',
});

function submit(): void {
    form.post(storeCondition().url, {
        onSuccess: () => {
            form.reset();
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
                {{ $t('New condition') }}
            </Button>
        </DialogTrigger>
        <DialogContent>
            <DialogHeader>
                <DialogTitle>{{ $t('Create entry condition') }}</DialogTitle>
            </DialogHeader>
            <form class="flex flex-col gap-4" @submit.prevent="submit">
                <div class="grid gap-2">
                    <Label for="condition-brand">{{ $t('Brand') }}</Label>
                    <NativeSelect id="condition-brand" v-model="form.brand_id">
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
                    <Label for="condition-key">{{ $t('Key') }}</Label>
                    <Input id="condition-key" v-model="form.key" />
                    <p class="text-xs text-text-muted">
                        {{
                            $t(
                                'It travels to the door and onto the ticket, so keep it stable. Lower case, words joined by hyphens, for example:',
                            )
                        }}
                        <code>{{ 'student' }}</code>
                    </p>
                    <InputError :message="form.errors.key" />
                </div>

                <div class="grid gap-2">
                    <Label for="condition-name">{{ $t('Name') }}</Label>
                    <Input
                        id="condition-name"
                        v-model="form.name"
                        :placeholder="$t('Student ticket')"
                    />
                    <InputError :message="form.errors.name" />
                </div>

                <div class="grid gap-2">
                    <Label for="condition-assertion">
                        {{ $t('What the registrant confirms') }}
                    </Label>
                    <textarea
                        id="condition-assertion"
                        v-model="form.assertionText"
                        rows="3"
                        class="rounded-md border border-border bg-surface px-3 py-2 text-sm"
                        :placeholder="
                            $t(
                                'I confirm that I am enrolled as a student and will present a valid student ID at the door.',
                            )
                        "
                    />
                    <InputError :message="form.errors.assertionText" />
                </div>

                <div class="grid gap-2">
                    <Label for="condition-verification">
                        {{ $t('Verification') }}
                    </Label>
                    <NativeSelect
                        id="condition-verification"
                        v-model="form.verification"
                    >
                        <option
                            v-for="value in props.options.verification"
                            :key="value"
                            :value="value"
                        >
                            {{ verificationLabel(value) }}
                        </option>
                    </NativeSelect>
                    <InputError :message="form.errors.verification" />
                </div>

                <div class="flex justify-end">
                    <Button type="submit" :disabled="form.processing">
                        {{ $t('Create') }}
                    </Button>
                </div>
            </form>
        </DialogContent>
    </Dialog>
</template>
