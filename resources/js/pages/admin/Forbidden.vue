<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ShieldOff } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { logout } from '@/routes';

/**
 * The console's 403 (#163). `no-role`: the account holds no role on this
 * operator or its brands; `capability`: it is in the console but lacks the
 * page's capability. Without a role there is no dashboard to go back to,
 * so `no-role` offers to log out (and sign in with another account).
 */
defineProps<{ reason: 'no-role' | 'capability' }>();
</script>

<template>
    <Head :title="$t('No access')" />
    <div
        class="mx-auto flex max-w-lg flex-col items-center gap-4 py-24 text-center"
    >
        <ShieldOff class="size-10 text-muted-foreground" aria-hidden="true" />
        <h1 class="text-2xl font-semibold">{{ $t('No access') }}</h1>
        <p v-if="reason === 'no-role'" class="text-muted-foreground">
            {{
                $t(
                    'Your account has no console role for this operator. Ask your operator for a role.',
                )
            }}
        </p>
        <p v-else class="text-muted-foreground">
            {{ $t('You do not hold the capability for this page.') }}
        </p>
        <Button v-if="reason === 'no-role'" as-child variant="outline">
            <Link :href="logout()" as="button" data-test="forbidden-logout">
                {{ $t('Log out') }}
            </Link>
        </Button>
        <Button v-else as-child variant="outline">
            <Link href="/admin">{{ $t('Back to the dashboard') }}</Link>
        </Button>
    </div>
</template>
