<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { MailX } from '@lucide/vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatDateTime } from '@/lib/datetime';
import {
    bounceReasons,
    undeliverableReasonLabel,
} from '@/lib/undeliverableReason';
import { clearUndeliverable, markUndeliverable } from '@/routes/admin/users';

/**
 * The address-delivery state of one account (#529): whether mail to the
 * address on file is known not to arrive, and the two operator actions —
 * mark it (a reason is required, it lands in the audit trail) and clear the
 * mark. The buttons need `ManageUsers` (`canManage`); without it the card only
 * reports the state, and `Edit.vue` hides it when there is nothing to report.
 */
const props = defineProps<{
    userId: string;
    undeliverableAt: string | null;
    undeliverableReason: string | null;
    canManage: boolean;
}>();

const markForm = useForm({ reason: '' });
const clearForm = useForm({});

function submitMark(): void {
    markForm.post(markUndeliverable(props.userId).url, {
        preserveScroll: true,
        onSuccess: () => markForm.reset(),
    });
}

function submitClear(): void {
    clearForm.delete(clearUndeliverable(props.userId).url, {
        preserveScroll: true,
    });
}
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Email delivery') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-4">
            <template v-if="undeliverableAt">
                <p class="text-sm text-text-muted">
                    {{
                        $t('Email undeliverable since :date (:reason)', {
                            date: formatDateTime(undeliverableAt),
                            reason: undeliverableReasonLabel(
                                undeliverableReason,
                            ),
                        })
                    }}
                </p>
                <p class="text-sm text-text-muted">
                    {{
                        $t(
                            'The person is asked for a new address at their next sign-in. Changing the address in the profile clears the mark.',
                        )
                    }}
                </p>
                <p
                    v-if="
                        undeliverableReason !== null &&
                        bounceReasons.includes(undeliverableReason)
                    "
                    class="text-sm text-text-muted"
                >
                    {{
                        $t(
                            'The address is still on the suppression list, so mail to it stays refused. Lift the suppression on the suppression list instead; that clears this mark too.',
                        )
                    }}
                </p>
                <Button
                    v-if="canManage"
                    variant="outline"
                    class="self-start"
                    :disabled="clearForm.processing"
                    @click="submitClear"
                >
                    {{ $t('Clear the mark') }}
                </Button>
            </template>
            <template v-else-if="canManage">
                <p class="text-sm text-text-muted">
                    {{
                        $t(
                            'Marking un-verifies the address and asks the person for a new one at their next sign-in. Nothing is mailed to the old address.',
                        )
                    }}
                </p>
                <form class="flex flex-col gap-3" @submit.prevent="submitMark">
                    <div class="grid gap-2">
                        <Label for="undeliverable-reason">{{
                            $t('Reason')
                        }}</Label>
                        <Input
                            id="undeliverable-reason"
                            v-model="markForm.reason"
                            :placeholder="
                                $t('Why this address is being marked')
                            "
                        />
                        <InputError :message="markForm.errors.reason" />
                    </div>
                    <Button
                        type="submit"
                        variant="destructive"
                        class="self-start"
                        :disabled="markForm.processing"
                    >
                        <MailX class="size-4" />
                        {{ $t('Mark as undeliverable') }}
                    </Button>
                </form>
            </template>
        </CardContent>
    </Card>
</template>
