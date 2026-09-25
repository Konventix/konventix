<script setup lang="ts">
import { Form, Head } from '@inertiajs/vue3';
import { ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { focusFirstInvalid, useFormField } from '@/composables/useFormField';
import twoFactor from '@/routes/two-factor';

defineOptions({
    layout: {
        title: 'Two-factor authentication',
        description: 'Confirm access to your account',
    },
});

const usingRecoveryCode = ref(false);

const fields = {
    code: useFormField('code'),
    recovery_code: useFormField('recovery_code'),
};

function toggleRecoveryCode(): void {
    usingRecoveryCode.value = !usingRecoveryCode.value;
}
</script>

<template>
    <Head :title="$t('Two-factor authentication')" />

    <Form
        v-bind="twoFactor.login.store.form()"
        v-slot="{ errors, processing }"
        class="flex flex-col gap-6"
        novalidate
        @error="focusFirstInvalid()"
    >
        <div v-if="!usingRecoveryCode" class="grid gap-2">
            <Label :for="fields.code.id">{{ $t('Authentication code') }}</Label>
            <p class="text-sm text-muted-foreground">
                {{ $t('Enter the code from your authenticator app.') }}
            </p>
            <Input
                v-bind="fields.code.inputAttrs(errors.code)"
                name="code"
                inputmode="numeric"
                autocomplete="one-time-code"
                autofocus
                :placeholder="$t('Code')"
            />
            <InputError :id="fields.code.errorId" :message="errors.code" />
        </div>

        <div v-else class="grid gap-2">
            <Label :for="fields.recovery_code.id">{{
                $t('Recovery code')
            }}</Label>
            <Input
                v-bind="fields.recovery_code.inputAttrs(errors.recovery_code)"
                name="recovery_code"
                autofocus
                autocomplete="one-time-code"
                :placeholder="$t('Recovery code')"
            />
            <InputError
                :id="fields.recovery_code.errorId"
                :message="errors.recovery_code"
            />
        </div>

        <Button type="submit" class="w-full" :disabled="processing">
            <Spinner v-if="processing" />
            {{ $t('Continue') }}
        </Button>

        <button
            type="button"
            class="text-sm text-muted-foreground underline-offset-4 hover:text-foreground hover:underline"
            @click="toggleRecoveryCode"
        >
            {{
                usingRecoveryCode
                    ? $t('Use an authentication code instead')
                    : $t('Use a recovery code instead')
            }}
        </button>
    </Form>
</template>
