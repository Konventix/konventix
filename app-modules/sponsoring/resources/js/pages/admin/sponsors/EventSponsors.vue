<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ArrowLeft } from '@lucide/vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { Button } from '@/components/ui/button';
import { show as showEvent } from '@/routes/admin/events';
import { update as updateEventSponsors } from '@/routes/admin/events/sponsors';
import SponsorSelectionForm from '../../../components/admin/SponsorSelectionForm.vue';

/**
 * Event › Sponsors (event sponsors design §4, D-SPO-03): the event's pick
 * of its brand's sponsors, in the order the event page and the live hub
 * show them. The form is shared with Competition › Sponsors.
 */
const props = defineProps<{
    page: Konventix.Sponsoring.Data.EventSponsorsPageData;
}>();
</script>

<template>
    <Head :title="$t('Sponsors — :name', { name: props.page.eventName })" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Sponsors — :name', { name: props.page.eventName })"
            :description="props.page.brandName"
        >
            <Button variant="outline" as-child>
                <Link :href="showEvent(props.page.eventId).url">
                    <ArrowLeft class="size-4" />
                    {{ $t('Back to the event') }}
                </Link>
            </Button>
        </AdminPageHeader>

        <SponsorSelectionForm
            :selected="props.page.selected"
            :available="props.page.available"
            :has-ended="props.page.hasEnded"
            :submit-url="updateEventSponsors(props.page.eventId).url"
            :order-hint="
                $t('Shown in this order on the event page and in the live hub.')
            "
        />
    </div>
</template>
