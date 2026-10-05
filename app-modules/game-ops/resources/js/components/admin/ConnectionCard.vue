<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { nextTick } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { update as updateConnection } from '@/routes/admin/game-ops/connections';
import SecretField from './SecretField.vue';

/**
 * One connection of one brand (design §4.2). Spawnpoint needs Authentik's
 * client-credentials login and the webhook secret; TMT2 needs its admin token
 * and the URL it can reach Konventix at. Secrets are blank on load and
 * reset after a save, because the browser never holds them.
 */
const props = defineProps<{
    card: Konventix.GameOps.Data.ConnectionCardData;
}>();

function seed() {
    return {
        baseUrl: props.card.baseUrl ?? '',
        tokenUrl: props.card.tokenUrl ?? '',
        clientId: props.card.clientId ?? '',
        username: props.card.username ?? '',
        password: '',
        webhookHmac: '',
        token: '',
        webhookBaseUrl: props.card.webhookBaseUrl ?? '',
        clearWebhookHmac: false,
    };
}

const form = useForm(seed());

useUnsavedChanges(() => form.isDirty);

const prefix = `connection-${props.card.brandId}-${props.card.kind}`;

function submit(): void {
    form.put(
        updateConnection({ brand: props.card.brandId, kind: props.card.kind })
            .url,
        {
            preserveScroll: true,
            // The redirect back keeps this component, so the form does not
            // re-seed itself: take the saved values from the fresh props
            // (secrets blank, the set/not-set flags come from the props).
            onSuccess: () =>
                nextTick(() => {
                    form.defaults(seed());
                    form.reset();
                }),
        },
    );
}
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>
                {{ props.card.kind === 'spawnpoint' ? 'Spawnpoint' : 'TMT2' }}
            </CardTitle>
        </CardHeader>
        <CardContent>
            <form class="flex flex-col gap-4" @submit.prevent="submit">
                <div class="grid gap-2">
                    <Label :for="`${prefix}-base-url`">{{
                        $t('Base URL')
                    }}</Label>
                    <Input
                        :id="`${prefix}-base-url`"
                        v-model="form.baseUrl"
                        :placeholder="
                            props.card.kind === 'spawnpoint'
                                ? 'https://spawnpoint-api.example.org'
                                : 'http://tmt2.cs2.svc.cluster.local:8080'
                        "
                    />
                    <InputError :message="form.errors.baseUrl" />
                </div>

                <template v-if="props.card.kind === 'spawnpoint'">
                    <div class="grid gap-2">
                        <Label :for="`${prefix}-token-url`">{{
                            $t('Token URL')
                        }}</Label>
                        <Input
                            :id="`${prefix}-token-url`"
                            v-model="form.tokenUrl"
                        />
                        <InputError :message="form.errors.tokenUrl" />
                    </div>
                    <div class="grid gap-2 sm:grid-cols-2">
                        <div class="grid gap-2">
                            <Label :for="`${prefix}-client-id`">{{
                                $t('Client ID')
                            }}</Label>
                            <Input
                                :id="`${prefix}-client-id`"
                                v-model="form.clientId"
                            />
                            <InputError :message="form.errors.clientId" />
                        </div>
                        <div class="grid gap-2">
                            <Label :for="`${prefix}-username`">{{
                                $t('Service account')
                            }}</Label>
                            <Input
                                :id="`${prefix}-username`"
                                v-model="form.username"
                            />
                            <InputError :message="form.errors.username" />
                        </div>
                    </div>
                    <SecretField
                        :id="`${prefix}-password`"
                        v-model="form.password"
                        :label="$t('App password')"
                        :is-set="props.card.passwordSet"
                        :error="form.errors.password"
                    />
                    <SecretField
                        :id="`${prefix}-webhook-hmac`"
                        v-model="form.webhookHmac"
                        :label="$t('Webhook secret')"
                        :is-set="props.card.webhookHmacSet"
                        :error="form.errors.webhookHmac"
                    />
                    <div
                        v-if="props.card.webhookHmacSet"
                        class="flex items-start gap-2"
                    >
                        <Checkbox
                            :id="`${prefix}-clear-webhook-hmac`"
                            class="mt-0.5"
                            :model-value="form.clearWebhookHmac"
                            @update:model-value="
                                (value: boolean | 'indeterminate') =>
                                    (form.clearWebhookHmac = value === true)
                            "
                        />
                        <Label
                            :for="`${prefix}-clear-webhook-hmac`"
                            class="text-sm font-normal"
                            >{{
                                $t(
                                    'Remove the webhook secret (this installation does not receive Spawnpoint webhooks)',
                                )
                            }}</Label
                        >
                    </div>
                </template>

                <template v-else>
                    <SecretField
                        :id="`${prefix}-token`"
                        v-model="form.token"
                        :label="$t('Admin token')"
                        :is-set="props.card.tokenSet"
                        :error="form.errors.token"
                    />
                    <div class="grid gap-2">
                        <Label :for="`${prefix}-webhook-base-url`">{{
                            $t('Konventix URL for TMT2')
                        }}</Label>
                        <Input
                            :id="`${prefix}-webhook-base-url`"
                            v-model="form.webhookBaseUrl"
                        />
                        <p class="text-xs text-text-muted">
                            {{
                                $t(
                                    'Where TMT2 reaches this installation, in the cluster or on the public host.',
                                )
                            }}
                        </p>
                        <InputError :message="form.errors.webhookBaseUrl" />
                    </div>
                </template>

                <div class="flex items-center gap-3">
                    <Button type="submit" :disabled="form.processing">
                        {{ $t('Save') }}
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
