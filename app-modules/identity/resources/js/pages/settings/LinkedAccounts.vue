<script setup lang="ts">
import { Form, Head, usePage } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { useFormField } from '@/composables/useFormField';
import { formatDateTime } from '@/lib/datetime';
import { edit } from '@/routes/linked-accounts';
import { destroy } from '@/routes/linked-accounts';
import { redirect as socialRedirect } from '@/routes/social';

/**
 * Every way into this account that is not an email and a password — including
 * the ones not connected yet, because "you could connect Steam" is as much a
 * thing this page has to say as "Steam is connected".
 */
const props = defineProps<{
    accounts: Konventix.Identity.Data.LinkedAccountData[];
    hasPassword: boolean;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Linked accounts', href: edit() }],
    },
});

/**
 * Both refusals arrive as a `provider` error on the page, not on a form: the
 * Steam callback redirects here with "already linked to @someone" or
 * "disconnect the connected Steam account first" (`LinkSocialIdentity`), and
 * the unlink guard answers the same way. Read off the page props, because
 * the callback is a full round trip through Steam and no `<Form>` on this
 * page submitted it — which is how the message used to render only inside
 * the disconnect form of an already-linked provider, and so never at all
 * (bugfix round 2026-09-21, Task 13).
 */
const page = usePage();
const providerError = computed(() => page.props.errors.provider);

/**
 * The refusal gets its id and nothing points at it: it arrives after the
 * round trip through the provider with no control focused, and the
 * `role="alert"` box around it already announces it.
 */
const providerField = useFormField('provider', { scope: 'linked-accounts' });

/**
 * What a linked account is called here: its nickname, else the provider's
 * id for it — the SteamID64 of an imported or older identity that never had
 * a nickname copied (#349) — and only then a bare "Connected".
 */
function accountName(
    account: Konventix.Identity.Data.LinkedAccountData,
): string {
    return account.nickname ?? account.providerUserId ?? trans('Connected');
}
</script>

<template>
    <Head :title="$t('Linked accounts')" />

    <h1 class="sr-only">{{ $t('Linked accounts') }}</h1>

    <div class="space-y-6">
        <Heading
            variant="small"
            :title="$t('Linked accounts')"
            :description="
                $t(
                    'Connect an account you already have, and use it to sign in.',
                )
            "
        />

        <div
            v-if="providerError"
            role="alert"
            class="rounded-surfaces-panel edge-surfaces border-danger/20 bg-danger-surface p-4"
            data-test="provider-error"
        >
            <InputError :id="providerField.errorId" :message="providerError" />
        </div>

        <ul
            v-if="props.accounts.length > 0"
            class="divide-y divide-border rounded-surfaces-panel edge-surfaces border-border"
        >
            <li
                v-for="account in props.accounts"
                :key="account.provider"
                class="flex flex-wrap items-center justify-between gap-4 p-4"
            >
                <div class="flex items-center gap-3">
                    <img
                        v-if="account.avatarUrl"
                        :src="account.avatarUrl"
                        alt=""
                        class="size-10 rounded-full"
                    />
                    <div>
                        <p class="font-medium text-text">{{ account.label }}</p>
                        <p
                            v-if="account.linked"
                            class="text-xs text-text-muted"
                        >
                            <!--
                                The profile link lets the holder check which
                                Steam account this is (#349).
                            -->
                            <a
                                v-if="account.profileUrl"
                                :href="account.profileUrl"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="text-text-muted underline underline-offset-2 hover:text-text"
                            >
                                {{ accountName(account) }}
                            </a>
                            <template v-else>{{
                                accountName(account)
                            }}</template>
                            <span v-if="account.linkedAt">
                                ·
                                {{
                                    $t('since :date', {
                                        date: formatDateTime(account.linkedAt),
                                    })
                                }}
                            </span>
                        </p>
                        <p v-else class="text-xs text-text-muted">
                            {{ $t('Not connected') }}
                        </p>
                    </div>
                </div>

                <div class="flex items-center gap-3">
                    <!--
                        Only shown when unlinking is impossible, and it says
                        why: without a password this is the only way back in,
                        so removing it would end the account rather than
                        tidy it.
                    -->
                    <p
                        v-if="account.linked && !account.canUnlink"
                        class="max-w-xs text-xs text-text-muted"
                    >
                        {{
                            $t(
                                'Set a password first — this is currently the only way into your account.',
                            )
                        }}
                    </p>

                    <Form
                        v-if="account.linked && account.canUnlink"
                        v-bind="destroy.form(account.provider)"
                        v-slot="{ processing }"
                    >
                        <Button
                            type="submit"
                            variant="outline"
                            :disabled="processing"
                        >
                            {{ $t('Disconnect') }}
                        </Button>
                    </Form>

                    <Button
                        v-if="!account.linked && account.canLink"
                        as-child
                        variant="outline"
                    >
                        <a :href="socialRedirect(account.provider).url">
                            {{ $t('Connect') }}
                        </a>
                    </Button>
                </div>
            </li>
        </ul>

        <p v-else class="text-sm text-text-muted" data-test="no-accounts">
            {{ $t('There is no account you can connect here.') }}
        </p>

        <p v-if="!props.hasPassword" class="text-sm text-text-muted">
            {{
                $t(
                    'This account has no password yet. You can set one from the security settings to add a second way to sign in.',
                )
            }}
        </p>
    </div>
</template>
