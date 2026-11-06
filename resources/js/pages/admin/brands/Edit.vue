<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { Palette } from '@lucide/vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import BrandAppearanceCard from '@/components/admin/brands/BrandAppearanceCard.vue';
import BrandDetailsCard from '@/components/admin/brands/BrandDetailsCard.vue';
import BrandFeaturesCard from '@/components/admin/brands/BrandFeaturesCard.vue';
import BrandModulesCard from '@/components/admin/brands/BrandModulesCard.vue';
import { Button } from '@/components/ui/button';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { resolveRegisteredComponent } from '@/lib/moduleComponents';
import { update as updateBrand } from '@/routes/admin/brands';
import { edit as editTheme } from '@/routes/admin/brands/theme';

/**
 * Brand settings: identity fields, hosts, per-brand module activation
 * (ADR-0003), and per-brand features with no module behind them (ADR-0047)
 * — the Pennant state behind routes, navigation, UI slots and listeners.
 * Kernel and Core modules are always on and listed read-only so the page
 * tells the whole story.
 */
const props = defineProps<{
    brand: Konventix.Platform.Data.BrandEditData;
    /** This brand's images, offered to the asset pickers (ADR-0035). */
    media: Konventix.Platform.Data.MediaItemData[];
    modules: Konventix.Platform.Data.BrandModuleData[];
    alwaysOn: string[];
    features: Konventix.Platform.Data.BrandFeatureData[];
    settingsCards: Konventix.Platform.Data.BrandSettingsCardData[];
}>();

const form = useForm({
    name: props.brand.name,
    slug: props.brand.slug,
    currency: props.brand.currency,
    hosts: [...props.brand.hosts],
    logoMediaId: props.brand.logoMediaId,
    logoDarkMediaId: props.brand.logoDarkMediaId,
    faviconMediaId: props.brand.faviconMediaId,
    // A select has no null; '' is "Operator default" and `UpdateBrand`
    // stores it as null again.
    locale: props.brand.locale ?? '',
});

const modulesForm = useForm({
    modules: Object.fromEntries(
        props.modules.map((entry) => [entry.module, entry.active]),
    ) as Record<string, boolean>,
});

const featuresForm = useForm({
    features: Object.fromEntries(
        props.features.map((entry) => [entry.name, entry.active]),
    ) as Record<string, boolean>,
});

useUnsavedChanges(
    () => form.isDirty || modulesForm.isDirty || featuresForm.isDirty,
);

function submitDetails(): void {
    form.transform((data) => ({
        ...data,
        hosts: data.hosts.filter((host) => host.trim() !== ''),
    })).put(updateBrand(props.brand.id).url, { preserveScroll: true });
}
</script>

<template>
    <Head :title="brand.name" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="brand.name"
            :description="
                $t('Identity, hosts and module activation for this brand')
            "
        >
            <Button as-child variant="outline">
                <Link :href="editTheme(brand.id)">
                    <Palette class="size-4" />
                    {{ $t('Theme editor') }}
                </Link>
            </Button>
        </AdminPageHeader>

        <div class="grid grid-cols-1 gap-6 xl:grid-cols-2">
            <BrandDetailsCard :form="form" @submit="submitDetails" />

            <BrandAppearanceCard
                :form="form"
                :brand-id="props.brand.id"
                :media="media"
                @submit="submitDetails"
            />

            <BrandModulesCard
                :form="modulesForm"
                :brand-id="props.brand.id"
                :modules="props.modules"
                :always-on="alwaysOn"
            />

            <BrandFeaturesCard
                :form="featuresForm"
                :brand-id="props.brand.id"
                :features="props.features"
            />

            <!--
                A feature's own settings card (ADR-0047 point 5) — declared
                by the module through `BrandFeature`'s `settingsComponent`,
                resolved by registered name so this host page never imports
                a module's component. Renders only for a feature the
                backend already reports `active` and carrying one; each
                card owns its own form and its own ADR-0038 dirty guard,
                the same way every card above does.
            -->
            <template
                v-for="entry in props.features"
                :key="`settings-${entry.name}`"
            >
                <component
                    :is="
                        resolveRegisteredComponent(
                            entry.settingsComponent ?? '',
                        )
                    "
                    v-if="
                        entry.active &&
                        entry.settingsComponent &&
                        resolveRegisteredComponent(entry.settingsComponent)
                    "
                    v-bind="entry.settingsProps ?? {}"
                />
            </template>

            <!--
                A module's settings card with no feature behind it (#434):
                the module already decided the viewer may see it.
            -->
            <template
                v-for="card in props.settingsCards"
                :key="`settings-card-${card.component}`"
            >
                <component
                    :is="resolveRegisteredComponent(card.component)"
                    v-if="resolveRegisteredComponent(card.component)"
                    v-bind="card.props"
                />
            </template>
        </div>
    </div>
</template>
