<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { ChevronDown } from '@lucide/vue';
import { ref } from 'vue';
import { Button } from '@/components/ui/button';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';

/**
 * "Notfallzugang" (#534 spec §6.3): under SSO only, the password form, the
 * passkey button and the reset link sit behind this — only the configured
 * break-glass accounts can use them. Open from the start when the last
 * submit came back with an error other than the SSO refusal, so the
 * password form's message is never hidden. Without SSO only it renders its
 * content as it is.
 */
defineProps<{ collapsed: boolean }>();

const page = usePage();

const open = ref(
    Object.keys(
        (page.props.errors ?? {}) as Record<string, string | undefined>,
    ).some((key) => key !== 'sso'),
);
</script>

<template>
    <Collapsible
        v-if="collapsed"
        v-model:open="open"
        class="flex flex-col gap-4"
        data-test="console-sso-emergency"
    >
        <CollapsibleTrigger as-child>
            <Button
                type="button"
                variant="ghost"
                class="w-full justify-between"
            >
                {{ $t('Emergency access') }}
                <ChevronDown
                    class="size-4 transition-transform"
                    :class="{ 'rotate-180': open }"
                    aria-hidden="true"
                />
            </Button>
        </CollapsibleTrigger>
        <CollapsibleContent class="flex flex-col gap-6">
            <p class="text-sm text-text-muted">
                {{
                    $t(
                        'Only for the emergency accounts named in the configuration. Everyone else signs in with single sign-on.',
                    )
                }}
            </p>
            <slot />
        </CollapsibleContent>
    </Collapsible>
    <slot v-else />
</template>
