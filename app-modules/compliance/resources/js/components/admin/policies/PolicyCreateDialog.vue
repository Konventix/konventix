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
import { NativeSelect } from '@/components/ui/native-select';
import { useConsoleSelection } from '@/composables/useConsoleSelection';
import { preselectBrandId } from '@/lib/selectionFilters';
import { store as storePolicy } from '@/routes/admin/policies';

/**
 * The "New policy" dialog. The page opens it from the gap warning's buttons
 * and from a `?create=` link, through `startCreating()`.
 */
const props = defineProps<{
    brands: { id: string; name: string }[];
    /** False for a brand user: the operator-wide scope is not theirs to write (#370). */
    canManageOperatorWide: boolean;
    checkoutRoles: Konventix.Compliance.Data.CheckoutLegalTextRoleData[];
}>();

const selection = useConsoleSelection();

const open = ref(false);

const form = useForm({
    brand_id: preselectBrandId(props.brands, selection.value?.brandId),
    name: '',
    slug: '',
});

/** The slug follows the name until someone types their own. */
const slugTouched = ref(false);

watch(
    () => form.name,
    (name) => {
        if (!slugTouched.value) {
            form.slug = name
                .toLowerCase()
                .normalize('NFKD')
                .replace(/[^a-z0-9]+/g, '-')
                .replace(/^-+|-+$/g, '');
        }
    },
);

/**
 * Picking a role fills in both fields — the slug is the whole point, and
 * typing it by hand is what produced the `agb` policy no checkout ever
 * found (#200). Leaving the choice empty keeps the free-form policy the
 * purchase path never asks for.
 */
const checkoutRoleChoice = ref('');

watch(checkoutRoleChoice, (slug) => {
    const role = props.checkoutRoles.find(
        (candidate) => candidate.slug === slug,
    );

    if (role === undefined) {
        return;
    }

    form.name = role.name;
    form.slug = role.slug;
    slugTouched.value = true;
});

/**
 * Open the create dialog on a named role for a named brand (#222) — from
 * the warning's own buttons, and from a `?create=` link that arrived from
 * another console page.
 */
function startCreating(slug: string, brandId: string | null): void {
    checkoutRoleChoice.value = slug;
    form.brand_id =
        brandId ?? preselectBrandId(props.brands, selection.value?.brandId);
    open.value = true;
}

function submit(): void {
    form.post(storePolicy().url, {
        onSuccess: () => {
            form.reset();
            checkoutRoleChoice.value = '';
            slugTouched.value = false;
            open.value = false;
        },
    });
}

defineExpose({ startCreating });
</script>

<template>
    <Dialog v-model:open="open">
        <DialogTrigger as-child>
            <Button>
                <Plus class="size-4" />
                {{ $t('New policy') }}
            </Button>
        </DialogTrigger>
        <DialogContent>
            <DialogHeader>
                <DialogTitle>{{ $t('Create policy') }}</DialogTitle>
            </DialogHeader>
            <form class="flex flex-col gap-4" @submit.prevent="submit">
                <div class="grid gap-2">
                    <Label for="policy-brand">{{ $t('Scope') }}</Label>
                    <NativeSelect
                        id="policy-brand"
                        v-model="form.brand_id"
                        aria-describedby="policy-brand-hint"
                    >
                        <option v-if="props.canManageOperatorWide" value="">
                            {{ $t('Operator-wide (all brands)') }}
                        </option>
                        <option
                            v-for="brand in props.brands"
                            :key="brand.id"
                            :value="brand.id"
                        >
                            {{ brand.name }}
                        </option>
                    </NativeSelect>
                    <p id="policy-brand-hint" class="text-xs text-text-muted">
                        {{
                            $t(
                                'An operator-wide text applies to every brand that has not published its own under the same slug.',
                            )
                        }}
                    </p>
                    <InputError :message="form.errors.brand_id" />
                </div>
                <div class="grid gap-2">
                    <Label for="policy-checkout-role">
                        {{ $t('Checkout role') }}
                    </Label>
                    <NativeSelect
                        id="policy-checkout-role"
                        v-model="checkoutRoleChoice"
                        aria-describedby="policy-checkout-role-hint"
                    >
                        <option value="">
                            {{
                                $t(
                                    'None — the checkout never asks for this text',
                                )
                            }}
                        </option>
                        <option
                            v-for="role in props.checkoutRoles"
                            :key="role.slug"
                            :value="role.slug"
                        >
                            {{ role.name }} ({{ role.slug }})
                        </option>
                    </NativeSelect>
                    <p
                        id="policy-checkout-role-hint"
                        class="text-xs text-text-muted"
                    >
                        {{
                            $t(
                                'The purchase path looks for exactly these two slugs. A text under any other slug is a perfectly good policy the checkout never mentions.',
                            )
                        }}
                    </p>
                </div>
                <div class="grid gap-2">
                    <Label for="policy-name">{{ $t('Name') }}</Label>
                    <Input id="policy-name" v-model="form.name" />
                    <InputError :message="form.errors.name" />
                </div>
                <div class="grid gap-2">
                    <Label for="policy-slug">{{ $t('Slug') }}</Label>
                    <Input
                        id="policy-slug"
                        v-model="form.slug"
                        @input="slugTouched = true"
                    />
                    <p class="text-xs text-text-muted">
                        {{
                            $t(
                                'Public URL path. It freezes once a version of this policy has been published. The checkout asks only for these slugs:',
                            )
                        }}
                        <code>{{ 'terms' }}</code
                        >, <code>{{ 'withdrawal' }}</code
                        >.
                    </p>
                    <InputError :message="form.errors.slug" />
                </div>
                <Button type="submit" :disabled="form.processing">
                    {{ $t('Create') }}
                </Button>
            </form>
        </DialogContent>
    </Dialog>
</template>
