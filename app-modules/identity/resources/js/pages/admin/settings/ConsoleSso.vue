<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { Button } from '@/components/ui/button';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { update } from '@/routes/admin/settings/console-sso';
import ConsoleSsoConnectionCard from '../../../components/admin/ConsoleSsoConnectionCard.vue';
import ConsoleSsoHowItWorksCard from '../../../components/admin/ConsoleSsoHowItWorksCard.vue';
import ConsoleSsoSwitchesCard from '../../../components/admin/ConsoleSsoSwitchesCard.vue';
import ConsoleOidcMappingEditor from '../../../components/ConsoleOidcMappingEditor.vue';
import { fromTriState, toTriState } from '../../../lib/consoleOidc';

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

        <ConsoleSsoHowItWorksCard :callback-url="status.callbackUrl" />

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
                <ConsoleSsoConnectionCard :form="form" :status="status" />

                <ConsoleSsoSwitchesCard :form="form" :status="status" />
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
