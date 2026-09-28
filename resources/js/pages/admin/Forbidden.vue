<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ShieldOff } from '@lucide/vue';
import { Button } from '@/components/ui/button';

/**
 * The console's 403 (#163). `no-role`: the account holds no role on this
 * operator or its brands; `capability`: it is in the console but lacks the
 * page's capability.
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
        <Button as-child variant="outline">
            <Link href="/admin">{{ $t('Back to the dashboard') }}</Link>
        </Button>
    </div>
</template>
