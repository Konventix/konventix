<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { onMounted } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import ConnectionCard from '../../../../components/admin/ConnectionCard.vue';

/**
 * Each brand's Spawnpoint and TMT2 connection (design §11 "Connections").
 * The selected brand comes first (D-SEL-01). Secrets are write-only.
 */
defineProps<{
    brands: Konventix.GameOps.Data.ConnectionBrandData[];
    selectedBrandId: string | null;
    /** The connection kinds "Test connection" supports. */
    testable: string[];
    /** Spawnpoint's templates per brand; absent until the reload answers. */
    templates?: Record<
        string,
        Konventix.GameOps.Data.TemplateOptionData[] | null
    >;
}>();

// Spawnpoint is an external call: the page renders first, the templates
// follow.
onMounted(() => router.reload({ only: ['templates'] }));
</script>

<template>
    <Head :title="$t('GameOps connections')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('GameOps connections')"
            :description="
                $t(
                    'Where each brand leases its game servers and runs its matches. Secrets are stored encrypted and never shown again.',
                )
            "
        />

        <section
            v-for="brand in brands"
            :key="brand.id"
            class="flex flex-col gap-4"
            :data-test="`connections-${brand.id}`"
        >
            <h2 class="text-lg font-semibold">{{ brand.name }}</h2>
            <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
                <ConnectionCard
                    v-for="card in brand.cards"
                    :key="card.kind"
                    :card="card"
                    :can-test="card.configured && testable.includes(card.kind)"
                    :templates="templates?.[card.brandId]"
                />
            </div>
        </section>
    </div>
</template>
