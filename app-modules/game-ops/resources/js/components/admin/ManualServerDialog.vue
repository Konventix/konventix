<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, watch } from 'vue';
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
import { useFormField } from '@/composables/useFormField';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { manualServer } from '@/routes/admin/game-ops/sessions';
import type { ManualServerMode } from '../../lib/manualServerMode';
import { effectiveMode, startMode } from '../../lib/manualServerMode';

/**
 * Attach a hand-run server (spec §6.3, D-GOP-05): the fallback when
 * Spawnpoint cannot deliver or is not reachable (staging). Two ways in
 * (spec B12): pick one of the brand's catalogue servers — only its id is
 * posted, the address and passwords are copied server-side — or type the
 * details. Typed passwords are posted once and stored encrypted on the
 * deployment; the page never receives any back, and `dontFlash` keeps them
 * out of the old input when the form is refused.
 */
type ServerOption = Konventix.GameOps.Data.StaticServerOptionData;

const props = defineProps<{
    open: boolean;
    sessionId: string;
    staticServers: ServerOption[];
}>();
/** An address's shape, not a translatable word. */
const hostExample = '10.99.1.5';

const emit = defineEmits<{ 'update:open': [boolean] }>();

const chosenMode = ref<ManualServerMode>(startMode(props.staticServers.length));

/** What is rendered: the catalogue needs servers to pick from. */
const mode = computed(() =>
    effectiveMode(chosenMode.value, props.staticServers.length),
);

watch(
    () => props.open,
    (open) => {
        if (open) {
            chosenMode.value = startMode(props.staticServers.length);
        }
    },
);

const catalogueField = useFormField('catalogue', { scope: 'manual' });

const pick = useForm({ staticServerId: '' });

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

useUnsavedChanges(() => props.open && (form.isDirty || pick.isDirty));

/** A server that cannot be picked says why, in words. */
function optionLabel(option: ServerOption): string {
    const base = `${option.name} (${option.address})`;

    if (option.inUse) {
        return `${base} — ${trans('In use by :match', { match: option.inUseBy ?? '' })}`;
    }

    if (!option.hasRconPassword) {
        return `${base} — ${trans('No RCON password stored')}`;
    }

    return base;
}

function submitPick(): void {
    pick.post(manualServer(props.sessionId).url, {
        preserveScroll: true,
        onSuccess: () => {
            pick.reset();
            emit('update:open', false);
        },
    });
}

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

            <div
                v-if="staticServers.length > 0"
                class="flex flex-wrap gap-2"
                role="group"
                :aria-label="$t('Server source')"
                data-test="manual-server-mode"
            >
                <Button
                    type="button"
                    size="sm"
                    :variant="mode === 'catalogue' ? 'default' : 'outline'"
                    :aria-pressed="mode === 'catalogue'"
                    @click="chosenMode = 'catalogue'"
                >
                    {{ $t('From catalogue') }}
                </Button>
                <Button
                    type="button"
                    size="sm"
                    :variant="mode === 'details' ? 'default' : 'outline'"
                    :aria-pressed="mode === 'details'"
                    @click="chosenMode = 'details'"
                >
                    {{ $t('Enter details') }}
                </Button>
            </div>

            <form
                v-if="mode === 'catalogue'"
                class="grid gap-4"
                data-test="manual-server-catalogue"
                @submit.prevent="submitPick"
            >
                <div class="grid gap-2">
                    <Label :for="catalogueField.id">{{
                        $t('Catalogue server')
                    }}</Label>
                    <select
                        v-bind="
                            catalogueField.inputAttrs(
                                pick.errors.staticServerId,
                            )
                        "
                        v-model="pick.staticServerId"
                        class="h-9 rounded-md border border-border bg-surface px-3 text-sm"
                        required
                    >
                        <option value="" disabled>
                            {{ $t('Choose a server…') }}
                        </option>
                        <option
                            v-for="option in staticServers"
                            :key="option.id"
                            :value="option.id"
                            :disabled="option.inUse || !option.hasRconPassword"
                        >
                            {{ optionLabel(option) }}
                        </option>
                    </select>
                    <InputError
                        :id="catalogueField.errorId"
                        :message="pick.errors.staticServerId"
                    />
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        @click="emit('update:open', false)"
                    >
                        {{ $t('Cancel') }}
                    </Button>
                    <Button
                        type="submit"
                        :disabled="
                            pick.processing || pick.staticServerId === ''
                        "
                    >
                        {{ $t('Attach and set up') }}
                    </Button>
                </div>
            </form>

            <form v-else class="grid gap-4" @submit.prevent="submit">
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
