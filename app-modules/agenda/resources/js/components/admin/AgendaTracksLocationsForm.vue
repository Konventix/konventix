<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { ArrowDown, ArrowUp, Plus, Trash2 } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useConfirm } from '@/composables/useConfirm';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { update as updateAgenda } from '@/routes/admin/events/agenda';
/**
 * Tracks and places are saved as whole sets: `SaveTracks`/`SaveLocations`
 * take the complete desired state and derive creates, renames and deletions
 * from it, which is what lets renaming a track rename it on every item at
 * once. Order is buttons, not dragging: up/down renumber `position`, which is
 * the only thing the grid reads.
 */
// local-type: the form's editable copy of `TrackData` (the generated one is readonly); form state.
type TrackRow = { id: string | null; name: string; position: number };
// local-type: the form's editable copy of `LocationData` (the generated one is readonly); form state.
type LocationRow = {
    id: string | null;
    name: string;
    venueId: string | null;
    position: number;
};

const props = defineProps<{
    eventId: string;
    tracks: Konventix.Agenda.Data.TrackData[];
    locations: Konventix.Agenda.Data.LocationData[];
}>();

const form = useForm({
    tracks: props.tracks.map((track): TrackRow => ({ ...track })),
    locations: props.locations.map((location): LocationRow => ({
        ...location,
    })),
});

function submit(): void {
    form.put(updateAgenda(props.eventId).url, {
        preserveScroll: true,
        // Re-seed from what the server now holds, so a track or location
        // added this save carries the id the server assigned it into the
        // next one instead of being created (and the old row deleted)
        // again — the same pattern as CompetitionSelection.vue's submit.
        onSuccess: () => {
            form.defaults({
                tracks: props.tracks.map((track): TrackRow => ({ ...track })),
                locations: props.locations.map((location): LocationRow => ({
                    ...location,
                })),
            });
            form.reset();
        },
    });
}

function addTrack(): void {
    form.tracks.push({
        id: null,
        name: '',
        position: form.tracks.length,
    });
}

function addLocation(): void {
    form.locations.push({
        id: null,
        name: '',
        venueId: null,
        position: form.locations.length,
    });
}

/**
 * Swap with the neighbour and renumber every row from zero, rather than
 * nudging one `position` — the numbers are an order, not an identity, and a
 * set that has been added to and deleted from has gaps in it.
 */
function move<T extends { position: number }>(
    rows: T[],
    index: number,
    by: number,
): void {
    const target = index + by;

    if (target < 0 || target >= rows.length) {
        return;
    }

    const moved = rows[index];
    const displaced = rows[target];

    if (moved === undefined || displaced === undefined) {
        return;
    }

    rows[index] = displaced;
    rows[target] = moved;
    rows.forEach((row, position) => {
        row.position = position;
    });
}

const ask = useConfirm();

/**
 * Deleting a track leaves its items untracked and deleting a place leaves
 * them placeless — the Actions' `nullOnDelete`, not a cascade — so this
 * asks first rather than quietly reorganising somebody's published grid.
 */
async function removeTrack(index: number): Promise<void> {
    const track = form.tracks[index];

    if (
        track?.id !== null &&
        !(await ask({
            title: trans(
                'Remove this track? Items on it stay, but lose their column.',
            ),
            confirmLabel: trans('Remove'),
            destructive: true,
        }))
    ) {
        return;
    }

    form.tracks.splice(index, 1);
    form.tracks.forEach((row, position) => {
        row.position = position;
    });
}

async function removeLocation(index: number): Promise<void> {
    const location = form.locations[index];

    if (
        location?.id !== null &&
        !(await ask({
            title: trans(
                'Remove this location? Items there keep their note only.',
            ),
            confirmLabel: trans('Remove'),
            destructive: true,
        }))
    ) {
        return;
    }

    form.locations.splice(index, 1);
    form.locations.forEach((row, position) => {
        row.position = position;
    });
}

// ADR-0038: this form is stateful. The item form below it on the page asks
// the guard for itself; the guards share their state, so one prompt serves
// both.
useUnsavedChanges(() => form.isDirty);
</script>

