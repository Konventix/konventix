<script setup lang="ts">
import { Head, Link, router, useHttp } from '@inertiajs/vue3';
import { ArrowLeft, Plus, Save, ShieldCheck } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, onMounted, ref } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { Button } from '@/components/ui/button';
import { NativeSelect } from '@/components/ui/native-select';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import {
    index as plansIndex,
    occupancy as planOccupancy,
    venue as planVenue,
} from '@/routes/admin/plans';
import { nextGroupLabel } from '../../../components/plan/editor/document';
import { checkInvariants } from '../../../components/plan/editor/invariants';
import PlanCanvas from '../../../components/plan/editor/PlanCanvas.vue';
import PlanConflictDialog from '../../../components/plan/editor/PlanConflictDialog.vue';
import PlanCreateGroupDialog from '../../../components/plan/editor/PlanCreateGroupDialog.vue';
import PlanEditorToolbar from '../../../components/plan/editor/PlanEditorToolbar.vue';
import PlanElementTree from '../../../components/plan/editor/PlanElementTree.vue';
import PlanInspector from '../../../components/plan/editor/PlanInspector.vue';
import PlanSavePill from '../../../components/plan/editor/PlanSavePill.vue';
import PlanValidationPanel from '../../../components/plan/editor/PlanValidationPanel.vue';
import type { SnapStep } from '../../../components/plan/editor/snap';
import { usePlanEditorActions } from '../../../components/plan/editor/usePlanEditorActions';
import { usePlanSave } from '../../../components/plan/editor/usePlanSave';
import { usePlanShortcuts } from '../../../components/plan/editor/usePlanShortcuts';
import { createPlanStore } from '../../../components/plan/editor/usePlanStore';

/**
 * The plan editor (design §8.3): tree, canvas, inspector and checks around
 * one store. The page owns what needs the whole picture — the save and its
 * conflict dialog, the unsaved-changes guard (ADR-0038), wiring the
 * shortcuts and assembling the panels — and nothing else; every panel is
 * its own component, and the element-creation/group actions live in
 * `usePlanEditorActions.ts` so this file stays under the house's
 * ~300-line ceiling.
 */
type PlaceState = Konventix.Resources.Enums.PlaceState;
type Occupancy = Konventix.Resources.Data.PlanOccupancyData;

const props = defineProps<{
    editor: Konventix.Resources.Data.PlanEditorData;
}>();

const store = createPlanStore(props.editor.plan.document);
const saver = usePlanSave(props.editor.plan.id, props.editor.version, store);
const canvas = ref<InstanceType<typeof PlanCanvas> | null>(null);
const snapStep = ref<SnapStep>(props.editor.snapStep as SnapStep);
const occupancy = ref<Occupancy>(props.editor.occupancy);
const createGroupOpen = ref(false);
const venueId = ref<string>(props.editor.venueId ?? '');

function changeVenue(): void {
    router.put(
        planVenue(props.editor.plan.id).url,
        { venueId: venueId.value === '' ? null : venueId.value },
        {
            preserveScroll: true,
            preserveState: true,
            onError: () => {
                venueId.value = props.editor.venueId ?? '';
            },
        },
    );
}

const {
    createAt,
    createGroup,
    regenerate,
    deleteSelection,
    selectAndReveal,
    formRowFromSelection,
    dissolveSelectedRows,
    dissolveRowById,
    assignSelectionToRow,
} = usePlanEditorActions(store, props.editor.categories, (bbox) =>
    canvas.value?.focusBbox(bbox),
);

useUnsavedChanges(() => store.isDirty.value);

const categoryModes = computed(() =>
    Object.fromEntries(
        props.editor.categories.map((category) => [category.id, category.mode]),
    ),
);
const issues = computed(() =>
    checkInvariants(store.document.value, categoryModes.value),
);
const conflictDialogOpen = computed(() => saver.saveConflicts.value.length > 0);
const canSave = computed(
    () => store.isDirty.value && !saver.busy.value && issues.value.length === 0,
);

const states = computed<Record<string, PlaceState>>(() => {
    const out: Record<string, PlaceState> = {};

    for (const [id, entry] of Object.entries(occupancy.value.places)) {
        out[id] = entry.state as PlaceState;
    }

    for (const element of store.document.value.elements) {
        if (element.kind === 'place' && element.blocked) {
            out[element.id] = 'unavailable';
        }
    }

    return out;
});

const occupancyHttp = useHttp<Record<string, never>, Occupancy>({});

function refreshOccupancy(): void {
    occupancyHttp
        .get(planOccupancy(props.editor.plan.id).url, {
            onSuccess: (result) => {
                occupancy.value = result;
            },
        })
        .catch(() => undefined);
}

