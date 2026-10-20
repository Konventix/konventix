<script setup lang="ts">
import { useHttp } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { Spinner } from '@/components/ui/spinner';
import { useFormField } from '@/composables/useFormField';
import { bounceDomainMismatch, verpTooLong } from '../../lib/bounceMailbox';
import type {
    BounceMailboxFields,
    SettingSourceValue,
} from '../../lib/bounceMailbox';

/**
 * The bounce mailbox (#562 §8.3), on the operator page and on a brand's
 * edit page while "own SMTP" is on. The stored IMAP password never comes
 * back: a blank field keeps it — unless server or username change (D11).
 * "Verbindung testen" posts the values in the form to `testUrl`; every
 * failure reads the same, in a live region that is always there.
 */
const props = defineProps<{
    mode: 'brand' | 'operator';
    hasPassword: boolean;
    fromAddress: string | null;
    testUrl: string;
    errors: Partial<Record<keyof BounceMailboxFields, string>>;
    sources?: Partial<Record<keyof BounceMailboxFields, string>> | null;
    defaults?: Partial<
        Record<keyof BounceMailboxFields, string | number | boolean | null>
    > | null;
    allowUnencrypted?: boolean;
}>();

const model = defineModel<BounceMailboxFields>({ required: true });

/** Error wiring per field (ADR-0055, `useFormField`): ids `bounce-<field>`. */
const fields = {
    address: useFormField('address', { scope: 'bounce' }),
    verp: useFormField('verp', { scope: 'bounce' }),
    imapHost: useFormField('imap-host', { scope: 'bounce' }),
    imapPort: useFormField('imap-port', { scope: 'bounce' }),
    imapEncryption: useFormField('imap-encryption', { scope: 'bounce' }),
    imapUsername: useFormField('imap-username', { scope: 'bounce' }),
    imapPassword: useFormField('imap-password', { scope: 'bounce' }),
    imapFolder: useFormField('imap-folder', { scope: 'bounce' }),
} satisfies Record<keyof BounceMailboxFields, ReturnType<typeof useFormField>>;

/** `ssl` → "SSL/TLS": the select and its default speak the same words. */
function encryptionLabel(value: string): string {
    const labels: Record<string, string> = {
        ssl: 'SSL/TLS',
        starttls: 'STARTTLS',
        none: trans('No encryption'),
    };

    return labels[value] ?? value;
}
const enabled = defineModel<boolean>('enabled', { default: true });

const showFields = computed(() => props.mode === 'operator' || enabled.value);
const verpWarning = computed(() =>
    verpTooLong(
        model.value.address ?? stringDefault('address'),
        model.value.verp ?? booleanDefault('verp'),
    ),
);
const dmarcWarning = computed(() =>
    bounceDomainMismatch(
        model.value.address ?? stringDefault('address'),
        props.fromAddress,
    ),
);

function stringDefault(field: keyof BounceMailboxFields): string | null {
    const value = props.defaults?.[field];

    return value === null || value === undefined ? null : String(value);
}

function booleanDefault(field: keyof BounceMailboxFields): boolean | null {
    const value = props.defaults?.[field];

    return typeof value === 'boolean' ? value : null;
}

function sourceHint(field: keyof BounceMailboxFields): string | null {
    const source = props.sources?.[field];

    if (props.mode !== 'operator' || source === undefined) {
        return null;
    }

    const hints: Record<SettingSourceValue, string> = {
        database: trans('Set in the console'),
        environment: trans('From the environment'),
        none: trans('Not set'),
    };

    return hints[source as SettingSourceValue] ?? null;
}

type TestResult = Konventix.Messaging.Data.BounceMailboxTestData;

const result = ref<TestResult | null>(null);
const failure = ref<string | null>(null);
const http = useHttp<BounceMailboxFields, TestResult>({
    address: null,
    verp: null,
    imapHost: null,
    imapPort: null,
    imapEncryption: null,
    imapUsername: null,
    imapPassword: null,
    imapFolder: null,
});

