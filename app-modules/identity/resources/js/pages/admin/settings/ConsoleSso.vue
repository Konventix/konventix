<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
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
import { NativeSelect } from '@/components/ui/native-select';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { update } from '@/routes/admin/settings/console-sso';
import ConsoleOidcConnectionTest from '../../../components/ConsoleOidcConnectionTest.vue';
import ConsoleOidcMappingEditor from '../../../components/ConsoleOidcMappingEditor.vue';
import { fromTriState, sourceText, toTriState } from '../../../lib/consoleOidc';

/**
 * Settings › Console sign-in (#534): the operator's identity provider for
 * this console, the two switches, and which provider groups grant which
 * console roles. A blank field inherits the configuration (Helm values);
 * each field says where the value in effect comes from. The client secret
 * is write-only; the break-glass list is configuration only and shown
 * read-only. Without the role-management capability the connection form is
 * read-only too: issuer control is account control.
 */
const props = defineProps<{
    settings: Konventix.Identity.Data.ConsoleOidcSettingsData;
    status: Konventix.Identity.Data.ConsoleOidcStatusData;
    mappings: Konventix.Identity.Data.ConsoleOidcRoleMappingData[];
    roles: Konventix.Identity.Data.ConsoleOidcRoleOptionData[];
    /** Mapping console roles also needs the role-management capability. */
    canEditMappings: boolean;
    /** So does the connection: whoever controls the issuer controls who signs in. */
    canEditSettings: boolean;
}>();

const form = useForm({
    enabled: toTriState(props.settings.enabled),
    enforce: toTriState(props.settings.enforce),
    issuer: props.settings.issuer ?? '',
    clientId: props.settings.clientId ?? '',
    clientSecret: '',
    removeClientSecret: false,
    scopes: props.settings.scopes ?? '',
    buttonLabel: props.settings.buttonLabel ?? '',
    groupsClaim: props.settings.groupsClaim ?? '',
});

const mappingEditor = ref<{ isDirty: boolean } | null>(null);

useUnsavedChanges(
    () => form.isDirty || (mappingEditor.value?.isDirty ?? false),
);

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

const switches = computed(() => [
    {
        key: 'enabled' as const,
        label: trans('Console sign-in through OIDC'),
        configured: props.status.configEnabled,
        hint: trans(
            'Shows the single sign-on button on the console login page.',
        ),
    },
    {
        key: 'enforce' as const,
        label: trans('SSO only'),
        configured: props.status.configEnforce,
        hint: trans(
            'Password, passkey and password reset on the console only for the emergency accounts below. Brand sites are not affected.',
        ),
    },
]);

const secretSavedHere = computed(
    () => props.status.sources.client_secret === 'database',
);

function submit(): void {
    form.transform((data) => ({
        ...data,
        enabled: fromTriState(data.enabled),
        enforce: fromTriState(data.enforce),
    })).put(update().url, {
        preserveScroll: true,
        onSuccess: () => {
            form.reset('clientSecret', 'removeClientSecret');
            form.defaults();
        },
    });
}
</script>

