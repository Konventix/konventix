<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { update } from '@/routes/admin/events/lan-details';

/**
 * An event's LAN details for LAN directories (D-PUB-01, D-PUB-02, #757): how
 * it is attended, sleeping, showers, alcohol, smoking, age and food policy,
 * the three connection speeds, and the "not listed" switch. The questions
 * and their flags come from the server (`LanDetailsCardData`), in the LAN
 * Party Publishing Standard's own terms: a policy is the sum of the flags
 * ticked. Its own form and its own ADR-0038 dirty guard, beside the event
 * form, so a save here never sends the event's details and the other way
 * round. The page shows the card only while the brand has LPPS on.
 */
type BitsetKey =
    | 'attendanceMode'
    | 'sleeping'
    | 'alcoholPolicy'
    | 'smokingPolicy'
    | 'agePolicy'
    | 'foodPolicy';

const props = defineProps<{
    card: Konventix.Event.Data.LanDetailsCardData;
}>();

const form = useForm({ ...props.card.details });

useUnsavedChanges(() => form.isDirty);

function isOn(property: string, value: number): boolean {
    return (form[property as BitsetKey] & value) !== 0;
}

function toggle(property: string, value: number, on: boolean): void {
    const key = property as BitsetKey;
    form[key] = on ? form[key] | value : form[key] & ~value;
}

function submit(): void {
    form.put(update(props.card.eventId).url, { preserveScroll: true });
}
</script>

<template>
    <Card class="border-border bg-surface">
        <CardHeader
            ><CardTitle>{{ $t('LAN details') }}</CardTitle></CardHeader
        >
        <CardContent>
            <form class="flex flex-col gap-5" @submit.prevent="submit">
                <p class="text-sm text-text-muted">
                    {{
                        $t(
                            "Published in this brand's LAN directory document, with the dates, venue and public tickets. Leave a question empty to say nothing about it.",
                        )
                    }}
                </p>

                <div class="grid gap-2">
                    <label
                        class="flex items-start gap-2 text-sm"
                        for="lan-not-listed"
                    >
                        <input
                            id="lan-not-listed"
                            v-model="form.notListed"
                            type="checkbox"
                            class="mt-1 size-4 accent-accent"
                        />
                        <span>
                            <span class="block">{{
                                $t('Not listed in LAN directories')
                            }}</span>
                            <span class="block text-text-muted">{{
                                $t(
                                    "The event stays published, but this brand's LAN directory document leaves it out.",
                                )
                            }}</span>
                        </span>
                    </label>
                    <InputError :message="form.errors.notListed" />
                </div>

                <fieldset
                    v-for="field in props.card.fields"
                    :key="field.property"
                    class="grid gap-2"
                >
                    <legend class="mb-1 text-sm font-medium">
                        {{ $t(field.label) }}
                    </legend>
                    <div class="flex flex-wrap gap-x-6 gap-y-2">
                        <label
                            v-for="option in field.options"
                            :key="option.value"
                            class="flex items-center gap-2 text-sm"
                        >
                            <input
                                type="checkbox"
                                class="size-4 accent-accent"
                                :checked="isOn(field.property, option.value)"
                                @change="
                                    toggle(
                                        field.property,
                                        option.value,
                                        ($event.target as HTMLInputElement)
                                            .checked,
                                    )
                                "
                            />
                            {{ $t(option.label) }}
                        </label>
                    </div>
                    <InputError
                        :message="form.errors[field.property as BitsetKey]"
                    />
                </fieldset>

                <div class="grid gap-2">
                    <label class="flex items-center gap-2 text-sm">
                        <input
                            v-model="form.hasShowers"
                            type="checkbox"
                            class="size-4 accent-accent"
                        />
                        {{ $t('Showers are available') }}
                    </label>
                </div>

                <div class="grid gap-4 sm:grid-cols-3">
                    <div class="grid gap-2">
                        <Label for="lan-network">{{
                            $t('Local network (Mbps)')
                        }}</Label>
                        <Input
                            id="lan-network"
                            v-model.number="form.networkMbps"
                            type="number"
                            min="0"
                        />
                        <InputError :message="form.errors.networkMbps" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="lan-internet">{{
                            $t('Internet (Mbps)')
                        }}</Label>
                        <Input
                            id="lan-internet"
                            v-model.number="form.internetMbps"
                            type="number"
                            min="0"
                        />
                        <InputError :message="form.errors.internetMbps" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="lan-wifi">{{ $t('Wi-Fi (Mbps)') }}</Label>
                        <Input
                            id="lan-wifi"
                            v-model.number="form.wifiMbps"
                            type="number"
                            min="0"
                        />
                        <InputError :message="form.errors.wifiMbps" />
                    </div>
                </div>

                <div class="flex items-center gap-3">
                    <Button
                        type="submit"
                        variant="outline"
                        :disabled="form.processing"
                    >
                        {{ $t('Save LAN details') }}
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
        </CardContent>
    </Card>
</template>
