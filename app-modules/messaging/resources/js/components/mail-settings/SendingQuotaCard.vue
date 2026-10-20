<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

/**
 * A brand's sending-quota overrides (Task 14): a blank field keeps the
 * configured default, which the placeholder shows.
 */
defineProps<{
    defaults: { perHour: number; perDay: number };
    errors: Record<string, string | undefined>;
}>();

const perHour = defineModel<number | string | null>('perHour', {
    required: true,
});
const perDay = defineModel<number | string | null>('perDay', {
    required: true,
});
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Sending quota') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-4">
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div class="grid gap-2">
                    <Label for="mail-quota-per-hour">{{
                        $t('Mail per hour')
                    }}</Label>
                    <Input
                        id="mail-quota-per-hour"
                        v-model="perHour"
                        type="number"
                        min="1"
                        :placeholder="String(defaults.perHour)"
                    />
                    <InputError :message="errors.mailQuotaPerHour" />
                </div>
                <div class="grid gap-2">
                    <Label for="mail-quota-per-day">{{
                        $t('Mail per day')
                    }}</Label>
                    <Input
                        id="mail-quota-per-day"
                        v-model="perDay"
                        type="number"
                        min="1"
                        :placeholder="String(defaults.perDay)"
                    />
                    <InputError :message="errors.mailQuotaPerDay" />
                </div>
            </div>
            <p class="text-xs text-text-muted">
                {{
                    $t(
                        'Blank means the configured default (:perHour per hour, :perDay per day). Mail over the quota is held and released automatically when the next hour or day begins; urgent mail is never held. Brands without their own SMTP server share one budget, since they send through one account.',
                        {
                            perHour: String(defaults.perHour),
                            perDay: String(defaults.perDay),
                        },
                    )
                }}
            </p>
        </CardContent>
    </Card>
</template>
