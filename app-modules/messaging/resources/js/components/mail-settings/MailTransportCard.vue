<script setup lang="ts">
import type { InertiaForm } from '@inertiajs/vue3';
import InputError from '@/components/InputError.vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';

/** The brand's own SMTP transport; edits the page's own form. */
const props = defineProps<{
    form: InertiaForm<{
        useCustomTransport: boolean;
        smtpHost: string | null;
        smtpPort: number | null;
        smtpUsername: string | null;
        smtpPassword: string | null;
        smtpScheme: string | null;
    }>;
    hasSmtpPassword: boolean;
}>();

const form = props.form;
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Transport') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-4">
            <div class="flex items-center gap-2">
                <Checkbox
                    id="custom-transport"
                    :model-value="form.useCustomTransport"
                    @update:model-value="
                        (value: boolean | 'indeterminate') => {
                            form.useCustomTransport = value === true;
                        }
                    "
                />
                <Label for="custom-transport">
                    {{ $t('Send through this brand’s own SMTP server') }}
                </Label>
            </div>
            <p class="text-xs text-text-muted">
                {{
                    $t(
                        'Unchecked, the brand sends through the application’s default mailer. Deliverability and reputation are per sending domain — a brand with its own domain should bring its own transport.',
                    )
                }}
            </p>

            <template v-if="form.useCustomTransport">
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div class="grid gap-2">
                        <Label for="smtp-host">{{ $t('Host') }}</Label>
                        <Input id="smtp-host" v-model="form.smtpHost" />
                        <InputError :message="form.errors.smtpHost" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="smtp-port">{{ $t('Port') }}</Label>
                        <Input
                            id="smtp-port"
                            v-model.number="form.smtpPort"
                            type="number"
                        />
                        <InputError :message="form.errors.smtpPort" />
                    </div>
                </div>
                <div class="grid gap-2">
                    <Label for="smtp-username">{{ $t('Username') }}</Label>
                    <Input id="smtp-username" v-model="form.smtpUsername" />
                    <InputError :message="form.errors.smtpUsername" />
                </div>
                <div class="grid gap-2">
                    <Label for="smtp-password">{{ $t('Password') }}</Label>
                    <Input
                        id="smtp-password"
                        v-model="form.smtpPassword"
                        type="password"
                        :placeholder="
                            props.hasSmtpPassword
                                ? $t('Stored — leave blank to keep')
                                : ''
                        "
                        autocomplete="new-password"
                    />
                    <InputError :message="form.errors.smtpPassword" />
                </div>
                <div class="grid gap-2">
                    <Label for="smtp-scheme">{{ $t('Scheme') }}</Label>
                    <NativeSelect id="smtp-scheme" v-model="form.smtpScheme">
                        <option :value="null">
                            {{ $t('Automatic') }}
                        </option>
                        <option value="smtp">
                            {{ 'smtp (STARTTLS)' }}
                        </option>
                        <option value="smtps">
                            {{ 'smtps (TLS)' }}
                        </option>
                    </NativeSelect>
                    <InputError :message="form.errors.smtpScheme" />
                </div>
            </template>
        </CardContent>
    </Card>
</template>
