<script setup lang="ts">
import { Plus, Trash2 } from '@lucide/vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';

/**
 * A game's modes (design §4.1), edited as a list. A saved mode's key is
 * read-only: disciplines store it, and `SaveGame` keeps the stored key
 * whatever is sent. Errors arrive under laravel-data's nested keys
 * (`modes.0.spawnpointTemplate`).
 *
 * Where the mode's servers come from is its own setting (A5, #783):
 * the Spawnpoint template and lifetime only mean something for a lease, the
 * lead for a lease and for a catalogue server, and a mode played by hand
 * needs none of them.
 */
type Mode = Konventix.GameOps.Data.GameModeInput;

const modes = defineModel<Mode[]>({ required: true });

const props = defineProps<{
    errors: Partial<Record<string, string>>;
    /** Every provisioning with the name the console shows for it. */
    provisionings: Konventix.GameOps.Data.ProvisioningOptionData[];
    /** Spawnpoint's live templates; `undefined` while loading, `null` when not reachable. */
    templates?: Konventix.GameOps.Data.TemplateOptionData[] | null;
}>();

function add(): void {
    modes.value = [
        ...modes.value,
        {
            id: null,
            key: '',
            name: '',
            teamSize: 5,
            provisioning: 'spawnpoint',
            spawnpointTemplate: 'cs2-competitive',
            ttlSeconds: 7200,
            leadMinutes: 10,
            serverCommands: null,
        },
    ];
}

/** A mode saved before the setting existed is a lease. */
function provisioningOf(mode: Mode): string {
    return mode.provisioning ?? 'spawnpoint';
}

function numberOrNull(value: string | number | null): number | null {
    return value === '' || value === null ? null : Number(value);
}

/** The generated mode type is read-only: replace the mode with the change. */
/** One command per line in the form; an empty box is no commands at all. */
function commandsOf(text: string | number | null): string[] | null {
    const lines = String(text ?? '')
        .split('\n')
        .map((line) => line.trim())
        .filter((line) => line !== '');

    return lines.length > 0 ? lines : null;
}

function commandsError(index: number): string | undefined {
    const prefix = `modes.${index}.serverCommands`;
    const key = Object.keys(props.errors).find(
        (name) => name === prefix || name.startsWith(`${prefix}.`),
    );

    return key ? props.errors[key] : undefined;
}

function patch(index: number, change: Partial<Mode>): void {
    modes.value = modes.value.map((mode, position) =>
        position === index ? { ...mode, ...change } : mode,
    );
}

function remove(index: number): void {
    modes.value = modes.value.filter((_, position) => position !== index);
}

/**
 * A stored template Spawnpoint no longer lists (renamed, retired, a staging
 * name) still has to show in the picker, or the trigger reads empty and a
 * save would look like it drops the value.
 */
function isUnlisted(mode: Mode): boolean {
    return (
        (mode.spawnpointTemplate ?? '') !== '' &&
        !(props.templates ?? []).some(
            (template) => template.name === mode.spawnpointTemplate,
        )
    );
}

function error(index: number, field: string): string | undefined {
    return props.errors[`modes.${index}.${field}`];
}
</script>

