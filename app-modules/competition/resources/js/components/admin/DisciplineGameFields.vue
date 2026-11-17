<script setup lang="ts">
import { X } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';

/**
 * A video-game discipline's game, mode and map pool (ADR-0062, GameOps
 * design §9.1). The games come from Competition's copy of GameOps'
 * catalogue; a brand without GameOps has none, which is a correct empty
 * state. A game id typed by hand before the picker existed stays selected
 * as "unknown". Picking a mode suggests its team size — the parent decides
 * whether to take it (a frozen team size is not touched).
 */
type Option = Konventix.Competition.Data.GameCatalogueOptionData;

const gameId = defineModel<string>('gameId', { required: true });
const gameMode = defineModel<string | null>('gameMode', { required: true });
const mapPool = defineModel<string[]>('mapPool', { required: true });

const props = defineProps<{
    catalogue: Option[];
    errors: Partial<Record<string, string>>;
}>();

const emit = defineEmits<{ suggestTeamSize: [size: number] }>();

// A map name, not prose: the same in every language.
const mapPlaceholder = 'de_mirage';
const newMap = ref('');

const selectedGame = computed<Option | null>(
    () => props.catalogue.find((game) => game.id === gameId.value) ?? null,
);
// A mode whose capabilities ask for no maps runs no veto, so it has no map
// pool (#773; the capability, not the engine string, A2 #780).
function needsMapPool(key: string | null): boolean {
    return (
        selectedGame.value?.modes.find((mode) => mode.key === key)?.capabilities
            .maps === 'pool_at_least_best_of'
    );
}

const showMapPool = computed(
    () => gameMode.value !== null && needsMapPool(gameMode.value),
);
const unknownGame = computed(
    () => gameId.value !== '' && selectedGame.value === null,
);

watch(gameId, () => {
    if (
        !selectedGame.value?.modes.some((mode) => mode.key === gameMode.value)
    ) {
        gameMode.value = null;
        mapPool.value = [];
    }
});

const modeKey = computed<string | null>({
    get: () => gameMode.value,
    set: (key) => {
        gameMode.value = key;

        if (key === null) {
            mapPool.value = [];
        }

        if (!needsMapPool(key)) {
            mapPool.value = [];
        }

        const mode = selectedGame.value?.modes.find((m) => m.key === key);

        if (mode) {
            emit('suggestTeamSize', mode.teamSize);
        }
    },
});

function addMap(): void {
    const map = newMap.value.trim();

    if (map !== '' && !mapPool.value.includes(map)) {
        mapPool.value = [...mapPool.value, map];
    }

    newMap.value = '';
}

function removeMap(map: string): void {
    mapPool.value = mapPool.value.filter((entry) => entry !== map);
}

const mapErrors = computed(() =>
    Object.entries(props.errors)
        .filter(([key]) => key === 'mapPool' || key.startsWith('mapPool.'))
        .map(([, message]) => message)
        .filter((message): message is string => message !== undefined),
);
</script>

<template>
    <div class="flex flex-col gap-4">
        <div class="grid gap-2">
            <Label for="discipline-game">{{ $t('Game') }}</Label>
            <NativeSelect id="discipline-game" v-model="gameId">
                <option value="">{{ $t('No game') }}</option>
                <option
                    v-for="game in props.catalogue"
                    :key="game.id"
                    :value="game.id"
                >
                    {{
                        game.retired
                            ? $t(':name (retired)', { name: game.name })
                            : game.name
                    }}
                </option>
                <option v-if="unknownGame" :value="gameId">
                    {{ $t('Unknown game (:id)', { id: gameId }) }}
                </option>
            </NativeSelect>
            <p class="text-xs text-text-muted">
                {{
                    $t(
                        'Games come from GameOps. A brand without GameOps has none to pick.',
                    )
                }}
            </p>
            <InputError :message="props.errors.gameId" />
        </div>

        <div v-if="selectedGame" class="grid gap-2">
            <Label for="discipline-game-mode">{{ $t('Game mode') }}</Label>
            <NativeSelect id="discipline-game-mode" v-model="modeKey">
                <option :value="null">{{ $t('No mode') }}</option>
                <option
                    v-for="mode in selectedGame.modes"
                    :key="mode.key"
                    :value="mode.key"
                >
                    {{ mode.name }}
                </option>
            </NativeSelect>
            <p class="text-xs text-text-muted">
                {{ $t('Picking a mode suggests its team size.') }}
            </p>
            <InputError :message="props.errors.gameMode" />
        </div>

        <div v-if="showMapPool" class="grid gap-2">
            <Label for="discipline-new-map">{{ $t('Map pool') }}</Label>
            <ul class="flex flex-wrap gap-2" data-test="map-pool">
                <li
                    v-for="map in mapPool"
                    :key="map"
                    class="inline-flex items-center gap-1 rounded-full bg-surface-muted px-2 py-0.5 text-sm"
                >
                    {{ map }}
                    <button
                        type="button"
                        class="rounded-full p-0.5 hover:bg-surface"
                        :aria-label="$t('Remove :map', { map })"
                        @click="removeMap(map)"
                    >
                        <X class="size-3" />
                    </button>
                </li>
            </ul>
            <div class="flex gap-2">
                <Input
                    id="discipline-new-map"
                    v-model="newMap"
                    :placeholder="mapPlaceholder"
                    @keydown.enter.prevent="addMap"
                />
                <Button type="button" variant="outline" @click="addMap">
                    {{ $t('Add map') }}
                </Button>
            </div>
            <p class="text-xs text-text-muted">
                {{
                    $t(
                        'The maps the veto runs over: a map name such as de_mirage, or a workshop id with a label such as 3070923343/fy_pool_day.',
                    )
                }}
            </p>
            <InputError
                v-for="message in mapErrors"
                :key="message"
                :message="message"
            />
        </div>
    </div>
</template>
