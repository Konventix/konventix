<script setup lang="ts">
// The list of keyboard shortcuts (#677, D-SRC-12), opened by `?` or from the
// sidebar. It lists what this person can use: the `g` areas are the menu
// entries they can see (the server already filtered them), and with plain keys
// switched off only the shortcuts that carry a modifier are listed, with a way
// to the switch.
import { Link } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { useAdminNavigation } from '@/composables/useAdminNavigation';
import { useShortcutHelp } from '@/composables/useShortcutHelp';
import { isMacPlatform } from '@/lib/consoleShortcuts';
import { edit as editProfile } from '@/routes/profile';

const help = useShortcutHelp();
const { admin } = useAdminNavigation();

const plainKeys = computed(() => admin.value?.shortcuts !== false);
// The key cap reads "Strg" on a German keyboard, so the label is translated.
const modifier = isMacPlatform() ? '⌘' : trans('Ctrl');

const areas = computed(() =>
    (admin.value?.navigation ?? [])
        .filter((item) => item.shortcut !== null)
        .map((item) => ({
            key: item.shortcut as string,
            label: item.label,
            url: item.url,
        })),
);
</script>

<template>
    <Dialog v-model:open="help.isOpen.value">
        <DialogContent data-test="shortcut-help" class="sm:max-w-xl">
            <DialogTitle>{{ $t('Keyboard shortcuts') }}</DialogTitle>
            <DialogDescription>
                {{
                    $t(
                        'Keys you may know from other sites. They open pages and dialogs and never change anything.',
                    )
                }}
            </DialogDescription>

            <section aria-labelledby="shortcuts-general">
                <h3
                    id="shortcuts-general"
                    class="mb-2 text-sm font-semibold text-text"
                >
                    {{ $t('Everywhere') }}
                </h3>
                <dl class="grid grid-cols-[auto_1fr] gap-x-6 gap-y-1.5 text-sm">
                    <dt class="flex items-center gap-1">
                        <kbd
                            class="rounded border border-border px-1.5 py-0.5 text-xs"
                            >{{ modifier }}</kbd
                        >
                        <kbd
                            class="rounded border border-border px-1.5 py-0.5 text-xs"
                            >{{ 'K' }}</kbd
                        >
                    </dt>
                    <dd class="text-text-muted">
                        {{ $t('Search everything') }}
                    </dd>
                    <dt class="flex items-center gap-1">
                        <kbd
                            class="rounded border border-border px-1.5 py-0.5 text-xs"
                            >{{ modifier }}</kbd
                        >
                        <kbd
                            class="rounded border border-border px-1.5 py-0.5 text-xs"
                            >{{ 'B' }}</kbd
                        >
                    </dt>
                    <dd class="text-text-muted">
                        {{ $t('Show or hide the sidebar') }}
                    </dd>
                    <template v-if="plainKeys">
                        <dt class="flex items-center gap-1">
                            <kbd
                                class="rounded border border-border px-1.5 py-0.5 text-xs"
                                >{{ '/' }}</kbd
                            >
                        </dt>
                        <dd class="text-text-muted">
                            {{ $t('Go to the search field') }}
                        </dd>
                        <dt class="flex items-center gap-1">
                            <kbd
                                class="rounded border border-border px-1.5 py-0.5 text-xs"
                                >{{ 's' }}</kbd
                            >
                        </dt>
                        <dd class="text-text-muted">
                            {{ $t('Go to the search field') }}
                        </dd>
                        <dt class="flex items-center gap-1">
                            <kbd
                                class="rounded border border-border px-1.5 py-0.5 text-xs"
                                >{{ '?' }}</kbd
                            >
                        </dt>
                        <dd class="text-text-muted">
                            {{ $t('Show this list') }}
                        </dd>
                    </template>
                    <dt class="flex items-center gap-1">
                        <kbd
                            class="rounded border border-border px-1.5 py-0.5 text-xs"
                            >{{ 'Esc' }}</kbd
                        >
                    </dt>
                    <dd class="text-text-muted">
                        {{
                            $t(
                                'Close a dialog, or clear and leave the search field',
                            )
                        }}
                    </dd>
                </dl>
            </section>

            <section
                v-if="plainKeys && areas.length > 0"
                aria-labelledby="shortcuts-go"
                data-test="shortcut-help-areas"
            >
                <h3
                    id="shortcuts-go"
                    class="mb-2 text-sm font-semibold text-text"
                >
                    {{ $t('Go to, press g and then') }}
                </h3>
                <dl
                    class="grid grid-cols-1 gap-x-6 gap-y-1.5 text-sm sm:grid-cols-2"
                >
                    <div
                        v-for="area in areas"
                        :key="area.url"
                        class="flex items-center gap-2"
                    >
                        <dt class="flex items-center gap-1">
                            <kbd
                                class="rounded border border-border px-1.5 py-0.5 text-xs"
                                >{{ 'g' }}</kbd
                            >
                            <kbd
                                class="rounded border border-border px-1.5 py-0.5 text-xs"
                                >{{ area.key }}</kbd
                            >
                        </dt>
                        <dd class="text-text-muted">{{ area.label }}</dd>
                    </div>
                </dl>
            </section>

            <p
                v-if="!plainKeys"
                class="text-sm text-text-muted"
                data-test="shortcut-help-off"
            >
                {{ $t('Single-key shortcuts are switched off.') }}
                <Link
                    :href="editProfile()"
                    class="text-text underline underline-offset-2"
                    >{{ $t('Switch them on in your profile settings') }}</Link
                >
            </p>
            <p v-else class="text-xs text-text-muted">
                {{
                    $t(
                        'You can switch the single-key shortcuts off in your profile settings.',
                    )
                }}
            </p>
        </DialogContent>
    </Dialog>
</template>
