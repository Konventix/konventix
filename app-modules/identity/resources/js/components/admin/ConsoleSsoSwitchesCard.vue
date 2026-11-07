<script setup lang="ts">
import type { InertiaForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import InputError from '@/components/InputError.vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import type { TriState } from '../../lib/consoleOidc';

/** The two switches and the emergency accounts; edits the page's own form. */
const props = defineProps<{
    form: InertiaForm<{
        enabled: TriState;
        enforce: TriState;
    }>;
    status: Konventix.Identity.Data.ConsoleOidcStatusData;
}>();

const form = props.form;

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
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Switches') }}</CardTitle>
        </CardHeader>
        <CardContent class="grid gap-4">
            <div v-for="item in switches" :key="item.key" class="grid gap-2">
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
                v-if="props.status.enforce && !props.status.configured"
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
                    {{ $t('Emergency accounts (from the configuration)') }}
                </p>
                <ul
                    v-if="props.status.breakGlassEmails.length > 0"
                    class="list-inside list-disc text-sm"
                >
                    <li
                        v-for="email in props.status.breakGlassEmails"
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
</template>
