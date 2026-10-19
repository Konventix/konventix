<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import { redirect as consoleOidcRedirect } from '@/routes/console-oidc';

/**
 * The console's single sign-on button (#534 spec §6.3): "Mit <Label>
 * einloggen" above the password form. A plain link, not an Inertia visit —
 * the provider is another origin. Disabled with a notice while the provider
 * cannot be reached; under SSO only the notice adds that just the emergency
 * accounts can use a password meanwhile. Shows the callback's refusal
 * (`errors.sso`).
 */
defineProps<{ sso: Konventix.Identity.Data.ConsoleSsoLoginData }>();

const page = usePage();

const refusal = computed(
    () => (page.props.errors as Record<string, string | undefined>).sso,
);
</script>

<template>
    <div class="flex flex-col gap-3" data-test="console-sso">
        <Button v-if="sso.available" as-child class="w-full">
            <a :href="consoleOidcRedirect().url">{{
                $t('Sign in with :label', { label: sso.buttonLabel })
            }}</a>
        </Button>
        <template v-else>
            <Button type="button" class="w-full" disabled>
                {{ $t('Sign in with :label', { label: sso.buttonLabel }) }}
            </Button>
            <p
                role="status"
                class="text-center text-sm text-danger"
                data-test="console-sso-unavailable"
            >
                {{
                    $t(
                        'Single sign-on is unavailable: the identity provider cannot be reached.',
                    )
                }}
                <template v-if="sso.ssoOnly">
                    {{
                        $t(
                            'Only emergency accounts can sign in with a password until it is back.',
                        )
                    }}
                </template>
            </p>
        </template>
        <p
            v-if="refusal"
            role="alert"
            class="text-center text-sm text-danger"
            data-test="console-sso-error"
        >
            {{ refusal }}
        </p>
    </div>
</template>
