<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, nextTick, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { formatDateTime } from '@/lib/datetime';
import {
    test as testConnectionRoute,
    update as updateConnection,
} from '@/routes/admin/game-ops/connections';
import SecretField from './SecretField.vue';

/**
 * One connection of one brand (design §4.2). Spawnpoint needs Authentik's
 * client-credentials login and the webhook secret; TMT2 needs its admin token
 * and the URL it can reach Konventix at. Secrets are blank on load and
 * reset after a save, because the browser never holds them.
 */
const props = defineProps<{
    card: Konventix.GameOps.Data.ConnectionCardData;
    /** Whether "Test connection" supports this kind and a connection is stored. */
    canTest: boolean;
    /**
     * Spawnpoint's templates for this brand: `undefined` while they load,
     * `null` when Spawnpoint is not connected or does not answer.
     */
    templates?: Konventix.GameOps.Data.TemplateOptionData[] | null;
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

const testing = ref(false);

/**
 * A stored secret belongs to the endpoint it was entered for: when the base
 * URL or the token URL changes, a blank secret field clears it on save
 * (`SaveConnection`), so the form says so before the operator presses Save.
 */
const endpointMoved = computed(() => {
    if (!props.card.configured) {
        return false;
    }

    const anySecretSet =
        props.card.passwordSet ||
        props.card.webhookHmacSet ||
        props.card.tokenSet;
    const baseMoved =
        form.baseUrl.trim().replace(/\/+$/, '') !== (props.card.baseUrl ?? '');
    const tokenMoved =
        props.card.kind === 'spawnpoint' &&
        form.tokenUrl.trim() !== (props.card.tokenUrl ?? '');

    return anySecretSet && (baseMoved || tokenMoved);
});

function testConnection(): void {
    testing.value = true;
    router.post(
        testConnectionRoute({
            brand: props.card.brandId,
            kind: props.card.kind,
        }).url,
        {},
        {
            preserveScroll: true,
            // The test changes the stored outcome and Spawnpoint's template
            // cache: the list is read again with the fresh page.
            onSuccess: () => router.reload({ only: ['templates'] }),
            onFinish: () => (testing.value = false),
        },
    );
}

function outcomeLabel(outcome: string | null): string {
    switch (outcome) {
        case 'ok':
            return trans('working');
        case 'misconfigured':
            return trans('credentials or settings wrong');
        case 'unreachable':
            return trans('not reachable');
        default:
            return trans('unexpected answer');
    }
}

function hours(seconds: number): string {
    return String(Math.round((seconds / 3600) * 10) / 10);
}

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
            onSuccess: () => {
                // The redirect back carries no templates: ask again (a
                // changed URL or secret may change the answer).
                router.reload({ only: ['templates'] });
                void nextTick(() => {
                    form.defaults(seed());
                    form.reset();
                });
            },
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
                                : 'http://tmt2.tmt2.svc.cluster.local:8080'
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

                <div
                    v-if="props.canTest || props.card.lastTestedAt"
                    class="flex flex-wrap items-center gap-3"
                >
                    <Button
                        v-if="props.canTest"
                        type="button"
                        variant="outline"
                        :disabled="testing || form.isDirty"
                        @click="testConnection"
                    >
                        {{ $t('Test connection') }}
                    </Button>
                    <span
                        v-if="props.card.lastTestedAt"
                        class="text-sm text-text-muted"
                    >
                        {{
                            $t('Last test :time: :outcome', {
                                time: formatDateTime(props.card.lastTestedAt),
                                outcome: outcomeLabel(
                                    props.card.lastTestOutcome,
                                ),
                            })
                        }}
                    </span>
                </div>

                <p
                    v-if="endpointMoved"
                    role="status"
                    class="text-sm text-warning"
                >
                    {{
                        $t(
                            'The URL changed: stored secrets you leave empty are removed on save. Enter them again for the new address.',
                        )
                    }}
                </p>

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

            <section
                v-if="props.card.kind === 'spawnpoint' && props.card.configured"
                class="mt-6 flex flex-col gap-2"
                :data-test="`templates-${props.card.brandId}`"
            >
                <h3 class="text-sm font-semibold">
                    {{ $t('Spawnpoint templates') }}
                </h3>
                <p
                    v-if="props.templates === undefined"
                    class="text-sm text-text-muted"
                >
                    {{ $t('Loading templates…') }}
                </p>
                <p
                    v-else-if="props.templates === null"
                    role="status"
                    class="text-sm text-warning"
                >
                    {{
                        $t(
                            'Spawnpoint did not answer, so its templates cannot be listed. Check the connection and test it.',
                        )
                    }}
                </p>
                <p
                    v-else-if="props.templates.length === 0"
                    class="text-sm text-text-muted"
                >
                    {{ $t('Spawnpoint offers no templates to this account.') }}
                </p>
                <Table v-else>
                    <TableHeader>
                        <TableRow>
                            <TableHead scope="col">{{
                                $t('Template')
                            }}</TableHead>
                            <TableHead scope="col">{{ $t('Ready') }}</TableHead>
                            <TableHead scope="col">{{
                                $t('Active build')
                            }}</TableHead>
                            <TableHead scope="col">{{
                                $t('Build policy')
                            }}</TableHead>
                            <TableHead scope="col">{{
                                $t('Default lifetime (h)')
                            }}</TableHead>
                            <TableHead scope="col">{{
                                $t('Maximum lifetime (h)')
                            }}</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        <TableRow
                            v-for="template in props.templates"
                            :key="template.name"
                        >
                            <TableCell>{{ template.name }}</TableCell>
                            <TableCell>{{ template.readyServers }}</TableCell>
                            <TableCell>{{
                                template.activeBuild ?? '—'
                            }}</TableCell>
                            <TableCell>{{ template.buildPolicy }}</TableCell>
                            <TableCell>{{
                                hours(template.defaultTtlSeconds)
                            }}</TableCell>
                            <TableCell>{{
                                hours(template.maxTtlSeconds)
                            }}</TableCell>
                        </TableRow>
                    </TableBody>
                </Table>
            </section>
        </CardContent>
    </Card>
</template>
