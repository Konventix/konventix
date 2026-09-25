<script setup lang="ts">
import { Form, Head } from '@inertiajs/vue3';
import InputError from '@/components/InputError.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import TextLink from '@/components/TextLink.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { login } from '@/routes';
import register from '@/routes/register';

/**
 * `legalTexts` is every policy version the brand requires agreement to (#350).
 * One checkbox each, never one for all of them — consent under Art. 7(2) GDPR
 * has to be specific. An unticked box posts nothing, which is exactly what the
 * server's `accepted` rule refuses; its message names the text.
 *
 * The label and the link are two elements on purpose: a link inside a `<label>`
 * toggles the box on click. Each box carries `aria-required="true"`, which
 * `ui/checkbox` hands through to its button (#361). The `required` prop stays
 * off: it would also put a native `required` on the hidden input, which blocks
 * the submit with a browser bubble instead of the server's message.
 */
const props = defineProps<{
    legalTexts: Konventix.Platform.Data.SignupLegalTextData[];
}>();

defineOptions({
    layout: {
        title: 'Create an account',
        description: 'Enter your details below to create your account',
    },
});
</script>

<template>
    <Head :title="$t('Create an account')" />

    <Form
        v-bind="register.store.form()"
        :reset-on-success="['password', 'password_confirmation']"
        v-slot="{ errors, processing }"
        class="flex flex-col gap-6"
    >
        <div class="grid gap-6">
            <div class="grid gap-2">
                <Label for="name">{{ $t('Name') }}</Label>
                <Input
                    id="name"
                    type="text"
                    name="name"
                    required
                    autofocus
                    :tabindex="1"
                    autocomplete="name"
                    :placeholder="$t('Full name')"
                />
                <InputError :message="errors.name" />
            </div>

            <div class="grid gap-2">
                <Label for="username">{{ $t('Username') }}</Label>
                <Input
                    id="username"
                    type="text"
                    name="username"
                    required
                    :tabindex="2"
                    autocomplete="username"
                    :placeholder="'ada-lovelace'"
                />
                <p class="text-sm text-text-muted">
                    {{
                        $t(
                            'Your public handle: lowercase letters, numbers and hyphens only, starting and ending with a letter or number.',
                        )
                    }}
                </p>
                <InputError :message="errors.username" />
            </div>

            <div class="grid gap-2">
                <Label for="email">{{ $t('Email address') }}</Label>
                <Input
                    id="email"
                    type="email"
                    name="email"
                    required
                    :tabindex="3"
                    autocomplete="email"
                    :placeholder="'email@example.com'"
                />
                <InputError :message="errors.email" />
            </div>

            <div class="grid gap-2">
                <Label for="password">{{ $t('Password') }}</Label>
                <PasswordInput
                    id="password"
                    name="password"
                    required
                    :tabindex="4"
                    autocomplete="new-password"
                    :placeholder="$t('Password')"
                />
                <InputError :message="errors.password" />
            </div>

            <div class="grid gap-2">
                <Label for="password_confirmation">{{
                    $t('Confirm password')
                }}</Label>
                <PasswordInput
                    id="password_confirmation"
                    name="password_confirmation"
                    required
                    :tabindex="5"
                    autocomplete="new-password"
                    :placeholder="$t('Confirm password')"
                />
                <InputError :message="errors.password_confirmation" />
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
                            errors[`consents.${text.id}`] ? 'true' : undefined
                        "
                        :aria-describedby="
                            errors[`consents.${text.id}`]
                                ? `consent-${text.id}-error`
                                : undefined
                        "
                        :tabindex="6"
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
                            :tabindex="6"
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

            <Button
                type="submit"
                class="mt-2 w-full"
                :tabindex="7"
                :disabled="processing"
                data-test="register-user-button"
            >
                <Spinner v-if="processing" />
                {{ $t('Create account') }}
            </Button>
        </div>

        <div class="space-x-1 text-center text-sm text-muted-foreground">
            <span>{{ $t('Already have an account?') }}</span>
            <TextLink :href="login()" :tabindex="8">{{
                $t('Log in')
            }}</TextLink>
        </div>
    </Form>
</template>
