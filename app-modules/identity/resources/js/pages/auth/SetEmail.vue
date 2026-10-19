<script setup lang="ts">
import { Form, Head } from '@inertiajs/vue3';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { focusFirstInvalid, useFormField } from '@/composables/useFormField';
import { logout } from '@/routes';
import { store } from '@/routes/account-email';

/**
 * What Fortify's verification notice becomes for an account that must change
 * its address, in two variants (`IdentityServiceProvider::verifyEmailView`).
 * `placeholder` (#293): the accounts carried over from Eventula that only
 * ever signed in through Steam — there is no address to verify, so there is no
 * "resend", only the form that makes a verification mail possible at all.
 * `undeliverable` (#529): the address on file stopped receiving mail; it is
 * shown masked, and a password account is told its sign-in changes with it.
 * Once the address is saved the ordinary notice takes over on the same route.
 *
 * A single-field form: the unsaved-changes guard (ADR-0038) is for edit forms
 * with something to lose; leaving this page loses nothing.
 *
 * The layout title and description are hoisted and static, so they fit both
 * variants; what differs sits in the intro block below.
 */
defineProps<{
    status?: string;
    variant: 'placeholder' | 'undeliverable';
    /** The address on file, masked; only for `undeliverable`. */
    maskedEmail: string | null;
    /** Whether the address is also the account's sign-in. */
    hasPassword: boolean;
}>();

defineOptions({
    layout: {
        title: 'Set your email address',
        description:
            'We need an address that reaches you, so you get tickets and invoices and can recover your account.',
    },
});

const fields = {
    email: useFormField('email', { hint: true }),
};
</script>

<template>
    <Head :title="$t('Set your email address')" />

    <div
        v-if="status === 'verification-link-sent'"
        class="mb-4 text-center text-sm font-medium text-success"
        role="status"
    >
        {{ $t('We have sent a confirmation link to the address you entered.') }}
    </div>

    <div
        class="mb-4 flex flex-col gap-2 text-center text-sm text-text-muted"
        data-test="set-email-intro"
    >
        <template v-if="variant === 'undeliverable'">
            <p>
                {{
                    $t('Emails to :address no longer arrive.', {
                        address: maskedEmail ?? '',
                    })
                }}
            </p>
            <p v-if="hasPassword">
                {{ $t('You will sign in with the new address afterwards.') }}
            </p>
        </template>
        <p v-else>
            {{
                $t(
                    'Your account was carried over without an email address. We need one to reach you and so you can recover your account.',
                )
            }}
        </p>
    </div>

    <div class="flex flex-col gap-6">
        <Form
            v-bind="store.form()"
            v-slot="{ errors, processing }"
            class="flex flex-col gap-6"
            novalidate
            @error="focusFirstInvalid()"
        >
            <div class="grid gap-2">
                <Label :for="fields.email.id">{{ $t('Email address') }}</Label>
                <Input
                    v-bind="fields.email.inputAttrs(errors.email)"
                    name="email"
                    type="email"
                    required
                    autofocus
                    autocomplete="email"
                />
                <InputError
                    :id="fields.email.errorId"
                    :message="errors.email"
                />
                <p :id="fields.email.hintId" class="text-xs text-text-muted">
                    {{
                        $t(
                            'We will send you a link to confirm this address. Until it is confirmed, orders and settings stay locked.',
                        )
                    }}
                </p>
            </div>

            <Button type="submit" :disabled="processing" class="w-full">
                <Spinner v-if="processing" />
                {{ $t('Save and send confirmation link') }}
            </Button>
        </Form>

        <Form v-bind="logout.form()" class="flex flex-col items-center">
            <Button
                type="submit"
                variant="secondary"
                class="w-full"
                data-test="logout-button"
            >
                {{ $t('Log out') }}
            </Button>
        </Form>
    </div>
</template>
