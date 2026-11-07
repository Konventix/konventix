<script setup lang="ts">
import type { InertiaForm } from '@inertiajs/vue3';
import { Plus, X } from '@lucide/vue';
import { ref } from 'vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { couponAudienceRuleLabel } from '../../lib/labels';
import { couponTargetDisplay as display } from './couponEditor';
import type { CouponFormFields } from './couponEditor';

/**
 * The "Who may use it" card of the coupon editor: the event rules chosen so
 * far (any one is enough) and the pickers to add one.
 */
const props = defineProps<{
    couponForm: InertiaForm<CouponFormFields>;
    audienceRules: string[];
    events: { id: string; name: string }[];
}>();
// The form is the page's to mutate; this card only binds its own fields.
const form = props.couponForm;

const pickRule = ref(props.audienceRules[0] ?? 'event_audience');
const pickEvent = ref('');

function addAudience(): void {
    const event = props.events.find((e) => e.id === pickEvent.value);

    if (!event) {
        return;
    }

    form.audiences = [
        ...form.audiences,
        { rule: pickRule.value, eventId: event.id, label: event.name },
    ];
    pickEvent.value = '';
}

function removeAudience(index: number): void {
    form.audiences = form.audiences.filter((_, i) => i !== index);
}
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Who may use it') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-4">
            <p
                v-if="form.audiences.length === 0"
                class="text-sm text-text-muted"
            >
                {{ $t('Anyone holding a code.') }}
            </p>
            <ul v-else class="flex flex-col gap-2">
                <li
                    v-for="(audience, index) in form.audiences"
                    :key="`${audience.rule}:${audience.eventId}`"
                    class="flex items-center justify-between gap-3 rounded-surfaces-inset border border-border px-3 py-2 text-sm"
                >
                    <span>
                        {{ couponAudienceRuleLabel(audience.rule) }}:
                        <span
                            :class="
                                audience.label === null
                                    ? 'text-warning'
                                    : undefined
                            "
                            >{{
                                display(
                                    'event',
                                    audience.eventId,
                                    audience.label,
                                )
                            }}</span
                        >
                    </span>
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        class="size-5"
                        @click="removeAudience(index)"
                    >
                        <X class="size-3" />
                        <span class="sr-only">{{ $t('Remove') }}</span>
                    </Button>
                </li>
            </ul>
            <p v-if="form.audiences.length > 1" class="text-xs text-text-muted">
                {{ $t('Any one of these rules is enough.') }}
            </p>
            <div class="flex flex-wrap items-end gap-2">
                <div class="grid gap-1">
                    <Label for="coupon-audience-rule">{{ $t('Rule') }}</Label>
                    <NativeSelect id="coupon-audience-rule" v-model="pickRule">
                        <option
                            v-for="rule in props.audienceRules"
                            :key="rule"
                            :value="rule"
                        >
                            {{ couponAudienceRuleLabel(rule) }}
                        </option>
                    </NativeSelect>
                </div>
                <div class="grid min-w-56 gap-1">
                    <Label for="coupon-audience-event">{{ $t('Event') }}</Label>
                    <NativeSelect
                        id="coupon-audience-event"
                        v-model="pickEvent"
                    >
                        <option value="" disabled>
                            {{ $t('Pick one…') }}
                        </option>
                        <option
                            v-for="event in props.events"
                            :key="event.id"
                            :value="event.id"
                        >
                            {{ event.name }}
                        </option>
                    </NativeSelect>
                </div>
                <Button
                    type="button"
                    variant="outline"
                    :disabled="pickEvent === ''"
                    @click="addAudience"
                >
                    <Plus class="size-4" />
                    {{ $t('Add') }}
                </Button>
            </div>
        </CardContent>
    </Card>
</template>
