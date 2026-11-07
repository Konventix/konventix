<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { RefreshCw } from '@lucide/vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    acceptConsentWithdrawal as acceptConsentWithdrawalRequest,
    redispatch as redispatchRequest,
    refuse as refuseRequest,
} from '@/routes/admin/subject-requests';

/** What an operator who may handle a request can do with it. */
const props = defineProps<{
    requestId: string;
    type: Konventix.Compliance.Enums.DataSubjectRequestType;
    state: Konventix.Compliance.Enums.DataSubjectRequestState;
}>();

const refusal = useForm({ reasonCode: '' });

function redispatch(): void {
    router.post(
        redispatchRequest(props.requestId).url,
        {},
        { preserveScroll: true },
    );
}

function refuse(): void {
    refusal.post(refuseRequest(props.requestId).url, {
        preserveScroll: true,
        onSuccess: () => refusal.reset(),
    });
}

function acceptConsentWithdrawal(): void {
    router.post(
        acceptConsentWithdrawalRequest(props.requestId).url,
        {},
        { preserveScroll: true },
    );
}
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Actions') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-4">
            <div class="flex flex-col gap-2">
                <Button variant="outline" @click="redispatch">
                    <RefreshCw class="size-4" />
                    {{ $t('Re-dispatch fan-out') }}
                </Button>
                <p class="text-xs text-text-muted">
                    {{
                        $t(
                            "Re-runs every module's handler, not only the failed ones — handlers are idempotent by contract, and Compliance never learns which rows one already touched.",
                        )
                    }}
                </p>
            </div>

            <div
                v-if="
                    props.type === 'consent_withdrawal' &&
                    props.state !== 'fulfilled'
                "
                class="flex flex-col gap-2"
            >
                <Button variant="outline" @click="acceptConsentWithdrawal">
                    {{ $t('Accept withdrawal') }}
                </Button>
                <p class="text-xs text-text-muted">
                    {{
                        $t(
                            'Withdraws the named consent and closes this request as fulfilled.',
                        )
                    }}
                </p>
            </div>

            <form
                v-if="props.state !== 'fulfilled'"
                class="flex flex-col gap-2"
                @submit.prevent="refuse"
            >
                <Label for="refusal-reason">
                    {{ $t('Refuse, with legal ground') }}
                </Label>
                <Input
                    id="refusal-reason"
                    v-model="refusal.reasonCode"
                    :placeholder="'art_17_3_b_legal_obligation'"
                />
                <InputError :message="refusal.errors.reasonCode" />
                <Button
                    type="submit"
                    variant="outline"
                    :disabled="refusal.processing || refusal.reasonCode === ''"
                >
                    {{ $t('Refuse request') }}
                </Button>
            </form>
        </CardContent>
    </Card>
</template>
