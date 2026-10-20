<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { Button } from '@/components/ui/button';
import { useConfirm } from '@/composables/useConfirm';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import {
    test as testOperatorMailbox,
    update as updateOperatorMailbox,
} from '@/routes/admin/mail-settings/operator';
import { destroy as removeOperatorPassword } from '@/routes/admin/mail-settings/operator/password';
import BounceMailboxCard from '../../../components/mail-settings/BounceMailboxCard.vue';
import { blankFields, bounceErrors } from '../../../lib/bounceMailbox';
import type { BounceMailboxFields } from '../../../lib/bounceMailbox';

/**
 * The operator's bounce mailbox (#562 §8.3): applies to every brand on the
 * default transport. A blank field leaves the environment's value; the
 * password is never shown — "Entfernen" drops the console's, after which the
 * environment's applies again.
 */
const props = defineProps<{
    mailbox: Konventix.Messaging.Data.OperatorBounceMailboxData;
    fromAddress: string;
    allowUnencrypted: boolean;
}>();

const form = useForm({
    bounce: {
        address: props.mailbox.address,
        verp: props.mailbox.verp,
        imapHost: props.mailbox.imapHost,
        imapPort: props.mailbox.imapPort,
        imapEncryption: props.mailbox.imapEncryption,
        imapUsername: props.mailbox.imapUsername,
        imapPassword: null,
        imapFolder: props.mailbox.imapFolder,
    } as BounceMailboxFields,
});

useUnsavedChanges(() => form.isDirty);

function submit(): void {
    form.transform((data) => ({ ...blankFields(data.bounce) })).put(
        updateOperatorMailbox().url,
        {
            preserveScroll: true,
            onSuccess: () => {
                // The page props now hold the saved values: they become the
                // form's baseline (a reset would revert to the mount-time ones).
                form.bounce.imapPassword = null;
                form.defaults();
            },
        },
    );
}

const ask = useConfirm();

async function removePassword(): Promise<void> {
    if (
        !(await ask({
            title: trans('Remove the stored password?'),
            body: trans(
                'Afterwards the password from the environment applies again.',
            ),
            confirmLabel: trans('Remove'),
        }))
    ) {
        return;
    }

    router.delete(removeOperatorPassword().url, { preserveScroll: true });
}
</script>

<template>
    <Head :title="$t('Bounce mailbox')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Bounce mailbox')"
            :description="
                $t(
                    'Applies to every brand that sends through the default transport. Values from the environment apply until you enter something here.',
                )
            "
        />

        <form class="flex flex-col gap-6" novalidate @submit.prevent="submit">
            <BounceMailboxCard
                v-model="form.bounce"
                mode="operator"
                :has-password="
                    mailbox.hasDatabasePassword ||
                    mailbox.sources.imapPassword === 'environment'
                "
                :from-address="fromAddress"
                :test-url="testOperatorMailbox().url"
                :errors="
                    bounceErrors(
                        form.errors as Record<string, string | undefined>,
                        '',
                    )
                "
                :sources="mailbox.sources"
                :defaults="mailbox.defaults"
                :allow-unencrypted="allowUnencrypted"
            />

            <div
                v-if="mailbox.hasDatabasePassword"
                class="flex flex-wrap items-center gap-3 text-sm"
            >
                <Button type="button" variant="outline" @click="removePassword">
                    {{ $t('Remove') }}
                </Button>
                <span class="text-text-muted">
                    {{
                        $t(
                            'Afterwards the password from the environment applies again.',
                        )
                    }}
                </span>
            </div>

            <div class="flex items-center gap-3">
                <Button type="submit" :disabled="form.processing">
                    {{ $t('Save bounce mailbox') }}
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
    </div>
</template>
