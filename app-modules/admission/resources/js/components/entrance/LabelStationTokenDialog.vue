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
 * The token of a new label station, shown once (D-BDG-02). Display only: the
 * page owns whether it is open, drops the token on close and does the copying.
 */
defineProps<{
    open: boolean;
    issued: Konventix.Admission.Data.IssuedLabelStationData | null;
    copied: string | null;
}>();

const emit = defineEmits<{ close: []; copy: [token: string] }>();
</script>

<template>
    <Dialog
        :open="open"
        @update:open="(value: boolean) => !value && emit('close')"
    >
        <DialogContent v-if="issued">
            <DialogHeader>
                <DialogTitle>
                    {{ $t('Token for :device', { device: issued.label }) }}
                </DialogTitle>
                <DialogDescription>
                    {{
                        $t(
                            'Put this token and the address below into the station’s configuration. It is shown only once: closing this window loses it for good.',
                        )
                    }}
                </DialogDescription>
            </DialogHeader>

            <div v-if="issued.apiBase" class="grid gap-2">
                <Label for="station-api-base">{{ $t('Address') }}</Label>
                <Input
                    id="station-api-base"
                    :model-value="issued.apiBase"
                    readonly
                    class="font-mono text-xs"
                    @focus="($event.target as HTMLInputElement).select()"
                />
            </div>

            <div class="grid gap-2">
                <Label for="station-token">{{ $t('Token') }}</Label>
                <Input
                    id="station-token"
                    :model-value="issued.token"
                    readonly
                    class="font-mono text-xs"
                    data-test="station-token"
                    @focus="($event.target as HTMLInputElement).select()"
                />
            </div>

            <div class="flex items-center gap-3">
                <Button
                    type="button"
                    variant="secondary"
                    @click="emit('copy', issued.token)"
                >
                    <component
                        :is="copied === 'token' ? Check : Copy"
                        class="size-4"
                    />
                    {{ copied === 'token' ? $t('Copied') : $t('Copy token') }}
                </Button>
                <Button type="button" @click="emit('close')">
                    {{ $t('Done') }}
                </Button>
            </div>
        </DialogContent>
    </Dialog>
</template>
