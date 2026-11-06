<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import InputError from '@/components/InputError.vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
/**
 * The building's pin and the entrance's pin. One model per coordinate, so the
 * page keeps binding straight to its own `useForm`.
 */
const latitude = defineModel<Konventix.Event.Data.VenueData['latitude']>(
    'latitude',
    { required: true },
);
const longitude = defineModel<Konventix.Event.Data.VenueData['longitude']>(
    'longitude',
    { required: true },
);
const entryLatitude = defineModel<
    Konventix.Event.Data.VenueData['entryLatitude']
>('entryLatitude', { required: true });
const entryLongitude = defineModel<
    Konventix.Event.Data.VenueData['entryLongitude']
>('entryLongitude', { required: true });

defineProps<{ errors?: Partial<Record<string, string>> }>();

const models = { latitude, longitude, entryLatitude, entryLongitude };

/** An empty coordinate box means "not pinned", never zero. */
function toCoordinate(value: string | number | null): number | null {
    const text = String(value).trim();

    return text === '' || Number.isNaN(Number(text)) ? null : Number(text);
}

/** The four coordinate boxes, labelled from the catalog at setup time. */
const coordinateFields = [
    { key: 'latitude', label: trans('Building latitude') },
    { key: 'longitude', label: trans('Building longitude') },
    { key: 'entryLatitude', label: trans('Entrance latitude') },
    { key: 'entryLongitude', label: trans('Entrance longitude') },
] as const;
</script>

<template>
    <Card class="border-border bg-surface">
        <CardHeader
            ><CardTitle>{{ $t('Coordinates') }}</CardTitle></CardHeader
        >
        <CardContent class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div
                v-for="field in coordinateFields"
                :key="field.key"
                class="grid gap-2"
            >
                <Label :for="`venue-${field.key}`">
                    {{ field.label }}
                </Label>
                <Input
                    :id="`venue-${field.key}`"
                    type="number"
                    step="any"
                    :model-value="models[field.key].value ?? ''"
                    @update:model-value="
                        models[field.key].value = toCoordinate($event)
                    "
                />
                <InputError :message="errors?.[field.key]" />
            </div>
            <p class="text-xs text-text-muted sm:col-span-2">
                {{
                    $t(
                        'The entrance is what "Open in maps" sends a visitor to; without it the building\'s own pin is used.',
                    )
                }}
            </p>
        </CardContent>
    </Card>
</template>
