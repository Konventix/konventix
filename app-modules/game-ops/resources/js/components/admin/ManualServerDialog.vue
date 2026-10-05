<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import InputError from '@/components/InputError.vue';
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
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { manualServer } from '@/routes/admin/game-ops/sessions';

/**
 * Attach a hand-run server (spec §6.3, D-GOP-05): the fallback when
 * Spawnpoint cannot deliver or is not reachable (staging). The passwords
 * are typed here, posted once and stored encrypted on the deployment; the
 * page never receives them back, and `dontFlash` keeps them out of the old
 * input when the form is refused.
 */
const props = defineProps<{ open: boolean; sessionId: string }>();
/** An address's shape, not a translatable word. */
const hostExample = '10.99.1.5';

const emit = defineEmits<{ 'update:open': [boolean] }>();

const form = useForm<{
    host: string;
    port: number | null;
    rconPassword: string;
    serverPassword: string;
}>({
    host: '',
    port: 27015,
    rconPassword: '',
    serverPassword: '',
});

useUnsavedChanges(() => props.open && form.isDirty);

function submit(): void {
    form.transform((data) => ({
        ...data,
        serverPassword: data.serverPassword || null,
    })).post(manualServer(props.sessionId).url, {
        preserveScroll: true,
        onSuccess: () => {
            form.reset();
            emit('update:open', false);
        },
        onFinish: () => form.reset('rconPassword', 'serverPassword'),
    });
}
</script>

<template>
    <Dialog
        :open="open"
        @update:open="(value: boolean) => emit('update:open', value)"
    >
        <DialogContent>
            <DialogHeader>
                <DialogTitle>{{ $t('Attach a manual server') }}</DialogTitle>
                <DialogDescription>
                    {{
                        $t(
                            'Any server GameOps holds for this match is released, and the match is set up on this one through TMT2.',
                        )
                    }}
                </DialogDescription>
            </DialogHeader>
            <form class="grid gap-4" @submit.prevent="submit">
                <div class="grid gap-2">
                    <Label for="manual-host">{{ $t('Address') }}</Label>
                    <Input
                        id="manual-host"
                        v-model="form.host"
                        autocomplete="off"
                        :placeholder="hostExample"
                        required
                    />
                    <InputError :message="form.errors.host" />
                </div>
                <div class="grid gap-2">
                    <Label for="manual-port">{{ $t('Port') }}</Label>
                    <Input
                        id="manual-port"
                        v-model.number="form.port"
                        type="number"
                        min="1"
                        max="65535"
                        required
                    />
                    <InputError :message="form.errors.port" />
                </div>
                <div class="grid gap-2">
                    <Label for="manual-rcon">{{ $t('RCON password') }}</Label>
                    <Input
                        id="manual-rcon"
                        v-model="form.rconPassword"
                        type="password"
                        autocomplete="new-password"
                        required
                    />
                    <InputError :message="form.errors.rconPassword" />
                </div>
                <div class="grid gap-2">
                    <Label for="manual-server-password">{{
                        $t('Server password (optional)')
                    }}</Label>
                    <Input
                        id="manual-server-password"
                        v-model="form.serverPassword"
                        type="password"
                        autocomplete="new-password"
                    />
                    <InputError :message="form.errors.serverPassword" />
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        @click="emit('update:open', false)"
                    >
                        {{ $t('Cancel') }}
                    </Button>
                    <Button type="submit" :disabled="form.processing">
                        {{ $t('Attach and set up') }}
                    </Button>
                    <span
                        v-if="form.isDirty"
                        role="status"
                        class="text-sm text-warning"
                    >
                        {{ $t('Unsaved changes') }}
                    </span>
                </div>
            </form>
        </DialogContent>
    </Dialog>
</template>
