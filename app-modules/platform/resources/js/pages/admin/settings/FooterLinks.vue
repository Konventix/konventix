<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { edit as editFooter } from '@/routes/admin/settings/footer';
import type { BlockEditorContext } from '@/types/blocks';
import FooterColumnsForm from '../../../components/admin/FooterColumnsForm.vue';
import FooterLinkListForm from '../../../components/admin/FooterLinkListForm.vue';

/**
 * The footer every brand-facing page renders. The operator-wide list is
 * always here — one legal entity answers for all its brands, so these
 * entries are not per brand and a brand cannot override them. What a brand
 * can do is add its own entries and columns after them: pick the brand in
 * the header (it defaults to the console's selection) and its two forms
 * appear beside the operator-wide ones; each list is its own form and its
 * own submit.
 *
 * Footer columns (slice 21b) follow the same operator-wide / brand-own
 * split, edited with the block composer rather than a fixed set of fields.
 */
type FooterLink = Konventix.Platform.Data.FooterLinkData;
type FooterColumn = Konventix.Platform.Data.FooterColumnData;
type TypeOption = Konventix.Platform.Data.Blocks.BlockTypeOptionData;

const props = defineProps<{
    /** False for a brand user: the operator-wide footer is not theirs to save (#370). */
    canEditOperatorWide: boolean;
    brands: { id: string; name: string }[];
    operatorLinks: FooterLink[];
    brand: { id: string; name: string } | null;
    brandLinks: FooterLink[] | null;
    operatorColumns: FooterColumn[];
    brandColumns: FooterColumn[] | null;
    types: TypeOption[];
    operatorColumnsContext: BlockEditorContext;
    brandColumnsContext: BlockEditorContext | null;
}>();

/**
 * The brand whose own footer is edited below the operator-wide one. A
 * default from the console selection, not a filter — there is no "all
 * brands" footer to edit, only the operator's plus one brand's at a time.
 */
function switchBrand(value: unknown): void {
    router.get(
        editFooter().url,
        { brand: String(value) },
        { preserveState: false },
    );
}
</script>

<template>
    <Head :title="$t('Footer')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Footer')"
            :description="
                $t(
                    'Links and columns shown in the footer of every brand-facing page',
                )
            "
        >
            <Label for="footer-brand" class="sr-only">{{
                $t('Brand to edit')
            }}</Label>
            <Select
                :model-value="props.brand?.id ?? undefined"
                @update:model-value="switchBrand"
            >
                <SelectTrigger id="footer-brand" class="w-56">
                    <SelectValue
                        :placeholder="$t('Add a brand’s own entries…')"
                    />
                </SelectTrigger>
                <SelectContent>
                    <SelectItem
                        v-for="candidate in props.brands"
                        :key="candidate.id"
                        :value="candidate.id"
                    >
                        {{ candidate.name }}
                    </SelectItem>
                </SelectContent>
            </Select>
        </AdminPageHeader>

        <p class="text-sm text-text-muted">
            {{
                $t(
                    'The operator-wide entries and columns appear on every brand and cannot be overridden per brand — one legal entity answers for all of them. A brand can add its own entries and columns, shown after the operator-wide ones: pick it above. A “page link” navigates somewhere; an “in-page dialog” opens something in the page instead, such as the cookie settings.',
                )
            }}
        </p>

        <FooterLinkListForm
            v-if="props.canEditOperatorWide"
            :title="$t('Operator-wide')"
            :description="$t('Legal and policy links shown on every brand')"
            :links="props.operatorLinks"
            :brand-id="null"
        />

        <FooterLinkListForm
            v-if="props.brand"
            :key="props.brand.id"
            :title="$t(':brand only', { brand: props.brand.name })"
            :description="
                $t(
                    'Links shown only on this brand, after the operator-wide entries',
                )
            "
            :links="props.brandLinks ?? []"
            :brand-id="props.brand.id"
        />

        <p v-else class="text-sm text-text-muted">
            {{
                $t(
                    'Pick a brand above to add that brand’s own links and columns.',
                )
            }}
        </p>

        <FooterColumnsForm
            v-if="props.canEditOperatorWide"
            :title="$t('Operator-wide columns')"
            :description="
                $t('Footer columns shown on every brand, built from blocks')
            "
            :columns="props.operatorColumns"
            :brand-id="null"
            :types="props.types"
            :context="props.operatorColumnsContext"
        />

        <FooterColumnsForm
            v-if="props.brand && props.brandColumnsContext"
            :key="`${props.brand.id}-columns`"
            :title="$t(':brand columns', { brand: props.brand.name })"
            :description="
                $t(
                    'Footer columns shown only on this brand, after the operator-wide ones',
                )
            "
            :columns="props.brandColumns ?? []"
            :brand-id="props.brand.id"
            :types="props.types"
            :context="props.brandColumnsContext"
        />
    </div>
</template>
