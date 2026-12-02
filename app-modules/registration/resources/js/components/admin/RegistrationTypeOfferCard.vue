<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import {
    approvalLabel,
    confirmationGateLabel,
    visibilityLabel,
} from '../../lib/labels';
/**
 * The type's name, event and the axes that freeze once registrations exist
 * (ADR-0005): the page passes `termsFrozen` and this disables exactly those
 * fields. One model per field, so the page keeps its own `useForm`.
 */
const name = defineModel<string>('name', { required: true });
const eventId = defineModel<string>('eventId', { required: true });
const visibility = defineModel<
    Konventix.Registration.Data.RegistrationTypeData['visibility']
>('visibility', { required: true });
const approval = defineModel<
    Konventix.Registration.Data.RegistrationTypeData['approval']
>('approval', { required: true });
const confirmationGate = defineModel<
    Konventix.Registration.Data.RegistrationTypeData['confirmationGate']
>('confirmationGate', { required: true });
const maxQuantityPerRegistration = defineModel<
    Konventix.Registration.Data.RegistrationTypeData['maxQuantityPerRegistration']
>('maxQuantityPerRegistration', { required: true });
/** #821: an extra such as "+1 Tisch", booked only with an own registration of the event. */
const isAddOn = defineModel<boolean>('isAddOn', { required: true });

defineProps<{
    termsFrozen: boolean;
    events: { id: string; name: string; brandId: string }[];
    options: Record<string, string[]>;
    eventPageUrl: string | null;
    errors: Partial<Record<string, string>>;
}>();
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('The offer') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-4">
            <p
                v-if="termsFrozen"
                class="rounded-md border border-warning/30 bg-warning/10 p-3 text-sm text-text"
            >
                {{
                    $t(
                        'People have already registered under these terms. Name, visibility and quota links stay editable; everything else would reinterpret their registrations, so it needs a new type.',
                    )
                }}
            </p>

            <div class="grid gap-2">
                <Label for="type-name">{{ $t('Name') }}</Label>
                <Input id="type-name" v-model="name" />
                <InputError :message="errors.name" />
            </div>

            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div class="grid gap-2">
                    <Label for="type-event">{{ $t('Event') }}</Label>
                    <NativeSelect
                        id="type-event"
                        v-model="eventId"
                        :disabled="termsFrozen"
                    >
                        <option
                            v-for="event in events"
                            :key="event.id"
                            :value="event.id"
                        >
                            {{ event.name }}
                        </option>
                    </NativeSelect>
                    <InputError :message="errors.eventId" />
                </div>

                <div class="grid gap-2">
                    <Label for="type-visibility">{{ $t('Visibility') }}</Label>
                    <NativeSelect id="type-visibility" v-model="visibility">
                        <option
                            v-for="value in options.visibility"
                            :key="value"
                            :value="value"
                        >
                            {{ visibilityLabel(value) }}
                        </option>
                    </NativeSelect>
                    <InputError :message="errors.visibility" />
                    <p class="text-sm text-text-muted">
                        <template v-if="visibility === 'public'">{{
                            $t(
                                'This type is offered on the event’s own public page, never in the shop, and appears there as soon as you save.',
                            )
                        }}</template>
                        <template v-else-if="visibility === 'invite_only'">{{
                            $t(
                                'This type is not offered on the event’s public page. It is reachable by invitation only — an invited person gets their own link.',
                            )
                        }}</template>
                        <template v-else>{{
                            $t(
                                'This type is not offered on the event’s public page. It is reachable only by someone who has the link.',
                            )
                        }}</template>
                        <a
                            v-if="eventPageUrl && visibility === 'public'"
                            :href="eventPageUrl"
                            target="_blank"
                            rel="noopener"
                            class="text-accent hover:underline"
                        >
                            {{ $t('Open the event page') }}
                        </a>
                    </p>
                </div>

                <div class="grid gap-2">
                    <Label for="type-approval">{{ $t('Approval') }}</Label>
                    <NativeSelect
                        id="type-approval"
                        v-model="approval"
                        :disabled="termsFrozen"
                    >
                        <option
                            v-for="value in options.approval"
                            :key="value"
                            :value="value"
                        >
                            {{ approvalLabel(value) }}
                        </option>
                    </NativeSelect>
                    <InputError :message="errors.approval" />
                </div>

                <div class="grid gap-2">
                    <Label for="type-gate">
                        {{ $t('Confirmation gate') }}
                    </Label>
                    <NativeSelect
                        id="type-gate"
                        v-model="confirmationGate"
                        :disabled="termsFrozen"
                    >
                        <option
                            v-for="value in options.confirmationGate"
                            :key="value"
                            :value="value"
                        >
                            {{ confirmationGateLabel(value) }}
                        </option>
                    </NativeSelect>
                    <InputError :message="errors.confirmationGate" />
                </div>

                <div class="grid gap-2">
                    <Label for="type-max-quantity">{{
                        $t('Maximum per registration')
                    }}</Label>
                    <Input
                        id="type-max-quantity"
                        v-model.number="maxQuantityPerRegistration"
                        type="number"
                        min="1"
                        :placeholder="'1'"
                    />
                    <p class="text-xs text-text-muted">
                        {{
                            $t(
                                'How many units one person may buy in a single registration. Empty means one, and the form then offers no choice.',
                            )
                        }}
                    </p>
                    <InputError :message="errors.maxQuantityPerRegistration" />
                </div>
            </div>
            <div class="grid gap-2">
                <label
                    class="flex items-start gap-2 text-sm"
                    for="type-is-addon"
                >
                    <input
                        id="type-is-addon"
                        v-model="isAddOn"
                        type="checkbox"
                        class="mt-1 size-4 accent-accent"
                        aria-describedby="type-is-addon-hint"
                    />
                    <span>
                        <span class="block">{{
                            $t('Add-on to a registration')
                        }}</span>
                        <span
                            id="type-is-addon-hint"
                            class="block text-text-muted"
                            >{{
                                $t(
                                    'For extras such as an extra table: no ticket of its own, booked only by somebody with an own registration of this event, and listed below the tickets as an extra.',
                                )
                            }}</span
                        >
                    </span>
                </label>
                <InputError :message="errors.isAddOn" />
            </div>
        </CardContent>
    </Card>
</template>
