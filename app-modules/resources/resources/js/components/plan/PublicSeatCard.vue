<script setup lang="ts">
import { X } from '@lucide/vue';
import { useMediaQuery } from '@vueuse/core';
import { PopoverAnchor, PopoverClose } from 'reka-ui';
import { computed, ref, watch } from 'vue';
import { Popover, PopoverContent } from '@/components/ui/popover';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import PublicSeatCardBody from './PublicSeatCardBody.vue';
import type { SeatCard } from './publicSeatplan';

/**
 * The card a click or tap on a place of the public seat plan opens (D-RES-16,
 * ADR-0093): its label and category, its state, who has it, the row ticket it
 * belongs to and the way to the occupant's profile. `card` is the content (null
 * closes it), `anchor` the element it belongs to — the place on the plan, or a
 * row of the list — and `profileUrl` the link already resolved for this viewer.
 *
 * Wide screens get a popover anchored at the place; below the `sm` breakpoint
 * (640 px) it is a bottom sheet, which the thumb reaches and which does not
 * cover the place being asked about from above. Both close on Escape, on the
 * close button and on a press outside, and both give the focus **back to the
 * element they were opened from** — reka would otherwise look for a trigger
 * that does not exist here and drop the focus on the page — so a keyboard user
 * who opened the card from a place is on that place again.
 *
 * The content outlives the card for as long as the leaving animation runs: it
 * is the last non-null `card`, not a blank.
 */
const props = defineProps<{
    card: SeatCard | null;
    anchor: Element | null;
    profileUrl: string | null;
}>();

const emit = defineEmits<{ close: [] }>();

const wide = useMediaQuery('(min-width: 640px)');
const open = computed(() => props.card !== null);

const shown = ref<SeatCard | null>(props.card);
const returnTo = ref<Element | null>(props.anchor);

watch(
    () => props.card,
    (card) => {
        if (card !== null) {
            shown.value = card;
        }
    },
);
watch(
    () => props.anchor,
    (anchor) => {
        if (anchor !== null) {
            returnTo.value = anchor;
        }
    },
);

function onOpenChange(next: boolean): void {
    if (!next) {
        emit('close');
    }
}

function giveFocusBack(event: Event): void {
    event.preventDefault();

    const target = returnTo.value as HTMLElement | SVGElement | null;

    if (target !== null && target.isConnected) {
        target.focus();
    }
}
</script>

<template>
    <Popover v-if="wide" :open="open" @update:open="onOpenChange">
        <PopoverAnchor v-if="returnTo" :reference="returnTo" class="hidden" />
        <PopoverContent
            v-if="shown"
            side="bottom"
            align="center"
            class="w-80 max-w-[calc(100vw-2rem)]"
            :aria-label="shown.label"
            data-seat-card
            data-seat-card-layout="popover"
            @close-auto-focus="giveFocusBack"
        >
            <div class="flex items-start justify-between gap-3">
                <div class="flex min-w-0 flex-col gap-0.5">
                    <h2 class="text-base font-semibold break-words text-text">
                        {{ shown.label }}
                    </h2>
                    <p v-if="shown.category" class="text-sm text-text-muted">
                        {{ shown.category }}
                    </p>
                </div>
                <PopoverClose
                    class="-mt-2 -mr-2 inline-flex size-11 shrink-0 items-center justify-center rounded-controls text-text-muted hover:text-text focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none"
                >
                    <X class="size-4" aria-hidden="true" />
                    <span class="sr-only">{{ $t('Close') }}</span>
                </PopoverClose>
            </div>
            <PublicSeatCardBody
                class="mt-3"
                :card="shown"
                :profile-url="profileUrl"
            />
        </PopoverContent>
    </Popover>

    <Sheet v-else :open="open" @update:open="onOpenChange">
        <SheetContent
            v-if="shown"
            side="bottom"
            class="max-h-[85dvh] gap-0 overflow-y-auto pb-6"
            data-seat-card
            data-seat-card-layout="sheet"
            @close-auto-focus="giveFocusBack"
        >
            <SheetHeader>
                <SheetTitle class="break-words">{{ shown.label }}</SheetTitle>
                <p v-if="shown.category" class="text-sm text-text-muted">
                    {{ shown.category }}
                </p>
                <SheetDescription class="sr-only">
                    {{ $t('Details of this place') }}
                </SheetDescription>
            </SheetHeader>
            <PublicSeatCardBody
                class="px-4"
                :card="shown"
                :profile-url="profileUrl"
            />
        </SheetContent>
    </Sheet>
</template>
