<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, reactive, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { badgeLabel } from '@/routes/admission/tickets';
import { update as badgeUpdate } from '@/routes/admission/tickets/badge';

type Badge = Konventix.Admission.Data.TicketBadgeData;

/**
 * The holder's badge label (#655, D-BDG-03): which of username, name, seat,
 * ticket type and social handles go on the label printed when they arrive,
 * with a live preview. The preview is the image the printer gets, drawn by
 * the same renderer, so it IS the print; unsaved switches are previewed by
 * the query string. The QR needs no switch: it shows whenever a username
 * exists. A crew ticket's type is locked on (D-BDG-09).
 */
const props = defineProps<{ admissionId: string; badge: Badge }>();

const fields = reactive({
    username: props.badge.username,
    name: props.badge.name,
    seat: props.badge.seat,
    ticket_type: props.badge.ticketType,
    social_handles: props.badge.socialHandles,
});
const saving = ref(false);

const switches = [
    { key: 'username', label: () => trans('Username') },
    { key: 'name', label: () => trans('Name') },
    { key: 'seat', label: () => trans('Seat') },
    { key: 'ticket_type', label: () => trans('Ticket type') },
    { key: 'social_handles', label: () => trans('Social handles') },
] as const;

const previewUrl = computed(() => {
    const query = new URLSearchParams(
        Object.entries(fields).map(([key, on]) => [key, on ? '1' : '0']),
    );

    return `${badgeLabel(props.admissionId).url}?${query.toString()}`;
});

watch(
    () => props.badge,
    (badge) => {
        fields.username = badge.username;
        fields.name = badge.name;
        fields.seat = badge.seat;
        fields.ticket_type = badge.ticketType;
        fields.social_handles = badge.socialHandles;
    },
);

function disabled(key: (typeof switches)[number]['key']): boolean {
    return key === 'ticket_type' && props.badge.ticketTypeLocked;
}

function save(): void {
    router.put(
        badgeUpdate(props.admissionId).url,
        { ...fields },
        {
            preserveScroll: true,
            onStart: () => (saving.value = true),
            onFinish: () => (saving.value = false),
        },
    );
}
</script>

<template>
    <section
        class="flex flex-col gap-4 border-t border-border p-5"
        data-test="badge-settings"
        :aria-label="$t('Badge label')"
    >
        <div>
            <h2 class="text-base font-semibold text-text">
                {{ $t('Your badge label') }}
            </h2>
            <p class="text-sm text-text-muted">
                {{
                    $t(
                        'At the entrance you get a printed label for your badge. Choose what it shows.',
                    )
                }}
            </p>
        </div>

        <div class="grid gap-3 sm:grid-cols-2">
            <div class="flex flex-col gap-3">
                <div
                    v-for="item in switches"
                    :key="item.key"
                    class="flex items-center gap-2"
                >
                    <Checkbox
                        :id="`badge-${item.key}`"
                        v-model="fields[item.key]"
                        :disabled="disabled(item.key)"
                        :data-test="`badge-${item.key}`"
                    />
                    <Label :for="`badge-${item.key}`">{{ item.label() }}</Label>
                </div>
                <p
                    v-if="!badge.hasUsername"
                    class="text-sm text-text-muted"
                    data-test="badge-no-username"
                >
                    {{
                        $t(
                            'Without a username there is no profile QR code on the label.',
                        )
                    }}
                </p>
                <p
                    v-else-if="fields.username"
                    class="text-sm text-text-muted"
                    data-test="badge-qr-note"
                >
                    {{ $t('The label also shows a QR code to your profile.') }}
                </p>
                <p
                    v-else
                    class="text-sm text-text-muted"
                    data-test="badge-qr-off-note"
                >
                    {{
                        $t(
                            'With the username switched off, the label has no QR code to your profile either.',
                        )
                    }}
                </p>
                <p
                    v-if="badge.ticketTypeLocked"
                    class="text-sm text-text-muted"
                >
                    {{ $t('Crew labels always show the role.') }}
                </p>
                <Button
                    type="button"
                    class="self-start"
                    :disabled="saving"
                    data-test="badge-save"
                    @click="save"
                >
                    {{ $t('Save') }}
                </Button>
            </div>

            <img
                :src="previewUrl"
                :alt="$t('Preview of your badge label')"
                class="w-full max-w-md rounded-surfaces-inset edge-surfaces border-border"
                width="1109"
                height="608"
                data-test="badge-preview"
            />
        </div>
    </section>
</template>
