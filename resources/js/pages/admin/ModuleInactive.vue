<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { PowerOff } from '@lucide/vue';
import { Button } from '@/components/ui/button';

/**
 * The console's answer for a page of a module that is switched off for the
 * brand(s) it would work on (#420), rendered with a 404 status by
 * `ModuleInactiveInConsole`. `settingsUrl` is set only for an account that
 * may switch modules on.
 */
defineProps<{
    module: string;
    moduleLabel: string;
    settingsUrl: string | null;
}>();
</script>

<template>
    <Head :title="$t('Module not enabled')" />
    <div
        class="mx-auto flex max-w-lg flex-col items-center gap-4 py-24 text-center"
        data-test="module-inactive"
    >
        <PowerOff class="size-10 text-muted-foreground" aria-hidden="true" />
        <h1 class="text-2xl font-semibold">
            {{
                $t(':module is not enabled for this brand.', {
                    module: moduleLabel,
                })
            }}
        </h1>
        <p v-if="settingsUrl" class="text-muted-foreground">
            {{ $t('Switch it on in the brand settings to use this page.') }}
        </p>
        <p v-else class="text-muted-foreground">
            {{ $t('Ask an administrator to switch it on for this brand.') }}
        </p>
        <Button v-if="settingsUrl" as-child>
            <Link :href="settingsUrl" data-test="module-inactive-settings">
                {{ $t('Open module settings') }}
            </Link>
        </Button>
        <Button as-child variant="outline">
            <Link href="/admin">{{ $t('Back to the dashboard') }}</Link>
        </Button>
    </div>
</template>
