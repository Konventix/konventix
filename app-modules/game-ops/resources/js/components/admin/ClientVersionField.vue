<script setup lang="ts">
import { computed } from 'vue';
import InputError from '@/components/InputError.vue';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';

/**
 * The client version players need (D-GOP-26, #760): "Latest" (the default and
 * a choice of its own), a specific version, and on a server also "Like the
 * game". The mode and the text are two values the form keeps; the text only
 * counts for "specific". Players are shown a version only when one is
 * specific, which the hint says.
 */
const props = defineProps<{
    id: string;
    mode: 'game' | 'latest' | 'specific';
    version: string;
    /** A server may follow its game; a game may not. */
    allowGame?: boolean;
    /** What "like the game" means right now: the game's text, or null for latest. */
    gameVersion?: string | null;
    error?: string;
}>();

const emit = defineEmits<{
    'update:mode': [mode: 'game' | 'latest' | 'specific'];
    'update:version': [version: string];
}>();

// An example of the label, not a translatable sentence.
const example = '26.3';

const hint = computed(() => props.mode === 'specific');
</script>

<template>
    <div class="grid gap-2" data-test="client-version">
        <Label :for="`${id}-mode`">{{ $t('Client version') }}</Label>
        <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
            <NativeSelect
                :id="`${id}-mode`"
                :model-value="mode"
                @update:model-value="
                    (value) =>
                        emit(
                            'update:mode',
                            String(value) as 'game' | 'latest' | 'specific',
                        )
                "
            >
                <option v-if="allowGame" value="game">
                    {{
                        gameVersion
                            ? $t('Like the game (:version)', {
                                  version: gameVersion,
                              })
                            : $t('Like the game')
                    }}
                </option>
                <option value="latest">{{ $t('Latest') }}</option>
                <option value="specific">
                    {{ $t('A specific version') }}
                </option>
            </NativeSelect>
            <Input
                v-if="mode === 'specific'"
                :id="`${id}-version`"
                :model-value="version"
                :aria-label="$t('Version')"
                :placeholder="example"
                maxlength="32"
                autocomplete="off"
                @update:model-value="
                    (value) => emit('update:version', String(value))
                "
            />
        </div>
        <p class="text-sm text-text-muted">
            {{
                hint
                    ? $t('Players see this version next to the server.')
                    : $t(
                          'Players are not shown a version while it is the latest.',
                      )
            }}
        </p>
        <InputError :message="error" />
    </div>
</template>
