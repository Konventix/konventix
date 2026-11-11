<script setup lang="ts">
import { Form, Head } from '@inertiajs/vue3';
import InputError from '@/components/InputError.vue';
import TextLink from '@/components/TextLink.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { focusFirstInvalid, useFormField } from '@/composables/useFormField';
import { login } from '@/routes';
import { store } from '@/routes/social/complete';
import BotGuardFields from '../../components/BotGuardFields.vue';

/**
 * What the provider could not tell us. Steam asserts no email address at all
 * and Discord's only pre-fills the field (#533), so an account created this
 * way still needs one before it can be verified, recovered, or written to.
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
 * stays off for the native-bubble reason explained there (#361); the form is
 * `novalidate` for the same reason (#229), and every field is tied to its error
 * through `useFormField` (#180).
 */
const props = defineProps<{
    provider: string;
    providerLabel: string;
    suggestedName: string | null;
    suggestedEmail: string | null;
    legalTexts: Konventix.Platform.Data.SignupLegalTextData[];
    botGuard: Konventix.Identity.Data.BotGuardData | null;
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

const fields = {
    name: useFormField('name'),
    username: useFormField('username', { hint: true }),
    email: useFormField('email', { hint: true }),
};

const consentField = (id: string) => useFormField(`consents.${id}`);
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
            novalidate
            @error="focusFirstInvalid()"
        >
            <div class="grid gap-6">
                <div class="grid gap-2">
                    <Label :for="fields.name.id">{{
                        $t('Display name')
                    }}</Label>
                    <Input
                        v-bind="fields.name.inputAttrs(errors.name)"
                        name="name"
                        type="text"
                        required
                        autofocus
                        autocomplete="name"
                        :default-value="props.suggestedName ?? ''"
                    />
                    <InputError
                        :id="fields.name.errorId"
                        :message="errors.name"
                    />
                </div>
                <div class="grid gap-2">
                    <Label :for="fields.username.id">{{
                        $t('Username')
                    }}</Label>
                    <Input
                        v-bind="fields.username.inputAttrs(errors.username)"
                        name="username"
                        type="text"
                        required
                        autocomplete="username"
                        :placeholder="'ada-lovelace'"
                    />
                    <InputError
                        :id="fields.username.errorId"
                        :message="errors.username"
                    />
                    <p
                        :id="fields.username.hintId"
                        class="text-xs text-text-muted"
                    >
                        {{
                            $t(
                                'Your public handle: letters, numbers, hyphens, underscores and dots, starting and ending with a letter or number.',
                            )
                        }}
                    </p>
                </div>

                <div class="grid gap-2">
                    <Label :for="fields.email.id">{{
                        $t('Email address')
                    }}</Label>
                    <Input
                        v-bind="fields.email.inputAttrs(errors.email)"
                        name="email"
                        type="email"
                        required
                        autocomplete="email"
                        :default-value="props.suggestedEmail ?? ''"
                    />
                    <InputError
                        :id="fields.email.errorId"
                        :message="errors.email"
                    />
                    <p
                        :id="fields.email.hintId"
                        class="text-xs text-text-muted"
                    >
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
                            v-bind="
                                consentField(text.id).inputAttrs(
                                    errors[`consents.${text.id}`],
                                )
                            "
                            :name="`consents[${text.id}]`"
                            aria-required="true"
                            class="mt-0.5"
                        />
                        <div class="grid gap-1">
                            <Label :for="consentField(text.id).id">{{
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
                            <InputError
                                :id="consentField(text.id).errorId"
                                :message="errors[`consents.${text.id}`]"
                            />
                        </div>
                    </div>
                </fieldset>

                <BotGuardFields
                    :guard="props.botGuard"
                    :error="errors.signup_guard"
                />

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