<template>
    <Head :title="$t('Console sign-in')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Console sign-in')"
            :description="
                $t(
                    'Staff sign in to this console with your identity provider (OpenID Connect).',
                )
            "
        />

        <Card class="max-w-3xl">
            <CardHeader>
                <CardTitle>{{ $t('How it works') }}</CardTitle>
            </CardHeader>
            <CardContent class="grid gap-2 text-sm">
                <p>
                    {{
                        $t(
                            'The first sign-in creates the account, and the groups the identity provider sends decide the console roles.',
                        )
                    }}
                </p>
                <p>
                    {{
                        $t(
                            'Konventix asks for no second factor of its own after a single sign-on: multi-factor authentication is handled by the identity provider.',
                        )
                    }}
                </p>
                <p>
                    {{
                        $t(
                            'A role the identity provider no longer grants is removed at the next single sign-on of that person; open sessions keep their roles until then. Roles assigned by hand are never touched.',
                        )
                    }}
                </p>
                <p>
                    {{
                        $t(
                            'Register this redirect URL at your identity provider:',
                        )
                    }}
                    <code
                        class="break-all"
                        data-test="console-oidc-callback-url"
                        >{{ status.callbackUrl }}</code
                    >
                </p>
            </CardContent>
        </Card>

        <form class="grid max-w-3xl gap-6" novalidate @submit.prevent="submit">
            <p
                v-if="!canEditSettings"
                class="text-sm text-text-muted"
                data-test="console-oidc-settings-locked"
            >
                {{
                    $t(
                        'The connection can only be changed by people who may also manage roles: whoever controls the identity provider controls who signs in.',
                    )
                }}
            </p>
            <fieldset :disabled="!canEditSettings" class="grid min-w-0 gap-6">
                <Card>
                    <CardHeader>
                        <CardTitle>{{ $t('Connection') }}</CardTitle>
                        <CardDescription>{{
                            $t(
                                'An empty field uses the configuration (Helm values).',
                            )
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
                                    status.hasClientSecret
                                        ? $t(
                                              'Saved — enter a new one to replace it',
                                          )
                                        : ''
                                "
                                aria-describedby="console-oidc-clientSecret-source"
                            />
                            <p
                                id="console-oidc-clientSecret-source"
                                class="text-xs text-text-muted"
                            >
                                {{ sourceText(status.sources.client_secret) }}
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

                <Card>
                    <CardHeader>
                        <CardTitle>{{ $t('Switches') }}</CardTitle>
                    </CardHeader>
                    <CardContent class="grid gap-4">
                        <div
                            v-for="item in switches"
                            :key="item.key"
                            class="grid gap-2"
                        >
                            <Label :for="`console-oidc-${item.key}`">{{
                                item.label
                            }}</Label>
                            <NativeSelect
                                :id="`console-oidc-${item.key}`"
                                v-model="form[item.key]"
                                class="max-w-xs"
                                :aria-describedby="`console-oidc-${item.key}-hint`"
                            >
                                <option value="">
                                    {{
                                        item.configured
                                            ? $t('Default (configuration: on)')
                                            : $t('Default (configuration: off)')
                                    }}
                                </option>
                                <option value="on">{{ $t('On') }}</option>
                                <option value="off">{{ $t('Off') }}</option>
                            </NativeSelect>
                            <p
                                :id="`console-oidc-${item.key}-hint`"
                                class="text-xs text-text-muted"
                            >
                                {{ item.hint }}
                            </p>
                            <InputError :message="form.errors[item.key]" />
                        </div>

                        <p
                            v-if="status.enforce && !status.configured"
                            class="text-sm text-warning"
                            role="status"
                            data-test="console-oidc-enforce-unconfigured"
                        >
                            {{
                                $t(
                                    'SSO only is switched on, but single sign-on is not set up (issuer, client ID and client secret). Password login stays open until it is.',
                                )
                            }}
                        </p>

                        <div class="grid gap-2">
                            <p class="text-sm font-medium">
                                {{
                                    $t(
                                        'Emergency accounts (from the configuration)',
                                    )
                                }}
                            </p>
                            <ul
                                v-if="status.breakGlassEmails.length > 0"
                                class="list-inside list-disc text-sm"
                            >
                                <li
                                    v-for="email in status.breakGlassEmails"
                                    :key="email"
                                >
                                    {{ email }}
                                </li>
                            </ul>
                            <p
                                v-else
                                class="text-sm text-warning"
                                role="status"
                                data-test="console-oidc-no-break-glass"
                            >
                                {{
                                    $t(
                                        'No emergency account is configured. With SSO only switched on, nobody can sign in with a password if the identity provider fails; the way out is the command identity:console-sso:disable.',
                                    )
                                }}
                            </p>
                        </div>
                    </CardContent>
                </Card>
            </fieldset>

            <div v-if="canEditSettings" class="flex items-center gap-4">
                <Button type="submit" :disabled="form.processing">{{
                    $t('Save')
                }}</Button>
                <p
                    v-if="form.isDirty"
                    class="text-sm text-warning"
                    role="status"
                >
                    {{ $t('Unsaved changes') }}
                </p>
            </div>
        </form>

        <p
            v-if="!canEditMappings"
            class="max-w-3xl text-sm text-text-muted"
            data-test="console-oidc-mapping-locked"
        >
            {{
                $t(
                    'The group to role mapping can only be changed by people who may also manage roles.',
                )
            }}
        </p>
        <ConsoleOidcMappingEditor
            v-else
            ref="mappingEditor"
            class="max-w-3xl"
            :mappings="mappings"
            :roles="roles"
        />
    </div>
</template>
