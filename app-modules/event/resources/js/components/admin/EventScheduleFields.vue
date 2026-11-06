<script setup lang="ts">
import DateField from '@/components/datetime/DateField.vue';
import TimeField from '@/components/datetime/TimeField.vue';
import InputError from '@/components/InputError.vue';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
/**
 * The wall-clock start and end of the event and the zone they are read in
 * (ADR-0027). The page owns the joined `startsAt`/`endsAt` strings; this
 * takes the date and the time of each as four separate models.
 */
const startsOn = defineModel<string>('startsOn', { required: true });
const startsAtTime = defineModel<string>('startsAtTime', { required: true });
const endsOn = defineModel<string>('endsOn', { required: true });
const endsAtTime = defineModel<string>('endsAtTime', { required: true });
const timezone = defineModel<string>('timezone', { required: true });

defineProps<{ errors: Partial<Record<string, string>> }>();
</script>

<template>
    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
        <DateField
            id="edit-starts-date"
            v-model="startsOn"
            :label="$t('Starts on')"
            :error="errors.startsAt"
        />
        <TimeField
            id="edit-starts-time"
            v-model="startsAtTime"
            :label="$t('Starts at')"
            :hint="$t('The event\'s own clock, not yours.')"
        />
        <DateField
            id="edit-ends-date"
            v-model="endsOn"
            :label="$t('Ends on')"
            :error="errors.endsAt"
        />
        <TimeField
            id="edit-ends-time"
            v-model="endsAtTime"
            :label="$t('Ends at')"
            :hint="$t('The event\'s own clock, not yours.')"
        />
        <div class="grid gap-2 sm:col-span-2">
            <Label for="edit-tz">{{ $t('Timezone') }}</Label>
            <Input
                id="edit-tz"
                v-model="timezone"
                aria-describedby="edit-tz-hint edit-tz-error"
            />
            <p id="edit-tz-hint" class="text-xs text-text-muted">
                {{
                    $t(
                        'The zone the two clocks above are read in — an IANA name such as Europe/Berlin.',
                    )
                }}
            </p>
            <InputError id="edit-tz-error" :message="errors.timezone" />
        </div>
    </div>
</template>
