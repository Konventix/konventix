<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { ref } from 'vue';
import InputError from '@/components/InputError.vue';
import PersonName from '@/components/PersonName.vue';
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
const placingId = ref<string | null>(null);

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
    if (!open) {
        placingId.value = null;
        reload();
    }
}
</script>

<template>
    <Card v-if="props.card && props.card.claims.length > 0">
        <CardHeader>
            <CardTitle>{{ $t('Seat assignment') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-6 text-sm">
            <section
                v-for="claim in props.card.claims"
                :key="claim.claimId"
                class="flex flex-col gap-4"
            >
                <h3 v-if="props.card.claims.length > 1" class="font-medium">
                    {{
                        claim.isAmendment
                            ? $t('Seats from amendment')
                            : $t('Seats')
                    }}
                </h3>
                <p v-if="claim.seats.length === 0" class="text-text-muted">
                    {{ $t('No seat placed yet.') }}
                </p>

                <ul v-else class="flex flex-col gap-3">
                    <li
                        v-for="seat in claim.seats"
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
                            <PersonName
                                v-if="seat.holderName"
                                class="text-text-muted"
                                :name="seat.holderName"
                                :username="seat.holderUsername"
                            />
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

                <div v-if="props.card.canPlace">
                    <Button
                        type="button"
                        size="sm"
                        @click="placingId = claim.claimId"
                    >
                        {{
                            claim.seats.length < claim.quantity
                                ? $t('Place seats')
                                : $t('Change seats')
                        }}
                    </Button>
                    <PlaceClaimDialog
                        :open="placingId === claim.claimId"
                        :can-release="props.card.canRelease"
                        :claim="{
                            id: claim.claimId,
                            registrantName: props.card.registrantName,
                            quantity: claim.quantity,
                            admissions: claim.admissions,
                        }"
                        @update:open="onPlacedChange"
                    />
                </div>
            </section>

            <InputError
                v-if="movingId === null"
                :message="error ?? undefined"
            />
        </CardContent>
    </Card>
</template>