async function testConnection(): Promise<void> {
    result.value = null;
    failure.value = null;
    Object.assign(http, {
        ...model.value,
        imapPassword:
            model.value.imapPassword === '' ? null : model.value.imapPassword,
    });

    const failed = (): void => {
        failure.value = trans('The test could not be run. Try again.');
    };

    const body = await http
        .post(props.testUrl, {
            onError: (errors) => {
                failure.value =
                    Object.values(errors as Record<string, string>)[0] ??
                    trans('The test could not be run. Try again.');
            },
            onHttpException: failed,
            onNetworkError: failed,
        })
        .catch(() => undefined);

    result.value = (body as TestResult | undefined) ?? null;
}
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Bounce mailbox') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-4">
            <p class="text-sm text-text-muted">
                {{
                    $t(
                        'Undeliverable mail goes to this address. Konventix reads the mailbox every 5 minutes, suppresses addresses that are refused for good or repeatedly, and moves every mail it has read to the folder “Processed” or “Unrecognised”. Use a mailbox for bounces only: Konventix processes every mail in it.',
                    )
                }}
            </p>

            <div v-if="mode === 'brand'" class="flex items-center gap-2">
                <Checkbox
                    id="bounce-enabled"
                    :model-value="enabled"
                    @update:model-value="
                        (value: boolean | 'indeterminate') => {
                            enabled = value === true;
                        }
                    "
                />
                <Label for="bounce-enabled">
                    {{ $t('Collect bounces through a mailbox of its own') }}
                </Label>
            </div>

            <template v-if="showFields">
                <div class="grid gap-2">
                    <Label :for="fields.address.id">{{
                        $t('Bounce address')
                    }}</Label>
                    <Input
                        v-bind="fields.address.inputAttrs(errors.address)"
                        v-model="model.address"
                        type="email"
                        :placeholder="stringDefault('address') ?? ''"
                    />
                    <p class="text-xs text-text-muted">
                        {{
                            $t(
                                'Set as the envelope sender (Return-Path); sender and reply address stay as they are. Your SMTP server must be allowed to send for this domain (SPF).',
                            )
                        }}
                    </p>
                    <p
                        v-if="sourceHint('address')"
                        class="text-xs text-text-muted"
                    >
                        {{ sourceHint('address') }}
                    </p>
                    <p
                        v-if="dmarcWarning"
                        role="status"
                        class="text-xs text-warning"
                    >
                        {{
                            $t(
                                'The bounce domain does not match the sender domain. DMARC then passes only when your server signs the mail with the sender domain via DKIM.',
                            )
                        }}
                    </p>
                    <p
                        v-if="verpWarning"
                        role="status"
                        class="text-xs text-warning"
                    >
                        {{
                            $t(
                                'With VERP the part before the @ may be at most 26 characters long.',
                            )
                        }}
                    </p>
                    <InputError
                        :id="fields.address.errorId"
                        :message="errors.address"
                    />
                </div>

                <div class="grid gap-2">
                    <div
                        v-if="mode === 'brand'"
                        class="flex items-center gap-2"
                    >
                        <Checkbox
                            v-bind="fields.verp.inputAttrs(errors.verp)"
                            :model-value="model.verp !== false"
                            @update:model-value="
                                (value: boolean | 'indeterminate') => {
                                    model.verp = value === true;
                                }
                            "
                        />
                        <Label :for="fields.verp.id">
                            {{ $t('A signed reference per mail (VERP)') }}
                        </Label>
                    </div>
                    <template v-else>
                        <Label :for="fields.verp.id">
                            {{ $t('A signed reference per mail (VERP)') }}
                        </Label>
                        <NativeSelect
                            v-bind="fields.verp.inputAttrs(errors.verp)"
                            v-model="model.verp"
                        >
                            <option :value="null">
                                {{
                                    $t('Default (:value)', {
                                        value:
                                            booleanDefault('verp') === false
                                                ? $t('Off')
                                                : $t('On'),
                                    })
                                }}
                            </option>
                            <option :value="true">{{ $t('On') }}</option>
                            <option :value="false">{{ $t('Off') }}</option>
                        </NativeSelect>
                        <p
                            v-if="sourceHint('verp')"
                            class="text-xs text-text-muted"
                        >
                            {{ sourceHint('verp') }}
                        </p>
                    </template>
                    <p class="text-xs text-text-muted">
                        {{
                            $t(
                                'Appends a signed reference to the address (bounces+…@…). Your mail server must deliver plus addresses to the same mailbox.',
                            )
                        }}
                    </p>
                    <InputError
                        :id="fields.verp.errorId"
                        :message="errors.verp"
                    />
                </div>

                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div class="grid gap-2">
                        <Label :for="fields.imapHost.id">{{
                            $t('IMAP server')
                        }}</Label>
                        <Input
                            v-bind="fields.imapHost.inputAttrs(errors.imapHost)"
                            v-model="model.imapHost"
                            :placeholder="stringDefault('imapHost') ?? ''"
                        />
                        <p
                            v-if="sourceHint('imapHost')"
                            class="text-xs text-text-muted"
                        >
                            {{ sourceHint('imapHost') }}
                        </p>
                        <InputError
                            :id="fields.imapHost.errorId"
                            :message="errors.imapHost"
                        />
                    </div>
                    <div class="grid gap-2">
                        <Label :for="fields.imapPort.id">{{
                            $t('Port')
                        }}</Label>
                        <Input
                            v-bind="fields.imapPort.inputAttrs(errors.imapPort)"
                            v-model="model.imapPort"
                            type="number"
                            min="1"
                            :placeholder="stringDefault('imapPort') ?? '993'"
                        />
                        <InputError
                            :id="fields.imapPort.errorId"
                            :message="errors.imapPort"
                        />
                    </div>
                </div>

                <div class="grid gap-2">
                    <Label :for="fields.imapEncryption.id">{{
                        $t('Encryption')
                    }}</Label>
                    <NativeSelect
                        v-bind="
                            fields.imapEncryption.inputAttrs(
                                errors.imapEncryption,
                            )
                        "
                        v-model="model.imapEncryption"
                    >
                        <option :value="null">
                            {{
                                $t('Default (:value)', {
                                    value: encryptionLabel(
                                        stringDefault('imapEncryption') ??
                                            'ssl',
                                    ),
                                })
                            }}
                        </option>
                        <option value="ssl">
                            {{ encryptionLabel('ssl') }}
                        </option>
                        <option value="starttls">
                            {{ encryptionLabel('starttls') }}
                        </option>
                        <option v-if="allowUnencrypted" value="none">
                            {{ encryptionLabel('none') }}
                        </option>
                    </NativeSelect>
                    <InputError
                        :id="fields.imapEncryption.errorId"
                        :message="errors.imapEncryption"
                    />
                </div>

                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div class="grid gap-2">
                        <Label :for="fields.imapUsername.id">{{
                            $t('Username')
                        }}</Label>
                        <Input
                            v-bind="
                                fields.imapUsername.inputAttrs(
                                    errors.imapUsername,
                                )
                            "
                            v-model="model.imapUsername"
                            autocomplete="off"
                            :placeholder="stringDefault('imapUsername') ?? ''"
                        />
                        <p
                            v-if="sourceHint('imapUsername')"
                            class="text-xs text-text-muted"
                        >
                            {{ sourceHint('imapUsername') }}
                        </p>
                        <InputError
                            :id="fields.imapUsername.errorId"
                            :message="errors.imapUsername"
                        />
                    </div>
                    <div class="grid gap-2">
                        <Label :for="fields.imapPassword.id">{{
                            $t('Password')
                        }}</Label>
                        <Input
                            v-bind="
                                fields.imapPassword.inputAttrs(
                                    errors.imapPassword,
                                )
                            "
                            v-model="model.imapPassword"
                            type="password"
                            autocomplete="new-password"
                            :placeholder="
                                hasPassword
                                    ? $t('Stored — leave blank to keep')
                                    : ''
                            "
                        />
                        <p
                            v-if="sourceHint('imapPassword')"
                            class="text-xs text-text-muted"
                        >
                            {{ sourceHint('imapPassword') }}
                        </p>
                        <InputError
                            :id="fields.imapPassword.errorId"
                            :message="errors.imapPassword"
                        />
                    </div>
                </div>

                <div class="grid gap-2">
                    <Label :for="fields.imapFolder.id">{{
                        $t('Folder')
                    }}</Label>
                    <Input
                        v-bind="fields.imapFolder.inputAttrs(errors.imapFolder)"
                        v-model="model.imapFolder"
                        :placeholder="stringDefault('imapFolder') ?? 'INBOX'"
                    />
                    <InputError
                        :id="fields.imapFolder.errorId"
                        :message="errors.imapFolder"
                    />
                </div>

                <div class="grid gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        class="w-fit"
                        :disabled="http.processing"
                        data-test="bounce-mailbox-test"
                        @click="testConnection"
                    >
                        <Spinner v-if="http.processing" />
                        {{ $t('Test connection') }}
                    </Button>
                    <p
                        role="status"
                        aria-live="polite"
                        data-test="bounce-mailbox-result"
                        class="text-sm"
                        :class="
                            result?.ok === true ? 'text-success' : 'text-danger'
                        "
                    >
                        {{ result?.message ?? failure ?? '' }}
                    </p>
                </div>
            </template>
        </CardContent>
    </Card>
</template>
