<script setup lang="ts">
import type { InertiaForm } from '@inertiajs/vue3';
import InputError from '@/components/InputError.vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

/** Sender identity and quiet-hours timezone; edits the page's own form. */
const props = defineProps<{
    form: InertiaForm<{
        fromName: string;
        fromAddress: string;
        replyTo: string | null;
        timezone: string | null;
    }>;
}>();

const form = props.form;
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Sender identity') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-4">
            <div class="grid gap-2">
                <Label for="from-name">{{ $t('From name') }}</Label>
                <Input id="from-name" v-model="form.fromName" />
                <InputError :message="form.errors.fromName" />
            </div>
            <div class="grid gap-2">
                <Label for="from-address">{{ $t('From address') }}</Label>
                <Input
                    id="from-address"
                    v-model="form.fromAddress"
                    type="email"
                    :placeholder="'hello@brand.example'"
                />
                <InputError :message="form.errors.fromAddress" />
            </div>
            <div class="grid gap-2">
                <Label for="reply-to">{{
                    $t('Support address (optional)')
                }}</Label>
                <Input id="reply-to" v-model="form.replyTo" type="email" />
                <p class="text-xs text-text-muted">
                    {{
                        $t(
                            "Replies to this brand's mail go here, and the shop footer shows it. Empty: the operator's contact address is used instead, and shown publicly.",
                        )
                    }}
                </p>
                <InputError :message="form.errors.replyTo" />
            </div>
            <div class="grid gap-2">
                <Label for="timezone">{{ $t('Quiet-hours timezone') }}</Label>
                <Input
                    id="timezone"
                    v-model="form.timezone"
                    :placeholder="'Europe/Berlin'"
                />
                <p class="text-xs text-text-muted">
                    {{
                        $t(
                            'Fallback for recipients without their own timezone: digests defer to 08:00 in this zone.',
                        )
                    }}
                </p>
                <InputError :message="form.errors.timezone" />
            </div>
        </CardContent>
    </Card>
</template>
