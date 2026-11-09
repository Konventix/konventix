<script setup lang="ts">
import { Link, useForm } from '@inertiajs/vue3';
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
import { NativeSelect } from '@/components/ui/native-select';
import { useConsoleSelection } from '@/composables/useConsoleSelection';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { preselectBrandId } from '@/lib/selectionFilters';
import {
    chat as chatServer,
    store as storeServer,
    update as updateServer,
} from '@/routes/admin/game-ops/servers';
import ClientVersionField from './ClientVersionField.vue';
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
type EventOption = Konventix.GameOps.Data.ServerEventOptionData;

const props = defineProps<{
    open: boolean;
    /** The server being edited; `null` creates one. */
    server: ServerRow | null;
    brands: { id: string; name: string }[];
    games: GameOption[];
    events: EventOption[];
}>();

const emit = defineEmits<{ 'update:open': [boolean] }>();

const selection = useConsoleSelection();

function seed() {
    return {
        brand_id:
            props.server?.brandId ??
            preselectBrandId(props.brands, selection.value?.brandId),
        name: props.server?.name ?? '',
        kind: (props.server?.kind ?? 'cs2') as string,
        gameId: props.server?.gameId ?? '',
        host: props.server?.host ?? '',
        port: props.server?.port ?? 27015,
        tvPort: (props.server?.tvPort ?? '') as number | '',
        rconPort: (props.server?.rconPort ?? 25575) as number | '',
        eventIds: [...(props.server?.eventIds ?? [])] as string[],
        isVisible: props.server?.isVisible ?? false,
        // "Server chat (fun server)" (D-GOP-27): CS2 only, off by default.
        isFunServer: props.server?.isFunServer ?? false,
        // Set through the API only (the chat's competition, D-GOP-22): the
        // dialog carries it back unchanged so a save here never drops it.
        competitionId: props.server?.competitionId ?? null,
        clientVersionMode: (props.server?.clientVersionMode ?? 'game') as
            'game' | 'latest' | 'specific',
        clientVersion: props.server?.clientVersion ?? '',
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

// What "like the game" means for the chosen game, for the select's label.
const gameVersion = computed(
    () =>
        brandGames.value.find((game) => game.id === form.gameId)
            ?.clientVersion ?? null,
);

const isMinecraft = computed(() => form.kind === 'minecraft_java');

const brandEvents = computed(() =>
    props.events.filter((event) => event.brandId === form.brand_id),
);

// A changed brand drops events it does not have.
watch(
    () => form.brand_id,
    () => {
        form.eventIds = form.eventIds.filter((id) =>
            brandEvents.value.some((event) => event.id === id),
        );
    },
);

// Switching the kind of a server nobody has typed a port into yet moves the
// port to that game's default.
watch(
    () => form.kind,
    (kind, before) => {
        const defaults: Record<string, number> = {
            cs2: 27015,
            minecraft_java: 25565,
        };

        if (Number(form.port) === defaults[before]) {
            form.port = defaults[kind];
        }
    },
);

function toggleEvent(id: string, on: boolean): void {
    form.eventIds = on
        ? [...form.eventIds, id]
        : form.eventIds.filter((eventId) => eventId !== id);
}

const endpointMoved = computed(
    () =>
        props.server !== null &&
        (props.server.rconPasswordSet || props.server.serverPasswordSet) &&
        (form.host.trim().toLowerCase() !== props.server.host.toLowerCase() ||
            // A Minecraft server's RCON runs on its own port, so the game
            // port alone keeps the password (#763); CS2 has RCON on it.
            (isMinecraft.value
                ? Number(form.rconPort) !== (props.server.rconPort ?? 25575)
                : Number(form.port) !== props.server.port)),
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
        clientVersion:
            data.clientVersionMode === 'specific'
                ? data.clientVersion.trim() || null
                : null,
        tvPort:
            data.kind === 'minecraft_java' || data.tvPort === ''
                ? null
                : data.tvPort,
        rconPort:
            data.kind !== 'minecraft_java' || data.rconPort === ''
                ? null
                : data.rconPort,
        isFunServer: data.kind === 'cs2' && data.isFunServer,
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
        <DialogContent>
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
                    <NativeSelect
                        id="static-server-brand"
                        v-model="form.brand_id"
                    >
                        <option
                            v-for="brand in brands"
                            :key="brand.id"
                            :value="brand.id"
                        >
                            {{ brand.name }}
                        </option>
                    </NativeSelect>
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
                    <Label for="static-server-kind">{{ $t('Type') }}</Label>
                    <NativeSelect id="static-server-kind" v-model="form.kind">
                        <option value="cs2">
                            {{ $t('Counter-Strike 2') }}
                        </option>
                        <option value="minecraft_java">
                            {{ $t('Minecraft Java') }}
                        </option>
                    </NativeSelect>
                    <InputError :message="form.errors.kind" />
                </div>
                <div class="grid gap-2">
                    <Label for="static-server-game">{{ $t('Game') }}</Label>
                    <NativeSelect id="static-server-game" v-model="form.gameId">
                        <option value="">{{ $t('Any game') }}</option>
                        <option
                            v-for="game in brandGames"
                            :key="game.id"
                            :value="game.id"
                        >
                            {{ game.name }}
                        </option>
                    </NativeSelect>
                    <InputError :message="form.errors.gameId" />
                </div>
                <ClientVersionField
                    id="static-server-client-version"
                    v-model:mode="form.clientVersionMode"
                    v-model:version="form.clientVersion"
                    allow-game
                    :game-version="gameVersion"
                    :error="form.errors.clientVersion"
                />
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
                    <div v-if="isMinecraft" class="grid gap-2">
                        <Label for="static-server-rcon-port">{{
                            $t('RCON port')
                        }}</Label>
                        <Input
                            id="static-server-rcon-port"
                            v-model.number="form.rconPort"
                            type="number"
                            min="1"
                            max="65535"
                        />
                        <InputError :message="form.errors.rconPort" />
                    </div>
                    <div v-else class="grid gap-2">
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
                    v-if="!isMinecraft"
                    id="static-server-password"
                    v-model="form.serverPassword"
                    :label="$t('Server password (optional)')"
                    :is-set="server?.serverPasswordSet ?? false"
                    :error="form.errors.serverPassword"
                />
                <div
                    v-if="!isMinecraft && server?.serverPasswordSet"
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
                <fieldset class="grid gap-2">
                    <legend class="text-sm font-medium">
                        {{ $t('Events') }}
                    </legend>
                    <p class="text-sm text-muted-foreground">
                        {{
                            $t(
                                'Ticket holders of these events see the server with its join link. A server without an event is console-only.',
                            )
                        }}
                    </p>
                    <p
                        v-if="brandEvents.length === 0"
                        class="text-sm text-muted-foreground"
                    >
                        {{ $t('This brand has no events yet.') }}
                    </p>
                    <div
                        v-for="event in brandEvents"
                        :key="event.id"
                        class="flex items-start gap-2"
                    >
                        <Checkbox
                            :id="`static-server-event-${event.id}`"
                            class="mt-0.5"
                            :model-value="form.eventIds.includes(event.id)"
                            @update:model-value="
                                (value: boolean | 'indeterminate') =>
                                    toggleEvent(event.id, value === true)
                            "
                        />
                        <Label
                            :for="`static-server-event-${event.id}`"
                            class="text-sm font-normal"
                            >{{ event.name }}</Label
                        >
                    </div>
                    <InputError :message="form.errors.eventIds" />
                </fieldset>
                <div class="flex items-start gap-2">
                    <Checkbox
                        id="static-server-visible"
                        class="mt-0.5"
                        :model-value="form.isVisible"
                        @update:model-value="
                            (value: boolean | 'indeterminate') =>
                                (form.isVisible = value === true)
                        "
                    />
                    <Label
                        for="static-server-visible"
                        class="text-sm font-normal"
                        >{{ $t('Visible to players') }}</Label
                    >
                </div>
                <div v-if="!isMinecraft" class="grid gap-1">
                    <div class="flex items-start gap-2">
                        <Checkbox
                            id="static-server-fun"
                            class="mt-0.5"
                            :model-value="form.isFunServer"
                            data-test="fun-server"
                            @update:model-value="
                                (value: boolean | 'indeterminate') =>
                                    (form.isFunServer = value === true)
                            "
                        />
                        <Label
                            for="static-server-fun"
                            class="text-sm font-normal"
                            >{{ $t('Server chat (fun server)') }}</Label
                        >
                    </div>
                    <p class="pl-6 text-sm text-text-muted">
                        {{
                            $t(
                                "Konventix reads the server's own chat outside matches. A fun server is never offered to the tournament desk, so TMT2 never manages it. It needs an RCON password.",
                            )
                        }}
                    </p>
                    <InputError :message="form.errors.isFunServer" />
                </div>
                <p
                    v-if="server !== null"
                    class="text-sm text-text-muted"
                    data-test="chat-setup"
                >
                    {{
                        isMinecraft
                            ? $t(
                                  "The chat plugin's token and the server's chat are on its chat page.",
                              )
                            : $t(
                                  'The chat of matches played on this server and, for a fun server, its own chat are on its chat page.',
                              )
                    }}
                    <Link
                        :href="chatServer(server.id).url"
                        class="underline underline-offset-4"
                        >{{ $t('Open the chat page') }}</Link
                    >
                </p>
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
