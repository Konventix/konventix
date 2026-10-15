<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Label } from '@/components/ui/label';
import { useConfirm } from '@/composables/useConfirm';
import {
    options as bookingOptions,
    release as releaseBooking,
    transfer as transferBooking,
} from '@/routes/admin/seating/bookings';
import type { PlaceOption } from '../lib/placement';
import PlaceClaimDialog from './seating/PlaceClaimDialog.vue';
import PlaceCombobox from './seating/PlaceCombobox.vue';

/**
 * Resources' contribution to the console's registration page, registered by
 * `ResourcesServiceProvider::registerSlots()` on `registration.admin.show`
 * (#279): the seats the registration holds, with the orga's moves. `card` is
 * null for a registration without a live seat claim; then this renders
 * nothing. The capabilities arrive as flags so no button is an offer of a
 * 403. After every success the page's `slots` prop is reloaded, which is the
 * only thing that changes.
 */
type Card = Konventix.Resources.Data.RegistrationSeatCardData;
type Seat = Konventix.Resources.Data.RegistrationSeatRowData;

const props = defineProps<{ card: Card | null }>();

const ask = useConfirm();
const http = useHttp<Record<string, never>, { places: PlaceOption[] }>({});

const movingId = ref<string | null>(null);
const places = ref<PlaceOption[]>([]);
const targetId = ref('');
const loading = ref(false);
const loadFailed = ref(false);
const busy = ref(false);
const error = ref<string | null>(null);
const placing = ref(false);

function reload(): void {
    router.reload({ only: ['slots'] });
}

async function startMove(seat: Seat): Promise<void> {
    movingId.value = seat.bookingId;
    targetId.value = '';
    error.value = null;
    loadFailed.value = false;
    loading.value = true;

    try {
        places.value = (
            await http.get(bookingOptions(seat.bookingId).url)
        ).places;
    } catch {
        loadFailed.value = true;
    } finally {
        loading.value = false;
    }
}

function cancelMove(): void {
    movingId.value = null;
    error.value = null;
}

function confirmMove(seat: Seat): void {
    busy.value = true;
    error.value = null;

    router.post(
        transferBooking(seat.bookingId).url,
        { placeId: targetId.value },
        {
            preserveScroll: true,
            only: ['slots', 'flash', 'errors'],
            onSuccess: () => {
                movingId.value = null;
                reload();
            },
            onError: (errors) => {
                error.value = errors.placeIds ?? Object.values(errors)[0];
            },
            onFinish: () => {
                busy.value = false;
            },
        },
    );
}

async function release(seat: Seat): Promise<void> {
    const confirmed = await ask({
        title: trans('Release seat :ref?', { ref: seat.ref }),
        body: trans(
            'The seat becomes free for others. The registration stays as it is.',
        ),
        confirmLabel: trans('Release seat'),
        destructive: true,
    });

    if (!confirmed) {
        return;
    }

    busy.value = true;
    router.delete(releaseBooking(seat.bookingId).url, {
        preserveScroll: true,
        only: ['slots', 'flash', 'errors'],
        onSuccess: reload,
        onError: (errors) => {
            error.value = errors.placeIds ?? Object.values(errors)[0];
        },
        onFinish: () => {
            busy.value = false;
        },
    });
}

function onPlacedChange(open: boolean): void {
    placing.value = open;

    if (!open) {
        reload();
    }
}
</script>

<template>
    <Card v-if="props.card">
        <CardHeader>
            <CardTitle>{{ $t('Seat assignment') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-4 text-sm">
            <p v-if="props.card.seats.length === 0" class="text-text-muted">
                {{ $t('No seat placed yet.') }}
            </p>

            <ul v-else class="flex flex-col gap-3">
                <li
                    v-for="seat in props.card.seats"
                    :key="seat.bookingId"
                    class="flex flex-col gap-2"
                >
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="font-medium tabular-nums">{{
                            seat.ref
                        }}</span>
                        <span v-if="seat.zone" class="text-text-muted">{{
                            seat.zone
                        }}</span>
                        <span v-if="seat.holderName" class="text-text-muted">{{
                            seat.holderName
                        }}</span>
                        <span class="ms-auto flex gap-2">
                            <Button
                                v-if="props.card.canMove"
                                type="button"
                                variant="outline"
                                size="sm"
                                :disabled="busy"
                                @click="startMove(seat)"
                            >
                                {{ $t('Move seat') }}
                            </Button>
                            <Button
                                v-if="props.card.canRelease"
                                type="button"
                                variant="outline"
                                size="sm"
                                :disabled="busy"
                                @click="release(seat)"
                            >
                                {{ $t('Release seat') }}
                            </Button>
                        </span>
                    </div>

                    <div
                        v-if="movingId === seat.bookingId"
                        class="flex flex-col gap-2"
                    >
                        <Label :for="`move-${seat.bookingId}`">{{
                            $t('New seat')
                        }}</Label>
                        <p v-if="loading" class="text-text-muted">
                            {{ $t('Loading free seats…') }}
                        </p>
                        <p
                            v-else-if="loadFailed"
                            role="alert"
                            class="text-danger"
                        >
                            {{ $t('Could not load the free seats.') }}
                        </p>
                        <PlaceCombobox
                            v-else
                            :id="`move-${seat.bookingId}`"
                            v-model="targetId"
                            :places="places"
                            :invalid="!!error"
                        />
                        <InputError :message="error ?? undefined" />
                        <div class="flex justify-end gap-2">
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                @click="cancelMove"
                            >
                                {{ $t('Cancel') }}
                            </Button>
                            <Button
                                type="button"
                                size="sm"
                                :disabled="busy || targetId === ''"
                                @click="confirmMove(seat)"
                            >
                                {{ $t('Confirm move') }}
                            </Button>
                        </div>
                    </div>
                </li>
            </ul>

            <InputError
                v-if="movingId === null"
                :message="error ?? undefined"
            />

            <div
                v-if="
                    props.card.canPlace &&
                    props.card.claimId &&
                    props.card.seats.length < props.card.quantity
                "
            >
                <Button type="button" size="sm" @click="placing = true">
                    {{ $t('Place seats') }}
                </Button>
                <PlaceClaimDialog
                    :open="placing"
                    :claim="{
                        id: props.card.claimId,
                        registrantName: props.card.registrantName,
                        quantity: props.card.quantity,
                        admissions: props.card.admissions,
                    }"
                    @update:open="onPlacedChange"
                />
            </div>
        </CardContent>
    </Card>
</template>
