<script setup lang="ts">
import { computed, onMounted } from 'vue';
import InputError from '@/components/InputError.vue';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';

/**
 * A Grand Prix stage's ruleset (D-CMP-52..55, ADR-0097): lobby size, races or
 * cups, what a result line says, how lobbies are formed and drawn, the points
 * table, and how many advance (the best k of each lobby plus fill-ups).
 *
 * `modelValue` is the stage's raw `settings` JSON; this touches only its own
 * keys. A first render with none fills in the defaults, so what the form shows
 * is what is saved. The templates mirror `GrandPrixSettings::preset()`.
 */
const props = defineProps<{
    modelValue: Record<string, any> | null;
    errors?: Record<string, string | undefined>;
    /** `settings` on the add-stage form, `stageSettings` on the competition form. */
    errorPrefix?: string;
}>();

const emit = defineEmits<{
    'update:modelValue': [value: Record<string, any>];
}>();

const MARIO_KART_8 = [15, 12, 10, 9, 8, 7, 6, 5, 4, 3, 2, 1];
const F1 = [25, 18, 15, 12, 10, 8, 6, 4, 2, 1];

const linear = (size: number): number[] =>
    Array.from({ length: size }, (_, index) => size - index);

const defaults = (): Record<string, any> => ({
    lobby_size: 4,
    races: 4,
    result_unit: 'placement',
    lobby_mode: 'fixed',
    lobby_draw: 'seeded',
    points_preset: 'linear',
    points_table: linear(4),
    advance_per_lobby: 0,
    advance_fill: 0,
});

const value = computed(() => ({ ...defaults(), ...(props.modelValue ?? {}) }));

onMounted(() => {
    if (props.modelValue?.lobby_size === undefined) {
        emit('update:modelValue', {
            ...(props.modelValue ?? {}),
            ...defaults(),
        });
    }
});

function patch(changes: Record<string, any>): void {
    emit('update:modelValue', {
        ...(props.modelValue ?? {}),
        ...value.value,
        ...changes,
    });
}

function asNumber(raw: string | number | null): number {
    const parsed = Number(raw);

    return raw === null || raw === '' || Number.isNaN(parsed) ? 0 : parsed;
}

function tableFor(preset: string, size: number): number[] {
    return preset === 'mario_kart_8'
        ? MARIO_KART_8
        : preset === 'f1'
          ? F1
          : linear(size);
}

function setLobbySize(raw: string | number | null): void {
    const size = asNumber(raw);
    const preset = value.value.points_preset;

    patch({
        lobby_size: size,
        // A linear table follows the lobby; a template or a hand-made one stays.
        ...(preset === 'linear' && size >= 2 && size <= 16
            ? { points_table: linear(size) }
            : {}),
    });
}

function setMode(mode: string): void {
    const draw = value.value.lobby_draw;

    patch({
        lobby_mode: mode,
        lobby_draw:
            mode === 'fixed'
                ? draw === 'standings'
                    ? 'seeded'
                    : draw
                : draw === 'seeded'
                  ? 'random'
                  : draw,
    });
}

function setPreset(preset: string): void {
    patch({
        points_preset: preset,
        ...(preset === 'custom'
            ? {}
            : { points_table: tableFor(preset, value.value.lobby_size) }),
    });
}

const tableText = computed(() =>
    (value.value.points_table as number[]).join(', '),
);

function setTable(text: string): void {
    patch({
        points_preset: 'custom',
        points_table: text
            .split(/[\s,;]+/)
            .filter((part) => part !== '')
            .map((part) => Number(part))
            .filter((points) => !Number.isNaN(points)),
    });
}

const reshuffled = computed(() => value.value.lobby_mode === 'reshuffled');
const placement = computed(() => value.value.result_unit === 'placement');

function error(key: string): string | undefined {
    return props.errors?.[`${props.errorPrefix ?? 'settings'}.${key}`];
}
</script>

