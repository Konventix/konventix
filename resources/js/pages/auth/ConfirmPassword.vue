<script setup lang="ts">
import { Form, Head } from '@inertiajs/vue3';
import InputError from '@/components/InputError.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { focusFirstInvalid, useFormField } from '@/composables/useFormField';
import password from '@/routes/password';

defineOptions({
    layout: {
        title: 'Confirm your password',
        description:
            'This is a secure area of the application. Please confirm your password before continuing.',
    },
});

const fields = {
    password: useFormField('password'),
};
</script>

<template>
    <Head :title="$t('Confirm password')" />

    <Form
        v-bind="password.confirm.store.form()"
        reset-on-success
        v-slot="{ errors, processing }"
        class="flex flex-col gap-6"
        novalidate
        @error="focusFirstInvalid()"
    >
        <div class="grid gap-2">
            <Label :for="fields.password.id">{{ $t('Password') }}</Label>
            <PasswordInput
                v-bind="fields.password.inputAttrs(errors.password)"
                name="password"
                required
                autofocus
                autocomplete="current-password"
                :placeholder="$t('Password')"
            />
            <InputError
                :id="fields.password.errorId"
                :message="errors.password"
            />
        </div>

        <Button type="submit" class="w-full" :disabled="processing">
            <Spinner v-if="processing" />
            {{ $t('Confirm') }}
        </Button>
    </Form>
</template>
