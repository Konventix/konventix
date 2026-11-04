<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { labelReprint } from '@/routes/admin/tickets';

/**
 * The label reprint from the attendee list (#655): the same choice as on the
 * ticket page, one of the event's label stations, and the same POST. The
 * server answers with a redirect back to the list.
 */
const props = defineProps<{
    open: boolean;
    ticket: { admissionId: string; name: string };
    stations: Konventix.Admission.Data.LabelStationOptionData[];
}>();

const emit = defineEmits<{ 'update:open': [boolean] }>();

const form = useForm<{ stationId: string | null }>({
    stationId: props.stations[0]?.id ?? null,
});

function submit(): void {
    form.post(labelReprint(props.ticket.admissionId).url, {
        preserveScroll: true,
        onSuccess: () => emit('update:open', false),
    });
}
</script>

<template>
    <Dialog :open="open" @update:open="(value) => emit('update:open', value)">
        <DialogContent data-test="reprint-dialog">
            <DialogHeader>
                <DialogTitle>{{ $t('Reprint label') }}</DialogTitle>
                <DialogDescription>
                    {{
                        $t(
                            'The label of :name is printed at the chosen station with what the holder has chosen to show.',
                            { name: ticket.name },
                        )
                    }}
                </DialogDescription>
            </DialogHeader>
            <div class="grid gap-2">
                <Label for="attendee-reprint-station">{{
                    $t('Label station')
                }}</Label>
                <Select v-model="form.stationId">
                    <SelectTrigger id="attendee-reprint-station">
                        <SelectValue
                            :placeholder="$t('Choose a label station')"
                        />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem
                            v-for="station in stations"
                            :key="station.id"
                            :value="station.id"
                        >
                            {{ station.label }}
                        </SelectItem>
                    </SelectContent>
                </Select>
            </div>
            <div class="flex items-center gap-3">
                <Button
                    type="button"
                    variant="secondary"
                    @click="emit('update:open', false)"
                >
                    {{ $t('Cancel') }}
                </Button>
                <Button
                    type="button"
                    data-test="reprint-submit"
                    :disabled="form.processing || form.stationId === null"
                    @click="submit"
                >
                    {{ $t('Print label') }}
                </Button>
            </div>
        </DialogContent>
    </Dialog>
</template>