<template>
    <div class="flex flex-col gap-4">
        <div
            v-for="(mode, index) in modes"
            :key="mode.id ?? `new-${index}`"
            class="grid gap-3 rounded-md border border-border p-3 sm:grid-cols-3"
            :data-test="`mode-${index}`"
        >
            <div class="grid gap-1">
                <Label :for="`mode-${index}-key`">{{ $t('Key') }}</Label>
                <Input
                    :id="`mode-${index}-key`"
                    v-model="mode.key"
                    :disabled="mode.id !== null"
                />
                <InputError :message="error(index, 'key')" />
            </div>
            <div class="grid gap-1">
                <Label :for="`mode-${index}-name`">{{ $t('Name') }}</Label>
                <Input :id="`mode-${index}-name`" v-model="mode.name" />
                <InputError :message="error(index, 'name')" />
            </div>
            <div class="grid gap-1">
                <Label :for="`mode-${index}-team-size`">{{
                    $t('Team size')
                }}</Label>
                <Input
                    :id="`mode-${index}-team-size`"
                    v-model.number="mode.teamSize"
                    type="number"
                    min="1"
                />
                <InputError :message="error(index, 'teamSize')" />
            </div>
            <div class="grid gap-1 sm:col-span-3">
                <Label :for="`mode-${index}-provisioning`">{{
                    $t('Servers')
                }}</Label>
                <NativeSelect
                    :id="`mode-${index}-provisioning`"
                    v-model="mode.provisioning"
                >
                    <option
                        v-for="option in props.provisionings"
                        :key="option.value"
                        :value="option.value"
                    >
                        {{ option.label }}
                    </option>
                </NativeSelect>
                <InputError :message="error(index, 'provisioning')" />
            </div>
            <div
                v-if="provisioningOf(mode) === 'spawnpoint'"
                class="grid gap-1"
            >
                <Label :for="`mode-${index}-template`">{{
                    $t('Spawnpoint template')
                }}</Label>
                <Select
                    v-if="props.templates && props.templates.length > 0"
                    :model-value="mode.spawnpointTemplate ?? ''"
                    @update:model-value="
                        patch(index, {
                            spawnpointTemplate: String($event ?? ''),
                        })
                    "
                >
                    <SelectTrigger :id="`mode-${index}-template`">
                        <SelectValue :placeholder="$t('Choose a template')" />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem
                            v-for="template in props.templates"
                            :key="template.name"
                            :value="template.name"
                        >
                            {{
                                $t(':name (:ready ready, max :hours h)', {
                                    name: template.name,
                                    ready: String(template.readyServers),
                                    hours: String(
                                        Math.floor(
                                            template.maxTtlSeconds / 3600,
                                        ),
                                    ),
                                })
                            }}
                        </SelectItem>
                        <SelectItem
                            v-if="isUnlisted(mode)"
                            :value="mode.spawnpointTemplate ?? ''"
                        >
                            {{
                                $t(':name (not offered by Spawnpoint)', {
                                    name: mode.spawnpointTemplate ?? '',
                                })
                            }}
                        </SelectItem>
                    </SelectContent>
                </Select>
                <Input
                    v-else
                    :id="`mode-${index}-template`"
                    :model-value="mode.spawnpointTemplate ?? ''"
                    @update:model-value="
                        patch(index, {
                            spawnpointTemplate: String($event ?? ''),
                        })
                    "
                />
                <p
                    v-if="props.templates === null"
                    class="text-sm text-text-muted"
                >
                    {{
                        $t(
                            'Spawnpoint is not connected or not answering; type the template name.',
                        )
                    }}
                </p>
                <InputError :message="error(index, 'spawnpointTemplate')" />
            </div>
            <div
                v-if="provisioningOf(mode) === 'spawnpoint'"
                class="grid gap-1"
            >
                <Label :for="`mode-${index}-ttl`">{{
                    $t('Server lifetime (seconds)')
                }}</Label>
                <Input
                    :id="`mode-${index}-ttl`"
                    :model-value="mode.ttlSeconds ?? ''"
                    type="number"
                    min="60"
                    @update:model-value="
                        patch(index, { ttlSeconds: numberOrNull($event) })
                    "
                />
                <InputError :message="error(index, 'ttlSeconds')" />
            </div>
            <div v-if="provisioningOf(mode) !== 'none'" class="grid gap-1">
                <Label :for="`mode-${index}-lead`">{{
                    $t('Lead time (minutes)')
                }}</Label>
                <Input
                    :id="`mode-${index}-lead`"
                    :model-value="mode.leadMinutes ?? ''"
                    type="number"
                    min="0"
                    @update:model-value="
                        patch(index, { leadMinutes: numberOrNull($event) })
                    "
                />
                <p
                    v-if="provisioningOf(mode) === 'catalogue'"
                    class="text-sm text-text-muted"
                >
                    {{
                        $t(
                            'Empty uses the default. A free server of the catalogue is taken this long before the match.',
                        )
                    }}
                </p>
                <InputError :message="error(index, 'leadMinutes')" />
            </div>
            <div
                v-if="provisioningOf(mode) !== 'none'"
                class="grid gap-1 sm:col-span-3"
            >
                <Label :for="`mode-${index}-commands`">{{
                    $t('Server commands')
                }}</Label>
                <textarea
                    :id="`mode-${index}-commands`"
                    :value="(mode.serverCommands ?? []).join('\n')"
                    rows="4"
                    spellcheck="false"
                    class="w-full rounded-controls-xs border border-border bg-surface px-3 py-2 font-mono text-sm text-text"
                    :aria-describedby="`mode-${index}-commands-hint`"
                    data-test="mode-server-commands"
                    @change="
                        patch(index, {
                            serverCommands: commandsOf(
                                ($event.target as HTMLTextAreaElement).value,
                            ),
                        })
                    "
                />
                <p
                    :id="`mode-${index}-commands-hint`"
                    class="text-sm text-text-muted"
                >
                    {{
                        $t(
                            "One console command per line, run on the game server for every match of this mode: game mode, round format, overtime. Empty keeps the match handler's defaults.",
                        )
                    }}
                </p>
                <InputError :message="commandsError(index)" />
            </div>
            <div class="sm:col-span-3">
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    @click="remove(index)"
                >
                    <Trash2 class="size-4" />
                    {{ $t('Remove mode') }}
                </Button>
            </div>
        </div>
        <Button type="button" variant="outline" class="self-start" @click="add">
            <Plus class="size-4" />
            {{ $t('Add mode') }}
        </Button>
    </div>
</template>
