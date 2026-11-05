<script setup lang="ts">
import { Form, Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import verification from '@/routes/verification';

/**
 * The prompt an unconfirmed address gets on every ordinary page, not only
 * the handful the `verified` route middleware already gates (#81). Most
 * accounts this matters for are Steam signups — Steam asserts no email, so
 * the address they typed at signup is unverified from the first page they
 * land on, and until now nothing outside `security.edit`/`profile.destroy`/
 * the console `dashboard` redirect ever said so.
 *
 * #529: an account whose address stopped receiving mail gets another text
 * and a link to the address form instead of "Resend" — a resend would go to
 * the dead address, and the server sends nothing there. The form page itself
 * needs no banner saying the same thing.
 *
 * Reads the `emailVerified` and `emailUndeliverable` shared props rather than
 * `auth.user`, which stays fixed at Identity's promised five fields (ULID,
 * display name, avatar URL, locale, timezone) — see
 * `HandleInertiaRequests::share()`.
 */
const page = usePage();

const undeliverable = computed(() => page.props.emailUndeliverable === true);

const onFormPage = computed(
    () => page.url.split('?')[0] === verification.notice().url,
);

const showBanner = computed(() =>
    undeliverable.value
        ? !onFormPage.value
        : page.props.emailVerified === false,
);
</script>

<template>
    <!--
        The banner's light text is inherited, and an outline button sets only
        its background: both buttons name their text colour, or they read white
        on white until hovered.
    -->
    <div
        v-if="showBanner"
        role="status"
        class="flex flex-wrap items-center justify-center gap-x-3 gap-y-2 bg-warning px-4 py-2 text-center text-sm text-warning-contrast print:hidden"
    >
        <template v-if="undeliverable">
            <span>{{ $t('Your email address cannot be reached.') }}</span>
            <Button as-child size="sm" variant="outline" class="text-text">
                <Link :href="verification.notice()">{{
                    $t('Set a new address')
                }}</Link>
            </Button>
        </template>
        <template v-else>
            <span>{{
                $t('Please confirm your email address to unlock every feature.')
            }}</span>
            <Form
                v-bind="verification.send.form()"
                v-slot="{ processing, wasSuccessful }"
            >
                <Button
                    type="submit"
                    size="sm"
                    variant="outline"
                    class="text-text"
                    :disabled="processing || wasSuccessful"
                >
                    {{
                        wasSuccessful
                            ? $t('Sent')
                            : $t('Resend verification email')
                    }}
                </Button>
            </Form>
        </template>
    </div>
</template>
