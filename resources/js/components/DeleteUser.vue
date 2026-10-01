<script setup lang="ts">
import { Form } from '@inertiajs/vue3';
import { useTemplateRef } from 'vue';
import ProfileController from '@/actions/Konventix/Identity/Http/Controllers/ProfileController';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { focusFirstInvalid, useFormField } from '@/composables/useFormField';

const deleteForm = useTemplateRef('deleteForm');

/**
 * Scoped: the dialog opens on the profile page, whose own fields could one
 * day include a `password`. A failed submit looks for the first refused
 * field inside the dialog's own form only — the dialog traps focus, and a
 * document-wide lookup could pick a field behind it (#180). Through
 * `focusFirstInvalid()` rather than a direct `focus()`, so focus moves after
 * the error has rendered and the field is read out with it.
 */
const passwordField = useFormField('password', { scope: 'delete-account' });
</script>

<template>
    <div class="space-y-6">
        <Heading
            variant="small"
            :title="$t('Delete account')"
            :description="$t('Delete your account and all of its resources')"
        />
        <div
            class="space-y-4 rounded-surfaces-panel edge-surfaces border-danger/20 bg-danger-surface p-4"
        >
            <div class="relative space-y-0.5 text-danger">
                <p class="font-medium">{{ $t('Warning') }}</p>
                <p class="text-sm">
                    {{
                        $t(
                            'Please proceed with caution, this cannot be undone.',
                        )
                    }}
                </p>
            </div>
            <Dialog>
                <DialogTrigger as-child>
                    <Button
                        variant="destructive"
                        data-test="delete-user-button"
                        >{{ $t('Delete account') }}</Button
                    >
                </DialogTrigger>
                <DialogContent>
                    <Form
                        v-bind="ProfileController.destroy.form()"
                        reset-on-success
                        ref="deleteForm"
                        @error="focusFirstInvalid(deleteForm?.$el ?? null)"
                        :options="{
                            preserveScroll: true,
                        }"
                        class="space-y-6"
                        v-slot="{ errors, processing, reset, clearErrors }"
                        novalidate
                    >
                        <DialogHeader class="space-y-3">
                            <DialogTitle>{{
                                $t(
                                    'Are you sure you want to delete your account?',
                                )
                            }}</DialogTitle>
                            <DialogDescription>
                                {{
                                    $t(
                                        'Once your account is deleted, all of its resources and data will also be permanently deleted. Please enter your password to confirm you would like to permanently delete your account.',
                                    )
                                }}
                            </DialogDescription>
                        </DialogHeader>

                        <div class="grid gap-2">
                            <Label :for="passwordField.id" class="sr-only">{{
                                $t('Password')
                            }}</Label>
                            <PasswordInput
                                v-bind="
                                    passwordField.inputAttrs(errors.password)
                                "
                                name="password"
                                :placeholder="$t('Password')"
                            />
                            <InputError
                                :id="passwordField.errorId"
                                :message="errors.password"
                            />
                        </div>

                        <DialogFooter class="gap-2">
                            <DialogClose as-child>
                                <Button
                                    variant="secondary"
                                    @click="
                                        () => {
                                            clearErrors();
                                            reset();
                                        }
                                    "
                                >
                                    {{ $t('Cancel') }}
                                </Button>
                            </DialogClose>

                            <Button
                                type="submit"
                                variant="destructive"
                                :disabled="processing"
                                data-test="confirm-delete-user-button"
                            >
                                {{ $t('Delete account') }}
                            </Button>
                        </DialogFooter>
                    </Form>
                </DialogContent>
            </Dialog>
        </div>
    </div>
</template>