<template>
    <div class="grid gap-3 sm:grid-cols-2" data-testid="grand-prix-settings">
        <div class="grid gap-1">
            <Label for="gp-lobby-size">{{ $t('Drivers per race') }}</Label>
            <Input
                id="gp-lobby-size"
                type="number"
                min="2"
                max="16"
                :model-value="value.lobby_size"
                @update:model-value="setLobbySize"
            />
            <InputError :message="error('lobby_size')" />
        </div>
        <div class="grid gap-1">
            <Label for="gp-races">{{
                placement
                    ? $t('Races per stage')
                    : $t('Grand Prix cups per stage')
            }}</Label>
            <Input
                id="gp-races"
                type="number"
                min="1"
                max="64"
                :model-value="value.races"
                @update:model-value="(raw) => patch({ races: asNumber(raw) })"
            />
            <InputError :message="error('races')" />
        </div>
        <div class="grid gap-1">
            <Label for="gp-unit">{{ $t('A result is reported as') }}</Label>
            <NativeSelect
                id="gp-unit"
                class="h-8 px-2"
                :model-value="value.result_unit"
                @update:model-value="
                    (raw) => patch({ result_unit: String(raw) })
                "
            >
                <option value="placement">
                    {{ $t('Placement per race') }}
                </option>
                <option value="cup_points">
                    {{ $t('Points per Grand Prix') }}
                </option>
            </NativeSelect>
            <InputError :message="error('result_unit')" />
        </div>
        <div class="grid gap-1">
            <Label for="gp-mode">{{ $t('Lobbies') }}</Label>
            <NativeSelect
                id="gp-mode"
                class="h-8 px-2"
                :model-value="value.lobby_mode"
                @update:model-value="(raw) => setMode(String(raw))"
            >
                <option value="fixed">{{ $t('Fixed groups') }}</option>
                <option value="reshuffled">
                    {{ $t('Reshuffled for every race') }}
                </option>
            </NativeSelect>
        </div>
        <div class="grid gap-1">
            <Label for="gp-draw">{{ $t('Who races together') }}</Label>
            <NativeSelect
                id="gp-draw"
                class="h-8 px-2"
                :model-value="value.lobby_draw"
                @update:model-value="
                    (raw) => patch({ lobby_draw: String(raw) })
                "
            >
                <option v-if="!reshuffled" value="seeded">
                    {{ $t('By seeding (snake)') }}
                </option>
                <option value="random">{{ $t('Random') }}</option>
                <option v-if="reshuffled" value="standings">
                    {{ $t('By current standings') }}
                </option>
            </NativeSelect>
            <InputError :message="error('lobby_draw')" />
        </div>
        <div v-if="placement" class="grid gap-1">
            <Label for="gp-preset">{{ $t('Points table') }}</Label>
            <NativeSelect
                id="gp-preset"
                class="h-8 px-2"
                :model-value="value.points_preset"
                @update:model-value="(raw) => setPreset(String(raw))"
            >
                <option value="linear">{{ $t('Linear (n … 1)') }}</option>
                <option value="mario_kart_8">{{ $t('Mario Kart 8') }}</option>
                <option value="f1">{{ $t('Formula 1') }}</option>
                <option value="custom">{{ $t('Custom') }}</option>
            </NativeSelect>
        </div>
        <div v-if="placement" class="grid gap-1 sm:col-span-2">
            <Label for="gp-table">{{
                $t('Points by place, first place first')
            }}</Label>
            <Input
                id="gp-table"
                :model-value="tableText"
                @update:model-value="(raw) => setTable(String(raw))"
            />
            <p class="text-sm text-text-muted">
                {{ $t('Places beyond the list score 0.') }}
            </p>
            <InputError :message="error('points_table')" />
        </div>
        <div class="grid gap-1">
            <Label for="gp-advance">{{
                $t('Advancing from each lobby')
            }}</Label>
            <Input
                id="gp-advance"
                type="number"
                min="0"
                :model-value="value.advance_per_lobby"
                @update:model-value="
                    (raw) => patch({ advance_per_lobby: asNumber(raw) })
                "
            />
            <InputError :message="error('advance_per_lobby')" />
        </div>
        <div class="grid gap-1">
            <Label for="gp-fill">{{
                $t('Fill-ups from the best of the rest')
            }}</Label>
            <Input
                id="gp-fill"
                type="number"
                min="0"
                :model-value="value.advance_fill"
                @update:model-value="
                    (raw) => patch({ advance_fill: asNumber(raw) })
                "
            />
            <InputError :message="error('advance_fill')" />
        </div>
    </div>
</template>
