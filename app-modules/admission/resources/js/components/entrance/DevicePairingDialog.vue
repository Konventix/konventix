<script setup lang="ts">
import { Check, Copy } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

/**
 * The pairing code of a new device, shown once (D-ENT-01). Display only: the
 * page owns whether it is open, drops the token on close and does the copying.
 */
defineProps<{
    open: boolean;
    issued: Konventix.Admission.Data.IssuedDevicePairingData | null;
    copied: boolean;
}>();

const emit = defineEmits<{ close: []; copy: [link: string] }>();
</script>

<template>
    <Dialog
        :open="open"
        @update:open="(value: boolean) => !value && emit('close')"
    >
        <DialogContent v-if="issued">
            <DialogHeader>
                <DialogTitle>
                    {{ $t('Pair :device', { device: issued.label }) }}
                </DialogTitle>
                <DialogDescription>
                    {{
                        $t(
                            'Scan this code with the tablet’s camera app. It is shown only once: closing this window loses it for good.',
                        )
                    }}
                </DialogDescription>
            </DialogHeader>

            <!-- Server-rendered SVG from bacon/bacon-qr-code, not user input. -->
            <div
                v-if="issued.qrSvg"
                class="mx-auto w-64 max-w-full rounded-lg bg-surface p-2 [&>svg]:size-full"
                role="img"
                :aria-label="
                    $t('Pairing code for :device', { device: issued.label })
                "
                data-test="pairing-qr"
                v-html="issued.qrSvg"
            />
            <p
                v-else
                class="text-sm text-text-muted"
                data-test="pairing-no-host"
            >
                {{
                    $t(
                        'This brand has no domain yet, so there is no pairing link. Paste the device code into the door app instead.',
                    )
                }}
            </p>

            <div class="grid gap-2">
                <Label for="pairing-token">{{ $t('Device code') }}</Label>
                <Input
                    id="pairing-token"
                    :model-value="issued.token"
                    readonly
                    class="font-mono text-xs"
                    @focus="($event.target as HTMLInputElement).select()"
                />
            </div>

            <div class="flex items-center gap-3">
                <Button
                    v-if="issued.pairUrl"
                    type="button"
                    variant="secondary"
                    @click="emit('copy', issued.pairUrl)"
                >
                    <component :is="copied ? Check : Copy" class="size-4" />
                    {{ copied ? $t('Copied') : $t('Copy link') }}
                </Button>
                <Button type="button" @click="emit('close')">
                    {{ $t('Done') }}
                </Button>
            </div>
        </DialogContent>
    </Dialog>
</template>
