<script setup lang="ts">
/**
 * Both colour schemes of the draft (spec §4: button, input, card, dialog,
 * text sample). The draft lands as inline custom properties on each pane —
 * colours as effective values, shape and fonts as the same declarations the
 * compiled file would carry (`shapeVariables`, `fontVariables`) — so the
 * real components underneath, which read only tokens, render the way the
 * brand's pages will. The dark pane carries the `.dark` class, so `dark:`
 * variants inside it behave as on a dark page. The samples exercise every
 * colour token in TokenCatalog; extend them when the catalog grows.
 */
import { computed } from 'vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Input } from '@/components/ui/input';

const props = withDefaults(
    defineProps<{
        lightTokens: Record<string, string>;
        darkTokens: Record<string, string>;
        shapeVariables: Record<string, string>;
        fontVariables?: Record<string, string>;
    }>(),
    { fontVariables: () => ({}) },
);

function paneStyle(tokens: Record<string, string>): Record<string, string> {
    return {
        ...Object.fromEntries(
            Object.entries(tokens).map(([name, value]) => [`--${name}`, value]),
        ),
        ...props.shapeVariables,
        ...props.fontVariables,
    };
}

const panes = computed(() => [
    { scheme: 'light' as const, style: paneStyle(props.lightTokens) },
    { scheme: 'dark' as const, style: paneStyle(props.darkTokens) },
]);
</script>

<template>
    <div class="space-y-2">
        <div
            class="text-xs font-semibold tracking-wide text-text-muted uppercase"
        >
            {{ $t('Preview') }}
        </div>
        <div class="grid gap-3">
            <div
                v-for="pane in panes"
                :key="pane.scheme"
                :data-test="`theme-preview-${pane.scheme}`"
                :class="[
                    'overflow-hidden rounded-xl border border-border',
                    pane.scheme === 'dark' ? 'dark' : 'scheme-light',
                ]"
                :style="pane.style"
            >
                <div
                    class="flex flex-col gap-4 bg-surface p-4 font-sans text-text"
                >
                    <div class="text-xs text-text-muted">
                        {{ pane.scheme === 'dark' ? $t('Dark') : $t('Light') }}
                    </div>

                    <h3 class="font-heading text-lg font-semibold">
                        {{ $t('Heading sample') }}
                    </h3>
                    <p class="text-sm">
                        {{
                            $t(
                                'Body text sample: the quick brown fox jumps over the lazy dog.',
                            )
                        }}
                    </p>

                    <div class="flex flex-wrap items-center gap-2">
                        <Button type="button" size="sm">
                            {{ $t('Primary action') }}
                        </Button>
                        <Button type="button" size="sm" variant="outline">
                            {{ $t('Secondary') }}
                        </Button>
                        <Badge variant="outline">{{ $t('Success') }}</Badge>
                    </div>

                    <Input
                        :model-value="$t('Input field')"
                        :aria-label="$t('Input field')"
                        readonly
                    />

                    <Card class="gap-2 py-4">
                        <CardHeader class="px-4">
                            <CardTitle>{{ $t('Card heading') }}</CardTitle>
                            <CardDescription>
                                {{
                                    $t(
                                        'Supporting copy uses the muted text token, on the raised surface token.',
                                    )
                                }}
                            </CardDescription>
                        </CardHeader>
                    </Card>

                    <div
                        class="rounded-overlays edge-overlays border-border bg-popover p-4 text-popover-foreground shadow-overlays"
                    >
                        <div class="text-sm font-semibold">
                            {{ $t('Dialog sample') }}
                        </div>
                        <div class="mt-1 text-xs text-text-muted">
                            {{
                                $t(
                                    'Dialogs, menus and tooltips use the overlay shape.',
                                )
                            }}
                        </div>
                    </div>

                    <div
                        class="rounded-surfaces-panel bg-surface-inverted p-3 text-xs font-medium text-text-inverted"
                    >
                        {{
                            $t(
                                'Inverted banner — inverted text on the inverted surface token.',
                            )
                        }}
                    </div>

                    <div
                        class="rounded-surfaces-panel bg-surface-muted p-3 text-xs text-text-muted"
                    >
                        {{
                            $t(
                                'Muted panel — muted text on the muted surface token.',
                            )
                        }}
                    </div>

                    <div
                        class="rounded-surfaces-panel edge-surfaces border-danger/20 bg-danger-surface p-3 text-xs text-danger"
                    >
                        {{
                            $t(
                                'Danger notice — danger text on the danger surface token.',
                            )
                        }}
                    </div>

                    <div class="flex flex-wrap gap-2">
                        <span
                            class="rounded-controls-pill edge-controls-flat border-controls-flat bg-danger px-2 py-0.5 text-[10px] font-medium text-danger-contrast shadow-controls-flat"
                        >
                            {{ $t('Danger') }}
                        </span>
                        <span
                            class="rounded-controls-pill edge-controls-flat border-controls-flat bg-success px-2 py-0.5 text-[10px] font-medium text-success-contrast shadow-controls-flat"
                        >
                            {{ $t('Success') }}
                        </span>
                        <span
                            class="rounded-controls-pill edge-controls-flat border-controls-flat bg-warning px-2 py-0.5 text-[10px] font-medium text-warning-contrast shadow-controls-flat"
                        >
                            {{ $t('Warning') }}
                        </span>
                    </div>

                    <div class="text-[10px] text-text-muted">
                        {{ $t('Focus ring:') }}
                        <button
                            type="button"
                            class="ml-1 inline-block rounded-controls edge-controls border-input bg-surface px-2 py-0.5 text-[10px] text-text shadow-controls-flat outline-none focus-visible:ring-2 focus-visible:ring-ring"
                        >
                            {{ $t('Tab to focus') }}
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>
