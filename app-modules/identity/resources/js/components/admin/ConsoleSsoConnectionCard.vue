<script setup lang="ts">
import type { InertiaForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import InputError from '@/components/InputError.vue';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { sourceText } from '../../lib/consoleOidc';
import ConsoleOidcConnectionTest from '../ConsoleOidcConnectionTest.vue';

/** The identity provider connection; edits the page's own form. */
const props = defineProps<{
    form: InertiaForm<{
        issuer: string;
        clientId: string;
        clientSecret: string;
        removeClientSecret: boolean;
        scopes: string;
        buttonLabel: string;
        groupsClaim: string;
    }>;
    status: Konventix.Identity.Data.ConsoleOidcStatusData;
}>();

const form = props.form;

/** The text fields, each with the value that applies while it is blank. */
const textFields = computed(() => [
    {
        key: 'issuer' as const,
        label: trans('Issuer URL'),
        source: props.status.sources.issuer,
        inEffect: props.status.issuer,
    },
    {
        key: 'clientId' as const,
        label: trans('Client ID'),
        source: props.status.sources.client_id,
        inEffect: props.status.clientId,
    },
    {
        key: 'scopes' as const,
        label: trans('Scopes'),
        source: props.status.sources.scopes,
        inEffect: props.status.scopes,
    },
    {
        key: 'buttonLabel' as const,
        label: trans('Button label'),
        source: props.status.sources.button_label,
        inEffect: props.status.buttonLabel,
    },
    {
        key: 'groupsClaim' as const,
        label: trans('Groups claim'),
        source: props.status.sources.groups_claim,
        inEffect: props.status.groupsClaim,
    },
]);

const secretSavedHere = computed(
    () => props.status.sources.client_secret === 'database',
);
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Connection') }}</CardTitle>
            <CardDescription>{{
                $t('An empty field uses the configuration (Helm values).')
            }}</CardDescription>
        </CardHeader>
        <CardContent class="grid gap-4">
            <div
                v-for="field in textFields"
                :key="field.key"
                class="grid gap-2"
            >
                <Label :for="`console-oidc-${field.key}`">{{
                    field.label
                }}</Label>
                <Input
                    :id="`console-oidc-${field.key}`"
                    v-model="form[field.key]"
                    :placeholder="field.inEffect ?? ''"
                    :aria-describedby="`console-oidc-${field.key}-source`"
                />
                <p
                    :id="`console-oidc-${field.key}-source`"
                    class="text-xs text-text-muted"
                >
                    {{ sourceText(field.source) }}
                </p>
                <InputError :message="form.errors[field.key]" />
            </div>

            <div class="grid gap-2">
                <Label for="console-oidc-clientSecret">{{
                    $t('Client secret')
                }}</Label>
                <Input
                    id="console-oidc-clientSecret"
                    v-model="form.clientSecret"
                    type="password"
                    autocomplete="new-password"
                    :disabled="form.removeClientSecret"
                    :placeholder="
                        props.status.hasClientSecret
                            ? $t('Saved — enter a new one to replace it')
                            : ''
                    "
                    aria-describedby="console-oidc-clientSecret-source"
                />
                <p
                    id="console-oidc-clientSecret-source"
                    class="text-xs text-text-muted"
                >
                    {{ sourceText(props.status.sources.client_secret) }}
                </p>
                <Label
                    v-if="secretSavedHere"
                    for="console-oidc-removeClientSecret"
                    class="flex items-center gap-2 text-sm font-normal"
                >
                    <Checkbox
                        id="console-oidc-removeClientSecret"
                        v-model="form.removeClientSecret"
                    />
                    {{
                        $t(
                            'Remove the secret saved here (the configuration applies again)',
                        )
                    }}
                </Label>
                <InputError :message="form.errors.clientSecret" />
            </div>

            <ConsoleOidcConnectionTest :issuer="form.issuer" />
        </CardContent>
    </Card>
</template>
