<script setup lang="ts">
import { Armchair } from '@lucide/vue';

/**
 * The middle of the ticket (#292 §4.5): the scan code in an opaque,
 * fixed-size box so it never scales below scannable — the SVG paints its own
 * white quiet zone, so the box has no padding or colour of its own that a
 * dark theme could turn dark (#813) — the door code under
 * it for a hand-typed fallback, and who it admits as what. `qrSvg` is
 * server-rendered markup of the admission's current token (ADR-0061); the
 * box is `role="img"` named by the door code, since the SVG itself says
 * nothing a screen reader can use. The box sits above the card's holographic
 * sheen (`z-30`, #824) so the code and its quiet zone are never tinted. The
 * collector number (`serialLabel`, "SX32 · Nr. 0042") is printed under the door
 * code. "Admits" is the holder's handle
 * (ADR-0065) — the real name is on the PDF the door reads, not here.
 */
const props = defineProps<{
    qrSvg: string;
    doorCode: string;
    holderUsername: string | null;
    role: string;
    validRange: string;
    seatLabel: string | null;
    checkedIn: boolean;
    serialLabel?: string | null;
}>();
</script>

<template>
    <div
        class="flex flex-col items-center gap-4 p-5 sm:flex-row sm:items-start sm:gap-8"
    >
        <div class="flex flex-col items-center gap-2">
            <div
                role="img"
                :aria-label="
                    $t('Scan code, door code :code', { code: props.doorCode })
                "
                class="relative z-30 size-64 max-w-full shrink-0 overflow-hidden rounded-surfaces-panel [&>svg]:size-full"
                v-html="props.qrSvg"
            />
            <p class="font-mono text-sm tracking-widest text-text">
                {{ props.doorCode }}
            </p>
            <p
                v-if="props.serialLabel"
                class="text-sm font-semibold tracking-wide text-text"
                data-test="ticket-serial"
            >
                {{ props.serialLabel }}
            </p>
        </div>

        <dl class="grid flex-1 grid-cols-[auto_1fr] gap-x-6 gap-y-2 text-sm">
            <dt class="text-text-muted">{{ $t('Admits') }}</dt>
            <dd class="font-medium text-text">
                {{
                    props.holderUsername
                        ? `@${props.holderUsername}`
                        : $t('Unassigned')
                }}
            </dd>
            <dt class="text-text-muted">{{ $t('As') }}</dt>
            <dd class="capitalize">{{ props.role }}</dd>
            <dt class="text-text-muted">{{ $t('Valid') }}</dt>
            <dd>{{ props.validRange }}</dd>
            <dt class="text-text-muted">{{ $t('Seat') }}</dt>
            <dd class="flex items-center gap-1">
                <Armchair class="size-4 text-text-muted" aria-hidden="true" />
                {{ props.seatLabel ?? $t('No seat chosen yet') }}
            </dd>
            <template v-if="props.checkedIn">
                <dt class="text-text-muted">{{ $t('Status') }}</dt>
                <dd>
                    <span
                        class="rounded-controls-pill edge-controls-flat bg-success/15 px-2 py-0.5 text-xs font-medium text-success shadow-controls-flat"
                    >
                        {{ $t('Checked in') }}
                    </span>
                </dd>
            </template>
        </dl>
    </div>
</template>
