<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { useConfirm } from '@/composables/useConfirm';
import { index as subjectRequests } from '@/routes/admin/subject-requests';
import { send as sendPasswordReset } from '@/routes/admin/users/password-reset';
import {
    mark as markVerified,
    resend as resendVerification,
} from '@/routes/admin/users/verification';

/**
 * #800: the support operations on an account that are not a form: the
 * confirmation link, marking the address verified, a password-reset link, and
 * the ways on to the existing merge and subject-request flows. Each button is
 * shown only when its Action would not be refused, and asks first.
 */
const props = defineProps<{
    user: Konventix.Identity.Data.UserEditData;
    abilities: Konventix.Identity.Data.UserAccountAbilitiesData;
    canMerge: boolean;
}>();

const ask = useConfirm();

async function confirmThen(
    options: Parameters<typeof ask>[0],
    act: () => void,
): Promise<void> {
    if (await ask(options)) {
        act();
    }
}

const resend = () =>
    confirmThen(
        {
            title: trans('Send the confirmation link again?'),
            body: trans('A new confirmation link goes to :email.', {
                email: props.user.email,
            }),
            confirmLabel: trans('Send link'),
        },
        () =>
            router.post(
                resendVerification(props.user.id).url,
                {},
                { preserveScroll: true },
            ),
    );

const mark = () =>
    confirmThen(
        {
            title: trans('Mark the address as verified?'),
            body: trans(
                ':email counts as confirmed from now on, without the person following the link. Do this only when they confirmed it another way.',
                { email: props.user.email },
            ),
            confirmLabel: trans('Mark as verified'),
        },
        () =>
            router.post(
                markVerified(props.user.id).url,
                {},
                { preserveScroll: true },
            ),
    );

const reset = () =>
    confirmThen(
        {
            title: trans('Send a password-reset link?'),
            body: trans(
                'A link to choose a new password goes to :email. The current password keeps working until they use it.',
                { email: props.user.email },
            ),
            confirmLabel: trans('Send link'),
        },
        () =>
            router.post(
                sendPasswordReset(props.user.id).url,
                {},
                { preserveScroll: true },
            ),
    );
</script>

<template>
    <Card data-test="account-actions">
        <CardHeader>
            <CardTitle>{{ $t('Support actions') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-3 text-sm">
            <div class="flex flex-wrap gap-2">
                <Button
                    v-if="abilities.resendVerification && !user.verified"
                    type="button"
                    variant="outline"
                    data-test="resend-verification"
                    @click="resend"
                >
                    {{ $t('Resend confirmation link') }}
                </Button>
                <Button
                    v-if="abilities.markVerified && !user.verified"
                    type="button"
                    variant="outline"
                    data-test="mark-verified"
                    @click="mark"
                >
                    {{ $t('Mark address as verified') }}
                </Button>
                <Button
                    v-if="abilities.sendPasswordReset"
                    type="button"
                    variant="outline"
                    data-test="send-password-reset"
                    @click="reset"
                >
                    {{ $t('Send password-reset link') }}
                </Button>
            </div>
            <ul class="flex flex-col gap-1 text-text-muted">
                <li v-if="canMerge">
                    {{
                        $t(
                            'To combine this person with a second account, use "Merge accounts" on this page.',
                        )
                    }}
                </li>
                <li>
                    <Link :href="subjectRequests().url" class="underline">
                        {{
                            $t(
                                'Data subject requests (export, erasure) are handled under Compliance.',
                            )
                        }}
                    </Link>
                </li>
            </ul>
        </CardContent>
    </Card>
</template>
