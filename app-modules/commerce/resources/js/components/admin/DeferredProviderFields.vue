<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';

/**
 * What a deferred provider's row carries (ADR-0071 point 6): the brand's
 * bank account for a transfer, an optional sentence for the payer at the
 * entrance. Shared by the connect form and the in-place edit on
 * `SettlementAccountCard`, so the two cannot drift. The server's Data
 * objects (`BankTransferDetailsData`, `OnSiteDetailsData`) own the rules;
 * this only lays the fields out and wires their errors (ADR-0055).
 */
// local-type: form state of the bank details fields; the payload sent back is BankTransferDetailsData's rules
export type BankTransferDetailsForm = {
    accountHolder: string;
    iban: string;
    bic: string;
    bankName: string;
    paymentWindowDays: number;
};

// local-type: form state of the door instructions field; the payload sent back is OnSiteDetailsData's rules
export type OnSiteDetailsForm = {
    instructions: string;
};

const props = defineProps<{
    provider: 'bank_transfer' | 'on_site';
    /** Keeps ids unique where a page renders several of these. */
    idPrefix: string;
    errors: Partial<Record<string, string>>;
}>();

const bank = defineModel<BankTransferDetailsForm>('bank', { required: true });
const onSite = defineModel<OnSiteDetailsForm>('onSite', { required: true });

function setBank<K extends keyof BankTransferDetailsForm>(
    key: K,
    value: BankTransferDetailsForm[K],
): void {
    bank.value = { ...bank.value, [key]: value };
}

function fieldId(name: string): string {
    return `${props.idPrefix}-${name}`;
}

function describedBy(name: string, hint = false): string | undefined {
    const ids = [
        hint ? `${fieldId(name)}-hint` : null,
        props.errors[name] ? `${fieldId(name)}-error` : null,
    ].filter((id): id is string => id !== null);

    return ids.length > 0 ? ids.join(' ') : undefined;
}
</script>

<template>
    <div class="flex flex-col gap-4">
        <template v-if="provider === 'bank_transfer'">
            <p class="text-sm text-text-muted">
                {{
                    $t(
                        'Payers choose this at checkout and transfer the money to this account; you book the payment by hand once it has arrived.',
                    )
                }}
            </p>

            <div class="flex flex-col gap-2">
                <Label :for="fieldId('accountHolder')">{{
                    $t('Account holder')
                }}</Label>
                <Input
                    :id="fieldId('accountHolder')"
                    :model-value="bank.accountHolder"
                    autocomplete="off"
                    maxlength="70"
                    :aria-invalid="errors.accountHolder ? true : undefined"
                    :aria-describedby="describedBy('accountHolder')"
                    @update:model-value="
                        (value) => setBank('accountHolder', String(value))
                    "
                />
                <InputError
                    :id="`${fieldId('accountHolder')}-error`"
                    :message="errors.accountHolder"
                />
            </div>

            <div class="flex flex-col gap-2">
                <Label :for="fieldId('iban')">{{ $t('IBAN') }}</Label>
                <Input
                    :id="fieldId('iban')"
                    :model-value="bank.iban"
                    autocomplete="off"
                    class="font-mono"
                    :aria-invalid="errors.iban ? true : undefined"
                    :aria-describedby="describedBy('iban')"
                    @update:model-value="
                        (value) => setBank('iban', String(value))
                    "
                />
                <InputError
                    :id="`${fieldId('iban')}-error`"
                    :message="errors.iban"
                />
            </div>

            <div class="flex flex-col gap-2">
                <Label :for="fieldId('bic')">{{ $t('BIC (optional)') }}</Label>
                <Input
                    :id="fieldId('bic')"
                    :model-value="bank.bic"
                    autocomplete="off"
                    maxlength="11"
                    class="font-mono"
                    :aria-invalid="errors.bic ? true : undefined"
                    :aria-describedby="describedBy('bic')"
                    @update:model-value="
                        (value) => setBank('bic', String(value))
                    "
                />
                <InputError
                    :id="`${fieldId('bic')}-error`"
                    :message="errors.bic"
                />
            </div>

            <div class="flex flex-col gap-2">
                <Label :for="fieldId('bankName')">{{ $t('Bank name') }}</Label>
                <Input
                    :id="fieldId('bankName')"
                    :model-value="bank.bankName"
                    autocomplete="off"
                    maxlength="70"
                    :aria-invalid="errors.bankName ? true : undefined"
                    :aria-describedby="describedBy('bankName')"
                    @update:model-value="
                        (value) => setBank('bankName', String(value))
                    "
                />
                <InputError
                    :id="`${fieldId('bankName')}-error`"
                    :message="errors.bankName"
                />
            </div>

            <div class="flex flex-col gap-2">
                <Label :for="fieldId('paymentWindowDays')">{{
                    $t('Payment window in days')
                }}</Label>
                <Input
                    :id="fieldId('paymentWindowDays')"
                    :model-value="bank.paymentWindowDays"
                    type="number"
                    min="1"
                    max="60"
                    class="max-w-24"
                    :aria-invalid="errors.paymentWindowDays ? true : undefined"
                    :aria-describedby="describedBy('paymentWindowDays', true)"
                    @update:model-value="
                        (value) => setBank('paymentWindowDays', Number(value))
                    "
                />
                <p
                    :id="`${fieldId('paymentWindowDays')}-hint`"
                    class="text-xs text-text-muted"
                >
                    {{
                        $t(
                            'How many days after the order the transfer is due. Shown to the payer, never enforced — nothing is cancelled automatically.',
                        )
                    }}
                </p>
                <InputError
                    :id="`${fieldId('paymentWindowDays')}-error`"
                    :message="errors.paymentWindowDays"
                />
            </div>
        </template>

        <template v-else>
            <p class="text-sm text-text-muted">
                {{
                    $t(
                        'Payers choose this at checkout and pay at the entrance; no ticket exists until the payment is booked there.',
                    )
                }}
            </p>

            <div class="flex flex-col gap-2">
                <Label :for="fieldId('instructions')">{{
                    $t('Instructions for the payer (optional)')
                }}</Label>
                <Textarea
                    :id="fieldId('instructions')"
                    :model-value="onSite.instructions"
                    maxlength="500"
                    rows="3"
                    :aria-invalid="errors.instructions ? true : undefined"
                    :aria-describedby="describedBy('instructions', true)"
                    @update:model-value="
                        (value) => (onSite = { instructions: String(value) })
                    "
                />
                <p
                    :id="`${fieldId('instructions')}-hint`"
                    class="text-xs text-text-muted"
                >
                    {{
                        $t(
                            'Shown on the order page, for example where to pay at the entrance. At most 500 characters.',
                        )
                    }}
                </p>
                <InputError
                    :id="`${fieldId('instructions')}-error`"
                    :message="errors.instructions"
                />
            </div>
        </template>
    </div>
</template>
