<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import SocialProviderSettingsCard from '../../../components/admin/SocialProviderSettingsCard.vue';

/**
 * Sign-in providers (#533, ADR-0082): one card per provider.
 * What a card sets applies to every brand; a brand's own page may override
 * the switches, never the credentials.
 */
defineProps<{
    providers: Konventix.Identity.Data.SocialProviderSettingsCardData[];
}>();
</script>

<template>
    <Head :title="$t('Sign-in providers')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Sign-in providers')"
            :description="
                $t(
                    'Which providers people may use to sign up, log in and link their account. These settings apply to every brand; a brand can override the switches on its own page.',
                )
            "
        />

        <SocialProviderSettingsCard
            v-for="card in providers"
            :key="card.provider"
            :card="card"
        />
    </div>
</template>
