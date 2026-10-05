<script setup lang="ts">
import { Plus, Trash2 } from '@lucide/vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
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
 */
type Mode = Konventix.GameOps.Data.GameModeInput;

const modes = defineModel<Mode[]>({ required: true });

const props = defineProps<{
    errors: Partial<Record<string, string>>;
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
            spawnpointTemplate: 'cs2-competitive',
            ttlSeconds: 7200,
            leadMinutes: 10,
        },
    ];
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
        mode.spawnpointTemplate !== '' &&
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
            <div class="grid gap-1">
                <Label :for="`mode-${index}-template`">{{
                    $t('Spawnpoint template')
                }}</Label>
                <Select
                    v-if="props.templates && props.templates.length > 0"
                    v-model="mode.spawnpointTemplate"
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
                            :value="mode.spawnpointTemplate"
                        >
                            {{
                                $t(':name (not offered by Spawnpoint)', {
                                    name: mode.spawnpointTemplate,
                                })
                            }}
                        </SelectItem>
                    </SelectContent>
                </Select>
                <Input
                    v-else
                    :id="`mode-${index}-template`"
                    v-model="mode.spawnpointTemplate"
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
            <div class="grid gap-1">
                <Label :for="`mode-${index}-ttl`">{{
                    $t('Server lifetime (seconds)')
                }}</Label>
                <Input
                    :id="`mode-${index}-ttl`"
                    v-model.number="mode.ttlSeconds"
                    type="number"
                    min="60"
                />
                <InputError :message="error(index, 'ttlSeconds')" />
            </div>
            <div class="grid gap-1">
                <Label :for="`mode-${index}-lead`">{{
                    $t('Lead time (minutes)')
                }}</Label>
                <Input
                    :id="`mode-${index}-lead`"
                    v-model.number="mode.leadMinutes"
                    type="number"
                    min="0"
                />
                <InputError :message="error(index, 'leadMinutes')" />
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
