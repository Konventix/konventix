<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import type { InertiaForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { update as updateUser } from '@/routes/admin/users';

/** The account's profile fields; the page owns the form for its dirty guard. */
const props = defineProps<{
    form: InertiaForm<{
        name: string;
        email: string;
        locale: string;
        timezone: string;
        markVerified: boolean;
    }>;
    user: Konventix.Identity.Data.UserEditData;
}>();

const form = props.form;

const emailChanged = computed(() => form.email !== props.user.email);

const page = usePage();

function submit(): void {
    form.put(updateUser(props.user.id).url, {
        preserveScroll: true,
        onSuccess: () => form.reset('markVerified'),
    });
}
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Profile') }}</CardTitle>
        </CardHeader>
        <CardContent>
            <form class="flex flex-col gap-4" @submit.prevent="submit">
                <div class="grid gap-2">
                    <Label for="user-name">{{ $t('Name') }}</Label>
                    <Input id="user-name" v-model="form.name" />
                    <InputError :message="form.errors.name" />
                </div>
                <div v-if="user.username" class="grid gap-2">
                    <Label for="user-username">{{ $t('Username') }}</Label>
                    <!-- Read-only: the account owner picks it (ADR-0065). -->
                    <Input
                        id="user-username"
                        :model-value="`@${user.username}`"
                        readonly
                    />
                </div>
                <div class="grid gap-2">
                    <Label for="user-email">{{ $t('Email') }}</Label>
                    <Input id="user-email" v-model="form.email" type="email" />
                    <p class="text-xs text-text-muted">
                        {{
                            $t(
                                'Changing the address sends a confirmation link to the new address. Tick the box below if the person has already confirmed it.',
                            )
                        }}
                    </p>
                    <div v-if="emailChanged" class="flex items-center gap-2">
                        <Checkbox
                            id="user-mark-verified"
                            :model-value="form.markVerified"
                            @update:model-value="
                                (value: boolean | 'indeterminate') =>
                                    (form.markVerified = value === true)
                            "
                        />
                        <Label for="user-mark-verified" class="font-normal">{{
                            $t('Mark the new address as confirmed')
                        }}</Label>
                    </div>
                    <InputError :message="form.errors.email" />
                </div>
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div class="grid gap-2">
                        <Label for="user-locale">{{ $t('Language') }}</Label>
                        <NativeSelect id="user-locale" v-model="form.locale">
                            <option value="">
                                {{ $t('Default (follows the brand)') }}
                            </option>
                            <option
                                v-for="option in page.props.locales"
                                :key="option.code"
                                :value="option.code"
                            >
                                {{ option.name }}
                            </option>
                        </NativeSelect>
                        <InputError :message="form.errors.locale" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="user-timezone">{{ $t('Timezone') }}</Label>
                        <Input
                            id="user-timezone"
                            v-model="form.timezone"
                            :placeholder="'Europe/Berlin'"
                            aria-describedby="user-timezone-hint user-timezone-error"
                        />
                        <p
                            id="user-timezone-hint"
                            class="text-xs text-text-muted"
                        >
                            {{
                                $t(
                                    "Leave empty to show this account every timestamp on its own browser's clock.",
                                )
                            }}
                        </p>
                        <InputError
                            id="user-timezone-error"
                            :message="form.errors.timezone"
                        />
                    </div>
                </div>
                <div class="flex items-center gap-3">
                    <Button type="submit" :disabled="form.processing">
                        {{ $t('Save account') }}
                    </Button>
                    <span
                        v-if="form.isDirty"
                        role="status"
                        class="text-sm text-warning"
                    >
                        {{ $t('Unsaved changes') }}
                    </span>
                </div>
            </form>
        </CardContent>
    </Card>
</template>
