<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { Star, Trash2 } from '@lucide/vue';
import { ref } from 'vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import {
    destroy as unassignVenue,
    store as assignVenue,
} from '@/routes/admin/events/venues';
const props = defineProps<{
    eventId: string;
    venues: Konventix.Event.Data.EventVenueLinkData[];
    availableVenues: Konventix.Event.Data.VenueOptionData[];
}>();

const venueToAssign = ref(props.availableVenues[0]?.id ?? '');
const assignAsPrimary = ref(false);

function submitVenue(): void {
    router.post(
        assignVenue(props.eventId).url,
        { venue_id: venueToAssign.value, is_primary: assignAsPrimary.value },
        { preserveScroll: true },
    );
}

function removeVenue(venueId: string): void {
    router.delete(unassignVenue([props.eventId, venueId]).url, {
        preserveScroll: true,
    });
}

function promoteVenue(venueId: string): void {
    router.post(
        assignVenue(props.eventId).url,
        { venue_id: venueId, is_primary: true },
        { preserveScroll: true },
    );
}
</script>

<template>
    <Card class="border-border bg-surface">
        <CardHeader
            ><CardTitle>{{ $t('Venues') }}</CardTitle></CardHeader
        >
        <CardContent class="flex flex-col gap-4">
            <p v-if="venues.length === 0" class="text-sm text-text-muted">
                {{ $t('No venue assigned — online-only event.') }}
            </p>
            <div
                v-for="venue in venues"
                :key="venue.id"
                class="flex items-center gap-3"
            >
                <span class="font-medium">{{ venue.name }}</span>
                <span class="text-sm text-text-muted">{{ venue.city }}</span>
                <span
                    v-if="venue.isPrimary"
                    class="rounded-full bg-accent/15 px-2 py-0.5 text-xs text-accent"
                >
                    {{ $t('primary') }}
                </span>
                <Button
                    v-else
                    type="button"
                    variant="ghost"
                    size="sm"
                    :title="$t('Make primary')"
                    @click="promoteVenue(venue.id)"
                >
                    <Star class="size-4" />
                </Button>
                <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    @click="removeVenue(venue.id)"
                >
                    <Trash2 class="size-4 text-danger" />
                </Button>
            </div>

            <form
                v-if="availableVenues.length > 0"
                class="flex items-end gap-2"
                @submit.prevent="submitVenue"
            >
                <div class="grid flex-1 gap-1">
                    <Label for="assign-venue" class="text-xs">{{
                        $t('Assign venue')
                    }}</Label>
                    <NativeSelect id="assign-venue" v-model="venueToAssign">
                        <option
                            v-for="venue in availableVenues"
                            :key="venue.id"
                            :value="venue.id"
                        >
                            {{ venue.name }} — {{ venue.city }}
                        </option>
                    </NativeSelect>
                </div>
                <label
                    class="flex items-center gap-1 pb-2 text-sm text-text-muted"
                >
                    <input v-model="assignAsPrimary" type="checkbox" />
                    {{ $t('primary') }}
                </label>
                <Button type="submit" variant="secondary">{{
                    $t('Assign')
                }}</Button>
            </form>
        </CardContent>
    </Card>
</template>
