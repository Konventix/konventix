<script setup lang="ts">
import { Smile, X } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { defineAsyncComponent, defineComponent, h, ref } from 'vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import { emojiFromSelection, pickerTheme } from '@/lib/statusEmoji';
import type { EmojiSelection } from '@/lib/statusEmoji';

/**
 * The status emoji control (#110): a read-only field that is submitted with
 * the profile form, a button that opens the picker in a popover (Escape
 * closes it and returns focus to the button — reka's popover does both), and
 * a clear button. The picker is imported lazily inside the popover, so the
 * server render never touches the package and the page ships it only when
 * somebody opens it. `id`, `aria-invalid` and `aria-describedby` from the
 * form's field wiring land on the read-only input.
 */
defineOptions({ inheritAttrs: false });

const props = defineProps<{ name: string; defaultValue: string }>();

// A chunk that cannot be fetched (offline, a stale deploy) must say so inside
// the popover instead of leaving it empty; the field keeps working without it.
const PickerLoading = defineComponent({
    setup: () => () =>
        h(
            'p',
            { class: 'p-3 text-sm text-muted-foreground', role: 'status' },
            trans('Loading…'),
        ),
});
const PickerFailed = defineComponent({
    setup: () => () =>
        h(
            'p',
            { class: 'max-w-64 p-3 text-sm text-destructive', role: 'alert' },
            trans(
                'The emoji picker could not be loaded. Check your connection and try again.',
            ),
        ),
});

const EmojiPickerPanel = defineAsyncComponent({
    loader: () => import('./EmojiPickerPanel.vue'),
    loadingComponent: PickerLoading,
    errorComponent: PickerFailed,
    delay: 150,
});

const emoji = ref(props.defaultValue);
const open = ref(false);
const theme = ref<'light' | 'dark'>('light');

function onOpen(next: boolean): void {
    if (next) {
        theme.value = pickerTheme(document.documentElement);
    }

    open.value = next;
}

function choose(selection: EmojiSelection): void {
    const picked = emojiFromSelection(selection);

    if (picked !== null) {
        emoji.value = picked;
        open.value = false;
    }
}
</script>

<template>
    <div class="flex items-center gap-2">
        <Input
            v-bind="$attrs"
            v-model="emoji"
            :name="name"
            class="w-24 text-center text-lg"
            readonly
        />
        <Popover :open="open" @update:open="onOpen">
            <PopoverTrigger as-child>
                <Button
                    type="button"
                    variant="outline"
                    size="icon"
                    :aria-label="$t('Choose status emoji')"
                    :aria-expanded="open"
                >
                    <Smile class="size-4" aria-hidden="true" />
                </Button>
            </PopoverTrigger>
            <PopoverContent class="w-auto p-0" align="start">
                <EmojiPickerPanel :theme="theme" @select="choose" />
            </PopoverContent>
        </Popover>
        <Button
            v-if="emoji !== ''"
            type="button"
            variant="ghost"
            size="icon"
            :aria-label="$t('Clear status emoji')"
            @click="emoji = ''"
        >
            <X class="size-4" aria-hidden="true" />
        </Button>
    </div>
</template>
