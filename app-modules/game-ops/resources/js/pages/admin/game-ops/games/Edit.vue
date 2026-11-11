<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ArrowLeft } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { nextTick, onMounted } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import MediaPicker from '@/components/admin/MediaPicker.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { useConfirm } from '@/composables/useConfirm';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import {
    index as gamesIndex,
    retire as retireGame,
    update as updateGame,
} from '@/routes/admin/game-ops/games';
import ClientVersionField from '../../../../components/admin/ClientVersionField.vue';
import ModeEditor from '../../../../components/admin/ModeEditor.vue';

/**
 * One game and its modes (design §4.1, §11 "Games"). Saving re-announces the
 * game to Competition's picker (`GameCatalogued`). Retiring takes it out of
 * the picker without touching the disciplines that already chose it.
 */
const props = defineProps<{
    game: Konventix.GameOps.Data.GameEditData;
    engines: string[];
    media: Konventix.Platform.Data.MediaItemData[];
    /** The brand's live Spawnpoint templates; `null` when Spawnpoint is not there. */
    templates?: Konventix.GameOps.Data.TemplateOptionData[] | null;
    can: { retire: boolean };
}>();
const ask = useConfirm();

function seed() {
    return {
        name: props.game.name,
        slug: props.game.slug,
        engine: props.game.engine as string,
        iconMediaId: props.game.iconMediaId,
        isActive: props.game.isActive,
        // "Latest" is a choice of its own, not an empty field (D-GOP-26).
        clientVersionMode: (props.game.clientVersion === null
            ? 'latest'
            : 'specific') as 'game' | 'latest' | 'specific',
        clientVersion: props.game.clientVersion ?? '',
        modes: props.game.modes.map((mode) => ({ ...mode })),
    };
}

const form = useForm(seed());

// Spawnpoint is an external call: the page renders first, the templates
// follow. A save or retire redirects back without them, so they are asked
// for again.
function loadTemplates(): void {
    router.reload({ only: ['templates'] });
}

onMounted(loadTemplates);

// Save and retire redirect back to this page, which keeps the component (and
// its form) alive: take ids, flags and values from the fresh props, so a
// saved mode is a saved mode (read-only key, same id) and a retired game
// stays retired on the next save. Only on success: a validation error keeps
// the person's edits.
function reseed(): void {
    loadTemplates();
    void nextTick(() => {
        form.defaults(seed());
        form.reset();
    });
}

// Retiring changes only the flag; other unsaved edits stay.
function reseedActive(): void {
    loadTemplates();
    void nextTick(() => {
        form.defaults('isActive', props.game.isActive);
        form.isActive = props.game.isActive;
    });
}

useUnsavedChanges(() => form.isDirty);

function submit(): void {
    form.transform((data) => ({
        ...data,
        clientVersion:
            data.clientVersionMode === 'specific'
                ? data.clientVersion.trim() || null
                : null,
    }));

    form.put(updateGame(props.game.id).url, {
        preserveScroll: true,
        onSuccess: reseed,
    });
}

async function retire(): Promise<void> {
    const ok = await ask({
        title: trans('Retire :name?', { name: props.game.name }),
        body: trans(
            'Disciplines that already chose it keep it; it is no longer offered for new ones.',
        ),
        confirmLabel: trans('Retire'),
        destructive: true,
    });

    if (ok) {
        router.post(
            retireGame(props.game.id).url,
            {},
            { preserveScroll: true, onSuccess: reseedActive },
        );
    }
}
</script>

<template>
    <Head :title="$t(':name — Game', { name: props.game.name })" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="props.game.name"
            :description="props.game.brandName"
        >
            <Button v-if="props.can.retire" variant="outline" @click="retire">
                {{ $t('Retire') }}
            </Button>
            <Button variant="outline" as-child>
                <Link :href="gamesIndex().url">
                    <ArrowLeft class="size-4" />
                    {{ $t('All games') }}
                </Link>
            </Button>
        </AdminPageHeader>

        <form class="flex flex-col gap-6" @submit.prevent="submit">
            <Card>
                <CardHeader>
                    <CardTitle>{{ $t('Identity') }}</CardTitle>
                </CardHeader>
                <CardContent class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div class="grid gap-2">
                        <Label for="game-name">{{ $t('Name') }}</Label>
                        <Input id="game-name" v-model="form.name" />
                        <InputError :message="form.errors.name" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="game-slug">{{ $t('Slug') }}</Label>
                        <Input id="game-slug" v-model="form.slug" />
                        <InputError :message="form.errors.slug" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="game-engine">{{ $t('Engine') }}</Label>
                        <NativeSelect id="game-engine" v-model="form.engine">
                            <option
                                v-for="engine in props.engines"
                                :key="engine"
                                :value="engine"
                            >
                                {{
                                    engine === 'manual'
                                        ? $t('No server control')
                                        : engine
                                }}
                            </option>
                        </NativeSelect>
                        <InputError :message="form.errors.engine" />
                    </div>
                    <label class="flex items-center gap-2 self-end text-sm">
                        <input
                            v-model="form.isActive"
                            type="checkbox"
                            class="size-4 rounded border-border"
                        />
                        {{ $t('Offered to disciplines') }}
                    </label>
                    <div class="sm:col-span-2">
                        <ClientVersionField
                            id="game-client-version"
                            v-model:mode="form.clientVersionMode"
                            v-model:version="form.clientVersion"
                            :error="form.errors.clientVersion"
                        />
                    </div>
                    <div class="sm:col-span-2">
                        <MediaPicker
                            v-model="form.iconMediaId"
                            :label="$t('Icon')"
                            :media="props.media"
                            :brand-id="props.game.brandId"
                        />
                        <InputError :message="form.errors.iconMediaId" />
                    </div>
                </CardContent>
            </Card>

            <Card>
                <CardHeader>
                    <CardTitle>{{ $t('Modes') }}</CardTitle>
                </CardHeader>
                <CardContent>
                    <ModeEditor
                        v-model="form.modes"
                        :templates="props.templates"
                        :errors="form.errors as Record<string, string>"
                    />
                    <InputError :message="form.errors.modes" />
                </CardContent>
            </Card>

            <div class="flex items-center gap-3">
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
    </div>
</template>
