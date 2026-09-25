<script setup lang="ts">
import { Form, Head } from '@inertiajs/vue3';
import InputError from '@/components/InputError.vue';
import TextLink from '@/components/TextLink.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { login } from '@/routes';
import { store } from '@/routes/social/complete';

/**
 * What the provider could not tell us. Steam asserts no email address at all,
 * so an account created this way still needs one before it can be verified,
 * recovered, or written to.
 *
 * The identity itself is not on this page in any form — it lives in the
 * session, verified, and the POST carries only what the person typed. A hidden
 * field naming the provider account would be a field an attacker could change.
 *
 * `legalTexts` is every policy version the brand requires agreement to (#350),
 * one checkbox each, the same block as `auth/Register.vue` — a root page cannot
 * import a module component, so the two copies are deliberate. An unticked box
 * posts nothing, which is what the server's `accepted` rule refuses. Each box
 * carries `aria-required="true"` through `ui/checkbox`, and the `required` prop
 * stays off for the native-bubble reason explained there (#361).
 */
const props = defineProps<{
    provider: string;
    providerLabel: string;
    suggestedName: string | null;
    legalTexts: Konventix.Platform.Data.SignupLegalTextData[];
}>();

// Layout props, the way every other auth page declares itself — the shell is
// applied by the layout resolver rather than imported here. `layout: null`
// opts out of a layout entirely, which is a different thing and not what this
// page wants.
defineOptions({
    layout: {
        title: 'Finish setting up your account',
        description:
            'We still need an email address so you can verify your account and recover it later.',
    },
});
</script>

<template>
    <div class="flex flex-col gap-6">
        <Head :title="$t('Finish setting up your account')" />

        <p class="text-sm text-text-muted">
            {{
                $t(':provider verified who you are.', {
                    provider: props.providerLabel,
                })
            }}
        </p>

        <Form
            v-bind="store.form(props.provider)"
            v-slot="{ errors, processing }"
            class="flex flex-col gap-6"
        >
            <div class="grid gap-6">
                <div class="grid gap-2">
                    <Label for="name">{{ $t('Display name') }}</Label>
                    <Input
                        id="name"
                        name="name"
                        type="text"
                        required
                        autofocus
                        autocomplete="name"
                        :default-value="props.suggestedName ?? ''"
                    />
                    <InputError :message="errors.name" />
                </div>
                <div class="grid gap-2">
                    <Label for="username">{{ $t('Username') }}</Label>
                    <Input
                        id="username"
                        name="username"
                        type="text"
                        required
                        autocomplete="username"
                        :placeholder="'ada-lovelace'"
                    />
                    <InputError :message="errors.username" />
                    <p class="text-xs text-text-muted">
                        {{
                            $t(
                                'Your public handle: lowercase letters, numbers and hyphens only, starting and ending with a letter or number.',
                            )
                        }}
                    </p>
                </div>

                <div class="grid gap-2">
                    <Label for="email">{{ $t('Email address') }}</Label>
                    <Input
                        id="email"
                        name="email"
                        type="email"
                        required
                        autocomplete="email"
                    />
                    <InputError :message="errors.email" />
                    <p class="text-xs text-text-muted">
                        {{
                            $t(
                                'We will send you a link to confirm this address.',
                            )
                        }}
                    </p>
                </div>

                <fieldset v-if="props.legalTexts.length > 0" class="grid gap-3">
                    <legend class="sr-only">{{ $t('Agreements') }}</legend>
                    <div
                        v-for="text in props.legalTexts"
                        :key="text.id"
                        class="flex items-start gap-2"
                    >
                        <Checkbox
                            :id="`consent-${text.id}`"
                            :name="`consents[${text.id}]`"
                            aria-required="true"
                            :aria-invalid="
                                errors[`consents.${text.id}`]
                                    ? 'true'
                                    : undefined
                            "
                            :aria-describedby="
                                errors[`consents.${text.id}`]
                                    ? `consent-${text.id}-error`
                                    : undefined
                            "
                            class="mt-0.5"
                        />
                        <div class="grid gap-1">
                            <Label :for="`consent-${text.id}`">{{
                                $t('I agree to :name', { name: text.name })
                            }}</Label>
                            <TextLink
                                :href="text.url"
                                target="_blank"
                                class="text-sm"
                                >{{
                                    $t('Read :name', { name: text.name })
                                }}</TextLink
                            >
                            <div :id="`consent-${text.id}-error`">
                                <InputError
                                    :message="errors[`consents.${text.id}`]"
                                />
                            </div>
                        </div>
                    </div>
                </fieldset>

                <Button type="submit" class="w-full" :disabled="processing">
                    {{ $t('Create account') }}
                </Button>
            </div>

            <p class="text-center text-sm text-text-muted">
                {{ $t('Already have an account?') }}
                <TextLink :href="login()">{{ $t('Log in') }}</TextLink>
                {{
                    $t(
                        '— you can connect :provider from your settings afterwards.',
                        { provider: props.providerLabel },
                    )
                }}
            </p>
        </Form>
    </div>
</template>
