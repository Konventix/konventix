<script setup lang="ts">
import type { InertiaForm } from '@inertiajs/vue3';
import InputError from '@/components/InputError.vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

/** One card of the operator settings; edits the page's own form. */
const props = defineProps<{
    form: InertiaForm<{
        addressLine: string;
        postalCode: string;
        city: string;
        countryCode: string;
    }>;
}>();

const form = props.form;
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Registered address') }}</CardTitle>
        </CardHeader>
        <CardContent class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div class="grid gap-2 sm:col-span-2">
                <Label for="addressLine">{{ $t('Street and number') }}</Label>
                <Input id="addressLine" v-model="form.addressLine" />
                <InputError :message="form.errors.addressLine" />
            </div>

            <div class="grid gap-2">
                <Label for="postalCode">{{ $t('Postal code') }}</Label>
                <Input id="postalCode" v-model="form.postalCode" />
                <InputError :message="form.errors.postalCode" />
            </div>

            <div class="grid gap-2">
                <Label for="city">{{ $t('City') }}</Label>
                <Input id="city" v-model="form.city" />
                <InputError :message="form.errors.city" />
            </div>

            <div class="grid gap-2">
                <Label for="countryCode">{{ $t('Country code') }}</Label>
                <Input
                    id="countryCode"
                    v-model="form.countryCode"
                    maxlength="2"
                    required
                />
                <InputError :message="form.errors.countryCode" />
                <p class="text-xs text-text-muted">
                    {{ $t('Two letters, ISO 3166-1 — what ZUGFeRD expects.') }}
                </p>
            </div>
        </CardContent>
    </Card>
</template>
