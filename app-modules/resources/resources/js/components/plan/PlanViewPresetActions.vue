<script setup lang="ts">
import { BookmarkPlus, Pencil, Trash2 } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import { Button } from '@/components/ui/button';
import { useConfirm } from '@/composables/useConfirm';
import PlanViewNameDialog from './PlanViewNameDialog.vue';
import type { View } from './transform';
import { usePlanPresets } from './usePlanPresets';

/**
 * "Save this view", "Rename" and "Delete" of the organiser's plan view
 * (D-RES-03): the three buttons, their two dialogs and the confirmation, over
 * `usePlanPresets`. The page owns the list (`v-model:presets`) and what is on
 * screen; this owns the asking. Rename and Delete are offered only on the saved
 * view that is active, and only to its author or a holder of `manage-plans` —
 * the server decides the same, this keeps the buttons honest. A freshly saved
 * view becomes the active one (`adopt`): what is on screen already is it.
 */
type Preset = Konventix.Resources.Data.PlanViewPresetData;

const props = defineProps<{
    planId: string;
    quarterTurns: number;
    /** The pan and zoom on screen right now, default or not. */
    readView: () => View | null;
    /** The station the view looks from, for the view to remember. */
    stationId: string | null;
    /** The saved view the screen still is, when it is one. */
    active: Preset | null;
    canManage: boolean;
}>();

const presets = defineModel<Preset[]>('presets', { required: true });

const emit = defineEmits<{ adopt: [id: string] }>();

const ask = useConfirm();
const manager = usePlanPresets(presets);
const saveOpen = ref(false);
const renameOpen = ref(false);

const mayChange = computed(
    () => props.active !== null && (props.active.mine || props.canManage),
);

async function saveView(name: string): Promise<void> {
    const current = props.readView();

    if (current === null) {
        return;
    }

    const created = await manager.save(
        props.planId,
        name,
        props.quarterTurns,
        current,
        props.stationId,
    );

    if (created !== null) {
        saveOpen.value = false;
        emit('adopt', created.id);
    }
}

async function renameView(name: string): Promise<void> {
    if (
        props.active !== null &&
        (await manager.rename(props.active.id, name)) !== null
    ) {
        renameOpen.value = false;
    }
}

async function deleteView(): Promise<void> {
    const preset = props.active;

    if (preset === null) {
        return;
    }

    const confirmed = await ask({
        title: trans('Delete the saved view ":name"?', { name: preset.name }),
        body: trans(
            'Everyone who can see this plan loses it. Links that name it still open the view they were.',
        ),
        confirmLabel: trans('Delete'),
        destructive: true,
    });

    if (confirmed) {
        await manager.remove(preset.id);
    }
}
</script>

<template>
    <div class="flex flex-wrap items-end gap-3">
        <Button
            type="button"
            variant="outline"
            data-test="save-view"
            @click="saveOpen = true"
        >
            <BookmarkPlus class="size-4" />
            {{ $t('Save this view') }}
        </Button>
        <template v-if="mayChange">
            <Button
                type="button"
                variant="outline"
                data-test="rename-view"
                @click="renameOpen = true"
            >
                <Pencil class="size-4" />
                {{ $t('Rename') }}
            </Button>
            <Button
                type="button"
                variant="outline"
                data-test="delete-view"
                @click="deleteView"
            >
                <Trash2 class="size-4" />
                {{ $t('Delete') }}
            </Button>
        </template>

        <p v-if="manager.error.value" class="text-sm text-danger" role="alert">
            {{ manager.error.value }}
        </p>

        <PlanViewNameDialog
            v-model:open="saveOpen"
            :title="$t('Save this view')"
            :description="
                $t(
                    'The turn, the section and the zoom you see now, under a name. Everyone who can see this plan can open it.',
                )
            "
            :submit-label="$t('Save')"
            initial-name=""
            :processing="manager.saving.processing"
            :error="manager.saving.errors.name ?? null"
            @submit="saveView"
        />
        <PlanViewNameDialog
            v-model:open="renameOpen"
            :title="$t('Rename the saved view')"
            :description="$t('Only the name changes; the view stays as saved.')"
            :submit-label="$t('Rename')"
            :initial-name="active?.name ?? ''"
            :processing="manager.renaming.processing"
            :error="manager.renaming.errors.name ?? null"
            @submit="renameView"
        />
    </div>
</template>
