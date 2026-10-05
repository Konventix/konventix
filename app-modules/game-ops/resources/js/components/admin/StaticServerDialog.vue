<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useConsoleSelection } from '@/composables/useConsoleSelection';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { preselectBrandId } from '@/lib/selectionFilters';
import {
    store as storeServer,
    update as updateServer,
} from '@/routes/admin/game-ops/servers';
import SecretField from './SecretField.vue';

/**
 * Create or edit one catalogue server (spec B12). The RCON and join
 * passwords are write-only: the fields start empty whatever is stored, an
 * empty field keeps the stored value, and a stored one can be removed with
 * its checkbox. A moved address clears a blank secret on save
 * (`SaveStaticServer`), so the form says so before the operator presses Save.
 */
type ServerRow = Konventix.GameOps.Data.StaticServerRowData;
type GameOption = Konventix.GameOps.Data.GameOptionData;

const props = defineProps<{
    open: boolean;
    /** The server being edited; `null` creates one. */
    server: ServerRow | null;
    brands: { id: string; name: string }[];
    games: GameOption[];
}>();

const emit = defineEmits<{ 'update:open': [boolean] }>();

const selection = useConsoleSelection();

function seed() {
    return {
        brand_id:
            props.server?.brandId ??
            preselectBrandId(props.brands, selection.value?.brandId),
        name: props.server?.name ?? '',
        gameId: props.server?.gameId ?? '',
        host: props.server?.host ?? '',
        port: props.server?.port ?? 27015,
        tvPort: (props.server?.tvPort ?? '') as number | '',
        rconPassword: '',
        serverPassword: '',
        clearRconPassword: false,
        clearServerPassword: false,
        notes: props.server?.notes ?? '',
    };
}

const form = useForm(seed());

watch(
    () => [props.open, props.server?.id] as const,
    ([open]) => {
        if (open) {
            form.defaults(seed());
            form.reset();
            form.clearErrors();
        }
    },
);

useUnsavedChanges(() => props.open && form.isDirty);

const brandGames = computed(() =>
    props.games.filter((game) => game.brandId === form.brand_id),
);

// A game belongs to one brand: a changed brand empties a game choice the new
// brand does not have (the seed of an edit keeps its own).
watch(
    () => form.brand_id,
    () => {
        if (
            form.gameId !== '' &&
            !brandGames.value.some((game) => game.id === form.gameId)
        ) {
            form.gameId = '';
        }
    },
);

const endpointMoved = computed(
    () =>
        props.server !== null &&
        (props.server.rconPasswordSet || props.server.serverPasswordSet) &&
        (form.host.trim().toLowerCase() !== props.server.host.toLowerCase() ||
            Number(form.port) !== props.server.port),
);

function submit(): void {
    const options = {
        preserveScroll: true,
        onSuccess: () => emit('update:open', false),
        onFinish: () =>
            form.reset(
                'rconPassword',
                'serverPassword',
                'clearRconPassword',
                'clearServerPassword',
            ),
    };

    form.transform((data) => ({
        ...data,
        gameId: data.gameId || null,
        tvPort: data.tvPort === '' ? null : data.tvPort,
        rconPassword: data.rconPassword || null,
        serverPassword: data.serverPassword || null,
        notes: data.notes || null,
    }));

    if (props.server === null) {
        form.post(storeServer().url, options);
    } else {
        form.put(updateServer(props.server.id).url, options);
    }
}
</script>

