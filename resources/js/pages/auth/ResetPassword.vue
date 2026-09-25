<script setup lang="ts">
import { Form, Head } from '@inertiajs/vue3';
import { ref } from 'vue';
import InputError from '@/components/InputError.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { focusFirstInvalid, useFormField } from '@/composables/useFormField';
import { update } from '@/routes/password';

defineOptions({
    layout: {
        title: 'Reset password',
        description: 'Please enter your new password below',
    },
});

const props = defineProps<{
    token: string;
    email: string;
    passwordRules: string;
}>();

const inputEmail = ref(props.email);

const fields = {
    email: useFormField('email'),
    password: useFormField('password'),
    password_confirmation: useFormField('password_confirmation'),
};
</script>

<template>
    <Head :title="$t('Reset password')" />

    <Form
        v-bind="update.form()"
        :transform="(data) => ({ ...data, token, email })"
        :reset-on-success="['password', 'password_confirmation']"
        v-slot="{ errors, processing }"
        novalidate
        @error="focusFirstInvalid()"
    >
        <div class="grid gap-6">
            <div class="grid gap-2">
                <Label :for="fields.email.id">{{ $t('Email address') }}</Label>
                <Input
                    v-bind="fields.email.inputAttrs(errors.email)"
                    type="email"
                    name="email"
                    autocomplete="email"
                    v-model="inputEmail"
                    class="mt-1 block w-full"
                    readonly
                />
                <InputError
                    :id="fields.email.errorId"
                    :message="errors.email"
                    class="mt-2"
                />
            </div>

            <div class="grid gap-2">
                <Label :for="fields.password.id">{{ $t('Password') }}</Label>
                <PasswordInput
                    v-bind="fields.password.inputAttrs(errors.password)"
                    name="password"
                    autocomplete="new-password"
                    class="mt-1 block w-full"
                    autofocus
                    :placeholder="$t('Password')"
                    :passwordrules="passwordRules"
                />
                <InputError
                    :id="fields.password.errorId"
                    :message="errors.password"
                />
            </div>

            <div class="grid gap-2">
                <Label :for="fields.password_confirmation.id">{{
                    $t('Confirm password')
                }}</Label>
                <PasswordInput
                    v-bind="
                        fields.password_confirmation.inputAttrs(
                            errors.password_confirmation,
                        )
                    "
                    name="password_confirmation"
                    autocomplete="new-password"
                    class="mt-1 block w-full"
                    :placeholder="$t('Confirm password')"
                    :passwordrules="passwordRules"
                />
                <InputError
                    :id="fields.password_confirmation.errorId"
                    :message="errors.password_confirmation"
                />
            </div>

            <Button
                type="submit"
                class="mt-4 w-full"
                :disabled="processing"
                data-test="reset-password-button"
            >
                <Spinner v-if="processing" />
                {{ $t('Reset password') }}
            </Button>
        </div>
    </Form>
</template>