usePlanShortcuts({
    store,
    save: () => canSave.value && saver.save(),
    deleteSelection,
    formRow: formRowFromSelection,
});

const headerDescription = computed(() => {
    const replacements = {
        width: String(props.editor.plan.widthMm / 1000),
        height: String(props.editor.plan.heightMm / 1000),
        version: String(saver.version.value),
    };

    return props.editor.publishedAt
        ? trans(
              ':width × :height m · version :version · published',
              replacements,
          )
        : trans(':width × :height m · version :version', replacements);
});

onMounted(() => canvas.value?.fitAll());
</script>

<template>
    <Head :title="$t(':name — Plan', { name: props.editor.plan.name })" />

    <div class="flex h-[calc(100vh-11rem)] min-h-[36rem] flex-col gap-4">
        <AdminPageHeader
            :title="props.editor.plan.name"
            :description="headerDescription"
        >
            <PlanSavePill
                :status="saver.status.value"
                :message="saver.message.value"
            />
            <NativeSelect
                v-if="props.editor.venues.length > 0"
                v-model="venueId"
                :aria-label="$t('Venue')"
                @change="changeVenue"
            >
                <option value="">{{ $t('No venue') }}</option>
                <option
                    v-for="venue in props.editor.venues"
                    :key="venue.id"
                    :value="venue.id"
                >
                    {{ venue.name }}
                </option>
            </NativeSelect>
            <Button
                type="button"
                variant="outline"
                :disabled="props.editor.categories.length === 0"
                @click="createGroupOpen = true"
            >
                <Plus class="size-4" />
                {{ $t('Add group') }}
            </Button>
            <Button
                type="button"
                variant="outline"
                :disabled="saver.busy.value"
                @click="saver.validate()"
            >
                <ShieldCheck class="size-4" />
                {{ $t('Check') }}
            </Button>
            <Button type="button" :disabled="!canSave" @click="saver.save()">
                <Save class="size-4" />
                {{ $t('Save') }}
            </Button>
            <Button variant="outline" as-child>
                <Link :href="plansIndex().url">
                    <ArrowLeft class="size-4" />
                    {{ $t('All plans') }}
                </Link>
            </Button>
        </AdminPageHeader>

        <div
            class="grid min-h-0 flex-1 grid-cols-1 gap-3 lg:grid-cols-[16rem_minmax(0,1fr)_20rem]"
        >
            <aside
                class="min-h-0 overflow-hidden rounded-md border border-border bg-surface"
                :aria-label="$t('Elements')"
            >
                <PlanElementTree
                    :store="store"
                    :row-states="props.editor.rowStates"
                />
            </aside>

            <div class="flex min-h-0 flex-col gap-3">
                <PlanEditorToolbar
                    :store="store"
                    :snap-step="snapStep"
                    @update:snap-step="(step) => (snapStep = step)"
                    @fit="canvas?.fitAll()"
                    @form-row="formRowFromSelection"
                    @dissolve-row="dissolveSelectedRows"
                />
                <div
                    class="min-h-0 flex-1 overflow-hidden rounded-md border border-border bg-surface"
                >
                    <PlanCanvas
                        ref="canvas"
                        :store="store"
                        :plan="props.editor.plan"
                        :categories="props.editor.categories"
                        :states="states"
                        :snap-step="snapStep"
                        :row-states="props.editor.rowStates"
                        @canvas-click="createAt"
                    />
                </div>
                <PlanValidationPanel
                    :issues="issues"
                    :conflicts="saver.checkConflicts.value"
                    :warnings="saver.warnings.value"
                    :server-errors="saver.serverErrors.value"
                    @select="selectAndReveal"
                />
            </div>

            <aside
                class="min-h-0 overflow-y-auto rounded-md border border-border bg-surface"
                :aria-label="$t('Inspector')"
            >
                <PlanInspector
                    :store="store"
                    :plan-id="props.editor.plan.id"
                    :categories="props.editor.categories"
                    :occupancy="occupancy"
                    :can-reserve="props.editor.canReserve"
                    :row-states="props.editor.rowStates"
                    @dissolve-row="dissolveRowById"
                    @assign-row="assignSelectionToRow"
                    @regenerate="regenerate"
                    @occupancy-changed="refreshOccupancy"
                />
            </aside>
        </div>

        <PlanConflictDialog
            :open="conflictDialogOpen"
            :conflicts="saver.saveConflicts.value"
            :processing="saver.busy.value"
            @update:open="(open) => !open && saver.dismissConflicts()"
            @resolve="(resolutions) => saver.save(resolutions)"
        />
        <PlanCreateGroupDialog
            v-model:open="createGroupOpen"
            :categories="props.editor.categories"
            :suggested-label="nextGroupLabel(store.document.value)"
            @create="createGroup"
        />
    </div>
</template>
