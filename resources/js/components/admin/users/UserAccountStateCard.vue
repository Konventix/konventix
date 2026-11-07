<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { Lock, LockOpen } from '@lucide/vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    edit as editUser,
    lock as lockUser,
    unlock as unlockUser,
} from '@/routes/admin/users';

/** Lock and unlock (a lock takes effect at the next login attempt). */
const props = defineProps<{
    user: Konventix.Identity.Data.UserEditData;
}>();

const lockForm = useForm({ reason: '' });

function submitLock(): void {
    lockForm.post(lockUser(props.user.id).url, {
        preserveScroll: true,
        onSuccess: () => lockForm.reset(),
    });
}

function submitUnlock(): void {
    lockForm.post(unlockUser(props.user.id).url, { preserveScroll: true });
}
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Account state') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-4">
            <template v-if="props.user.state === 'merged'">
                <p class="text-sm text-text-muted">
                    {{
                        $t(
                            'This account was merged into another one — signing in with it no longer works.',
                        )
                    }}
                </p>
                <Button
                    v-if="props.user.mergedInto"
                    as-child
                    variant="outline"
                    class="self-start"
                >
                    <a :href="editUser(props.user.mergedInto.id).url">
                        {{
                            $t('Go to :email', {
                                email: props.user.mergedInto.email,
                            })
                        }}
                    </a>
                </Button>
            </template>
            <template v-else-if="props.user.state !== 'locked'">
                <p class="text-sm text-text-muted">
                    {{
                        $t(
                            'Locking refuses the next login attempt. Existing sessions are not revoked here.',
                        )
                    }}
                </p>
                <form class="flex flex-col gap-3" @submit.prevent="submitLock">
                    <div class="grid gap-2">
                        <Label for="lock-reason">{{ $t('Reason') }}</Label>
                        <Input
                            id="lock-reason"
                            v-model="lockForm.reason"
                            :placeholder="
                                $t('Why this account is being locked')
                            "
                        />
                        <InputError :message="lockForm.errors.reason" />
                    </div>
                    <Button
                        type="submit"
                        variant="destructive"
                        class="self-start"
                        :disabled="lockForm.processing"
                    >
                        <Lock class="size-4" />
                        {{ $t('Lock account') }}
                    </Button>
                </form>
            </template>
            <template v-else>
                <p class="text-sm text-text-muted">
                    {{ $t('This account is locked — logins are refused.') }}
                </p>
                <Button
                    variant="outline"
                    class="self-start"
                    :disabled="lockForm.processing"
                    @click="submitUnlock"
                >
                    <LockOpen class="size-4" />
                    {{ $t('Unlock account') }}
                </Button>
            </template>
        </CardContent>
    </Card>
</template>