<template>
    <form class="flex flex-col gap-6" @submit.prevent="submit">
        <Card class="border-border bg-surface">
            <CardHeader
                ><CardTitle>{{ $t('Tracks') }}</CardTitle></CardHeader
            >
            <CardContent class="flex flex-col gap-3">
                <p
                    v-if="form.tracks.length === 0"
                    class="text-sm text-text-muted"
                >
                    {{
                        $t(
                            'No tracks yet. Without one, every item lands in the “No track” band above the grid.',
                        )
                    }}
                </p>
                <div
                    v-for="(track, index) in form.tracks"
                    :key="track.id ?? `new-track-${index}`"
                    class="flex items-end gap-2"
                >
                    <div class="grid flex-1 gap-2">
                        <Label :for="`track-${index}-name`">{{
                            $t('Name')
                        }}</Label>
                        <Input
                            :id="`track-${index}-name`"
                            v-model="track.name"
                        />
                        <InputError
                            :message="form.errors[`tracks.${index}.name`]"
                        />
                    </div>
                    <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        :aria-label="$t('Move track up')"
                        :disabled="index === 0"
                        @click="move(form.tracks, index, -1)"
                    >
                        <ArrowUp class="size-4" />
                    </Button>
                    <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        :aria-label="$t('Move track down')"
                        :disabled="index === form.tracks.length - 1"
                        @click="move(form.tracks, index, 1)"
                    >
                        <ArrowDown class="size-4" />
                    </Button>
                    <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        :aria-label="$t('Remove track')"
                        @click="removeTrack(index)"
                    >
                        <Trash2 class="size-4 text-danger" />
                    </Button>
                </div>
                <Button
                    type="button"
                    variant="secondary"
                    size="sm"
                    class="self-start"
                    @click="addTrack"
                >
                    <Plus class="size-4" />
                    {{ $t('Add track') }}
                </Button>
            </CardContent>
        </Card>

        <Card class="border-border bg-surface">
            <CardHeader
                ><CardTitle>{{ $t('Locations') }}</CardTitle></CardHeader
            >
            <CardContent class="flex flex-col gap-3">
                <p
                    v-if="form.locations.length === 0"
                    class="text-sm text-text-muted"
                >
                    {{
                        $t(
                            'No locations yet. An item can still carry a free-text note instead.',
                        )
                    }}
                </p>
                <div
                    v-for="(location, index) in form.locations"
                    :key="location.id ?? `new-location-${index}`"
                    class="flex items-end gap-2"
                >
                    <div class="grid flex-1 gap-2">
                        <Label :for="`location-${index}-name`">{{
                            $t('Name')
                        }}</Label>
                        <Input
                            :id="`location-${index}-name`"
                            v-model="location.name"
                        />
                        <InputError
                            :message="form.errors[`locations.${index}.name`]"
                        />
                    </div>
                    <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        :aria-label="$t('Move location up')"
                        :disabled="index === 0"
                        @click="move(form.locations, index, -1)"
                    >
                        <ArrowUp class="size-4" />
                    </Button>
                    <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        :aria-label="$t('Move location down')"
                        :disabled="index === form.locations.length - 1"
                        @click="move(form.locations, index, 1)"
                    >
                        <ArrowDown class="size-4" />
                    </Button>
                    <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        :aria-label="$t('Remove location')"
                        @click="removeLocation(index)"
                    >
                        <Trash2 class="size-4 text-danger" />
                    </Button>
                </div>
                <Button
                    type="button"
                    variant="secondary"
                    size="sm"
                    class="self-start"
                    @click="addLocation"
                >
                    <Plus class="size-4" />
                    {{ $t('Add location') }}
                </Button>
            </CardContent>
        </Card>

        <div class="flex items-center gap-3 self-start">
            <Button type="submit" :disabled="form.processing">
                {{ $t('Save tracks and locations') }}
            </Button>
            <span
                v-if="form.isDirty"
                role="status"
                class="text-sm text-warning"
            >
                {{ $t('Unsaved changes') }}
            </span>
        </div>
    </form>
</template>