<template>
    <Dialog
        :open="open"
        @update:open="(value: boolean) => emit('update:open', value)"
    >
        <DialogContent class="max-h-[85vh] overflow-y-auto">
            <DialogHeader>
                <DialogTitle>{{
                    server === null ? $t('New server') : $t('Edit server')
                }}</DialogTitle>
                <DialogDescription>
                    {{
                        $t(
                            "The passwords are stored encrypted and never shown again. The desk's picker copies them onto the match's server without showing them.",
                        )
                    }}
                </DialogDescription>
            </DialogHeader>
            <form class="grid gap-4" @submit.prevent="submit">
                <div v-if="server === null" class="grid gap-2">
                    <Label for="static-server-brand">{{ $t('Brand') }}</Label>
                    <select
                        id="static-server-brand"
                        v-model="form.brand_id"
                        class="h-9 rounded-md border border-border bg-surface px-3 text-sm"
                    >
                        <option
                            v-for="brand in brands"
                            :key="brand.id"
                            :value="brand.id"
                        >
                            {{ brand.name }}
                        </option>
                    </select>
                    <InputError :message="form.errors.brand_id" />
                </div>
                <div class="grid gap-2">
                    <Label for="static-server-name">{{ $t('Name') }}</Label>
                    <Input
                        id="static-server-name"
                        v-model="form.name"
                        autocomplete="off"
                        required
                    />
                    <InputError :message="form.errors.name" />
                </div>
                <div class="grid gap-2">
                    <Label for="static-server-game">{{ $t('Game') }}</Label>
                    <select
                        id="static-server-game"
                        v-model="form.gameId"
                        class="h-9 rounded-md border border-border bg-surface px-3 text-sm"
                    >
                        <option value="">{{ $t('Any game') }}</option>
                        <option
                            v-for="game in brandGames"
                            :key="game.id"
                            :value="game.id"
                        >
                            {{ game.name }}
                        </option>
                    </select>
                    <InputError :message="form.errors.gameId" />
                </div>
                <div class="grid gap-2">
                    <Label for="static-server-host">{{ $t('Address') }}</Label>
                    <Input
                        id="static-server-host"
                        v-model="form.host"
                        autocomplete="off"
                        required
                    />
                    <InputError :message="form.errors.host" />
                </div>
                <div class="grid grid-cols-2 gap-4">
                    <div class="grid gap-2">
                        <Label for="static-server-port">{{ $t('Port') }}</Label>
                        <Input
                            id="static-server-port"
                            v-model.number="form.port"
                            type="number"
                            min="1"
                            max="65535"
                            required
                        />
                        <InputError :message="form.errors.port" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="static-server-tv-port">{{
                            $t('Spectator (TV) port')
                        }}</Label>
                        <Input
                            id="static-server-tv-port"
                            v-model.number="form.tvPort"
                            type="number"
                            min="1"
                            max="65535"
                        />
                        <InputError :message="form.errors.tvPort" />
                    </div>
                </div>
                <p
                    role="status"
                    class="text-sm text-warning empty:sr-only"
                    data-test="endpoint-moved"
                >
                    <template v-if="endpointMoved">{{
                        $t(
                            'Changing the address clears the stored passwords unless you type them in again.',
                        )
                    }}</template>
                </p>
                <SecretField
                    id="static-server-rcon"
                    v-model="form.rconPassword"
                    :label="$t('RCON password')"
                    :is-set="server?.rconPasswordSet ?? false"
                    :error="form.errors.rconPassword"
                />
                <div
                    v-if="server?.rconPasswordSet"
                    class="flex items-start gap-2"
                >
                    <Checkbox
                        id="static-server-clear-rcon"
                        class="mt-0.5"
                        :model-value="form.clearRconPassword"
                        @update:model-value="
                            (value: boolean | 'indeterminate') =>
                                (form.clearRconPassword = value === true)
                        "
                    />
                    <Label
                        for="static-server-clear-rcon"
                        class="text-sm font-normal"
                        >{{ $t('Remove the stored RCON password') }}</Label
                    >
                </div>
                <SecretField
                    id="static-server-password"
                    v-model="form.serverPassword"
                    :label="$t('Server password (optional)')"
                    :is-set="server?.serverPasswordSet ?? false"
                    :error="form.errors.serverPassword"
                />
                <div
                    v-if="server?.serverPasswordSet"
                    class="flex items-start gap-2"
                >
                    <Checkbox
                        id="static-server-clear-password"
                        class="mt-0.5"
                        :model-value="form.clearServerPassword"
                        @update:model-value="
                            (value: boolean | 'indeterminate') =>
                                (form.clearServerPassword = value === true)
                        "
                    />
                    <Label
                        for="static-server-clear-password"
                        class="text-sm font-normal"
                        >{{ $t('Remove the stored server password') }}</Label
                    >
                </div>
                <div class="grid gap-2">
                    <Label for="static-server-notes">{{ $t('Notes') }}</Label>
                    <Input
                        id="static-server-notes"
                        v-model="form.notes"
                        autocomplete="off"
                    />
                    <InputError :message="form.errors.notes" />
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
                        {{ $t('Save') }}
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
