<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ArrowLeft } from '@lucide/vue';
import { computed } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { Button } from '@/components/ui/button';
import { edit as editCompetition } from '@/routes/admin/competitions';
import { update as updateCompetitionSponsors } from '@/routes/admin/competitions/sponsors';
import SponsorSelectionForm from '../../../components/admin/SponsorSelectionForm.vue';

/**
 * Competition › Sponsors (competition sponsors and prizes design §4): the
 * competition's pick of its brand's sponsors, in the order its page, the
 * tournament overview and the prizes block show them. A copy of
 * Event › Sponsors around the shared form.
 */
const props = defineProps<{
    page: Konventix.Sponsoring.Data.CompetitionSponsorsPageData;
}>();

const description = computed(() =>
    props.page.eventName
        ? `${props.page.brandName} · ${props.page.eventName}`
        : props.page.brandName,
);
</script>

<template>
    <Head
        :title="$t('Sponsors — :name', { name: props.page.competitionName })"
    />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="
                $t('Sponsors — :name', { name: props.page.competitionName })
            "
            :description="description"
        >
            <Button variant="outline" as-child>
                <Link :href="editCompetition(props.page.competitionId).url">
                    <ArrowLeft class="size-4" />
                    {{ $t('Back to the competition') }}
                </Link>
            </Button>
        </AdminPageHeader>

        <p
            v-if="props.page.cancelled"
            role="status"
            class="text-sm text-warning"
        >
            {{
                $t(
                    'This competition is cancelled. Its page still shows these sponsors.',
                )
            }}
        </p>

        <SponsorSelectionForm
            :selected="props.page.selected"
            :available="props.page.available"
            :has-ended="props.page.hasEnded"
            :submit-url="
                updateCompetitionSponsors(props.page.competitionId).url
            "
            :order-hint="
                $t(
                    'Shown in this order on the competition page, in the tournament overview and in the prizes block.',
                )
            "
        />
    </div>
</template>
