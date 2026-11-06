<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { Plus } from '@lucide/vue';
import { computed, ref } from 'vue';
import DateField from '@/components/datetime/DateField.vue';
import TimeField from '@/components/datetime/TimeField.vue';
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
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useConsoleSelection } from '@/composables/useConsoleSelection';
import { preselectBrandId } from '@/lib/selectionFilters';
import { store as storeEvent } from '@/routes/admin/events';
import { joinWallClock, wallClockParts } from '../../lib/wallClock';
/**
 * The "New event" button and its dialog on the events list. Wall-clock times
 * go in as a date and a time each, exactly as the edit page does it
 * (ADR-0027).
 */
const props = defineProps<{ brands: { id: string; name: string }[] }>();

const selection = useConsoleSelection();

const open = ref(false);

const form = useForm({
    brand_id: preselectBrandId(props.brands, selection.value?.brandId),
    name: '',
    slug: '',
    description: null as string | null,
    startsAt: '',
    endsAt: '',
    timezone: 'Europe/Berlin',
    visibility: 'public',
    reentryPolicy: 'unlimited',
    predecessorEventId: null as string | null,
    days: [] as { date: string; label: string | null }[],
});

// ADR-0027 wall clock, two fields each, exactly as the edit page does it.
const startsOn = computed({
    get: () => wallClockParts(form.startsAt)[0],
    set: (date: string) =>
        (form.startsAt = joinWallClock(
            form.startsAt,
            date,
            wallClockParts(form.startsAt)[1],
        )),
});

const startsAtTime = computed({
    get: () => wallClockParts(form.startsAt)[1],
    set: (time: string) =>
        (form.startsAt = joinWallClock(
            form.startsAt,
            wallClockParts(form.startsAt)[0],
            time,
        )),
});

const endsOn = computed({
    get: () => wallClockParts(form.endsAt)[0],
    set: (date: string) =>
        (form.endsAt = joinWallClock(
            form.endsAt,
            date,
            wallClockParts(form.endsAt)[1],
        )),
});

const endsAtTime = computed({
    get: () => wallClockParts(form.endsAt)[1],
    set: (time: string) =>
        (form.endsAt = joinWallClock(
            form.endsAt,
            wallClockParts(form.endsAt)[0],
            time,
        )),
});

function submit(): void {
    form.post(storeEvent().url, {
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
                {{ $t('New event') }}
            </Button>
        </DialogTrigger>
        <DialogContent>
            <DialogHeader>
                <DialogTitle>{{ $t('Create event') }}</DialogTitle>
            </DialogHeader>
            <form class="flex flex-col gap-4" @submit.prevent="submit">
                <div class="grid gap-2">
                    <Label for="event-brand">{{ $t('Brand') }}</Label>
                    <Select v-model="form.brand_id">
                        <SelectTrigger id="event-brand">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem
                                v-for="brand in brands"
                                :key="brand.id"
                                :value="brand.id"
                            >
                                {{ brand.name }}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                    <InputError :message="form.errors.brand_id" />
                </div>
                <div class="grid gap-2">
                    <Label for="event-name">{{ $t('Name') }}</Label>
                    <Input id="event-name" v-model="form.name" />
                    <InputError :message="form.errors.name" />
                </div>
                <div class="grid gap-2">
                    <Label for="event-slug">{{ $t('Slug') }}</Label>
                    <Input id="event-slug" v-model="form.slug" />
                    <InputError :message="form.errors.slug" />
                </div>
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <DateField
                        id="event-starts-date"
                        v-model="startsOn"
                        :label="$t('Starts on')"
                        :error="form.errors.startsAt"
                    />
                    <TimeField
                        id="event-starts-time"
                        v-model="startsAtTime"
                        :label="$t('Starts at')"
                        :hint="$t('The event\'s own clock, not yours.')"
                    />
                    <DateField
                        id="event-ends-date"
                        v-model="endsOn"
                        :label="$t('Ends on')"
                        :error="form.errors.endsAt"
                    />
                    <TimeField
                        id="event-ends-time"
                        v-model="endsAtTime"
                        :label="$t('Ends at')"
                        :hint="$t('The event\'s own clock, not yours.')"
                    />
                </div>
                <div class="grid gap-2">
                    <Label for="event-tz">{{ $t('Timezone') }}</Label>
                    <Input id="event-tz" v-model="form.timezone" />
                    <InputError :message="form.errors.timezone" />
                </div>
                <Button type="submit" :disabled="form.processing">
                    {{ $t('Create') }}
                </Button>
            </form>
        </DialogContent>
    </Dialog>
</template>
