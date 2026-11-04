<script setup lang="ts">
import {
    ArrowDownToLine,
    ArrowUpToLine,
    ChevronDown,
    ChevronUp,
    GripVertical,
    ListOrdered,
    MoreHorizontal,
    Pencil,
    Plus,
    Trash2,
} from '@lucide/vue';
import { computed, nextTick, ref, useId } from 'vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSub,
    DropdownMenuSubContent,
    DropdownMenuSubTrigger,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { useDragReorder } from '@/composables/useDragReorder';
import { freshBlockData } from '@/lib/blockDefaults';
import { resolveRegisteredComponent } from '@/lib/moduleComponents';
import type { BlockEditorContext } from '@/types/blocks';

/**
 * The block editor (ROADMAP slice 21a). Generic on purpose: it knows how to
 * add a block of a registered type, reorder blocks (drag, or arrow keys on
 * the grip), remove one, and hand each block to the editor component its
 * type named — it knows no field of any block. Position is the array index
 * and the whole list is part of the surrounding form's single submit.
 *
 * Large blocks (seat plan, gallery, text) make long pages hard to reorder by
 * dragging (#647), so there are three ways around it: a compact "sort view"
 * that folds every block into a one-line row (type and title) to drag or
 * move in, a per-block menu (up, down, top, bottom, any position) that is two
 * actions from anywhere, and Home/End next to the arrow keys on the handle.
 * All of them go through the same reorder and emit the same array, so the
 * stored order format is untouched. Editors stay mounted (hidden, not
 * removed) in the sort view so no unsaved field state is lost.
 *
 * Every editor gets the shared `context`; a type that contributes editor
 * options of its own (D-PLT-15) gets its entry of `context.options` as the
 * `options` prop, so no editor reads another type's options.
 */
type Block = Konventix.Platform.Data.Blocks.BlockData;
type TypeOption = Konventix.Platform.Data.Blocks.BlockTypeOptionData;

const props = defineProps<{
    modelValue: Block[];
    types: TypeOption[];
    /** The form's errors, keyed `blocks.{i}.data.{field}` / `blocks.{i}.type`. */
    errors: Record<string, string>;
    context: BlockEditorContext;
    /** Prefix of this list's error keys; `blocks` unless the form nests it. */
    field?: string;
}>();

const emit = defineEmits<{ 'update:modelValue': [value: Block[]] }>();

// Unique per instance: two composers render on the footer page, and a
// static id would give both their handles the same `aria-describedby`.
const reorderHintId = useId();

const field = computed(() => props.field ?? 'blocks');

const typesByKey = computed(() =>
    Object.fromEntries(props.types.map((type) => [type.key, type])),
);

const {
    draggingIndex,
    onDragStart,
    onDragEnter,
    onDrop,
    onDragEnd,
    onHandleKeydown,
    moveTo,
} = useDragReorder<Block>({
    get: () => props.modelValue,
    set: (next) => emit('update:modelValue', next),
});

/** Sort view: blocks fold into one-line rows so the whole list fits on screen. */
const compact = ref(false);

const blockIdPrefix = useId();

/**
 * A short title for a folded row: the first non-empty text among the fields
 * blocks conventionally title themselves with. Generic — it knows no block.
 */
function summaryFor(block: Block): string {
    for (const key of ['title', 'heading', 'headline', 'name', 'label']) {
        const value = (block.data as Record<string, unknown>)[key];

        if (typeof value === 'string' && value.trim() !== '') {
            return value.trim();
        }
    }

    return '';
}

/** Leave the sort view and bring one block's editor into view. */
async function edit(index: number): Promise<void> {
    compact.value = false;
    await nextTick();
    document
        .getElementById(`${blockIdPrefix}-${index}`)
        ?.scrollIntoView?.({ block: 'start' });
}

function add(type: TypeOption): void {
    emit('update:modelValue', [
        ...props.modelValue,
        { type: type.key, data: freshBlockData(type.defaultData) },
    ]);
}

function remove(index: number): void {
    emit(
        'update:modelValue',
        props.modelValue.filter((_, i) => i !== index),
    );
}

function updateData(index: number, data: Record<string, unknown>): void {
    emit(
        'update:modelValue',
        props.modelValue.map((block, i) =>
            i === index ? { ...block, data } : block,
        ),
    );
}

/** The errors of one block, with the `blocks.{i}.data.` prefix stripped. */
function errorsFor(index: number): Record<string, string> {
    const prefix = `${field.value}.${index}.data.`;

    return Object.fromEntries(
        Object.entries(props.errors)
            .filter(([key]) => key.startsWith(prefix))
            .map(([key, message]) => [key.slice(prefix.length), message]),
    );
}

/** The options this block's type contributed for its editor, if any. */
function optionsFor(block: Block): unknown {
    return props.context.options[block.type];
}

function editorFor(block: Block) {
    const type = typesByKey.value[block.type];

    return type ? resolveRegisteredComponent(type.editorComponent) : null;
}
</script>

<template>
    <div class="flex flex-col" :class="compact ? 'gap-2' : 'gap-4'">
        <p :id="reorderHintId" class="sr-only">
            {{
                $t(
                    'Drag a block to reorder it, or focus its reorder handle and press the up or down arrow key (Home and End jump to the ends), or use the move menu of the block.',
                )
            }}
        </p>

        <p
            v-if="props.modelValue.length === 0"
            class="rounded-lg border border-dashed border-border px-4 py-8 text-center text-sm text-text-muted"
        >
            {{ $t('No blocks yet — add one below.') }}
        </p>

        <div v-if="props.modelValue.length > 1" class="flex justify-end">
            <Button
                type="button"
                variant="secondary"
                size="sm"
                :aria-pressed="compact"
                data-test="sort-view-toggle"
                @click="compact = !compact"
            >
                <ListOrdered class="size-4" />
                {{ compact ? $t('Show full blocks') : $t('Sort view') }}
            </Button>
        </div>

        <Card
            v-for="(block, index) in props.modelValue"
            :id="`${blockIdPrefix}-${index}`"
            :key="index"
            draggable="true"
            :class="[
                draggingIndex === index && 'opacity-60',
                compact && 'gap-0 py-0',
            ]"
            @dragstart="onDragStart(index, $event)"
            @dragenter.prevent="onDragEnter(index)"
            @dragover.prevent
            @drop.prevent="onDrop"
            @dragend="onDragEnd"
        >
            <CardHeader
                class="flex flex-row items-center"
                :class="
                    compact
                        ? 'gap-1 px-2 py-1.5 sm:gap-2 sm:px-4'
                        : 'gap-2 px-3 sm:px-6'
                "
            >
                <button
                    type="button"
                    class="cursor-grab rounded p-1 text-text-muted hover:text-text active:cursor-grabbing"
                    :aria-describedby="reorderHintId"
                    @keydown="onHandleKeydown(index, $event)"
                >
                    <GripVertical class="size-4" />
                    <span class="sr-only">
                        {{
                            $t('Reorder :label, position :position of :total', {
                                label:
                                    typesByKey[block.type]?.label ?? block.type,
                                position: String(index + 1),
                                total: String(props.modelValue.length),
                            })
                        }}
                    </span>
                </button>
                <CardTitle
                    class="min-w-0 flex-1"
                    :class="compact ? 'text-sm leading-tight' : 'text-base'"
                >
                    <span class="block truncate">{{
                        typesByKey[block.type]?.label ?? block.type
                    }}</span>
                    <span
                        v-if="compact && summaryFor(block)"
                        class="block truncate text-xs font-normal text-text-muted"
                        >{{ summaryFor(block) }}</span
                    >
                </CardTitle>
                <Button
                    v-if="compact"
                    type="button"
                    variant="ghost"
                    size="icon-sm"
                    class="hidden sm:inline-flex"
                    :aria-label="
                        $t('Edit block :number', { number: String(index + 1) })
                    "
                    @click="edit(index)"
                >
                    <Pencil class="size-4" />
                </Button>
                <DropdownMenu>
                    <DropdownMenuTrigger as-child>
                        <Button
                            type="button"
                            variant="ghost"
                            :size="compact ? 'icon-sm' : 'icon'"
                            :aria-label="
                                $t('Move block :number', {
                                    number: String(index + 1),
                                })
                            "
                        >
                            <MoreHorizontal class="size-4" />
                        </Button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end">
                        <DropdownMenuItem
                            :disabled="index === 0"
                            @select="moveTo(index, 0)"
                        >
                            <ArrowUpToLine class="size-4" />
                            {{ $t('Move to top') }}
                        </DropdownMenuItem>
                        <DropdownMenuItem
                            :disabled="index === 0"
                            @select="moveTo(index, index - 1)"
                        >
                            <ChevronUp class="size-4" />
                            {{ $t('Move up') }}
                        </DropdownMenuItem>
                        <DropdownMenuItem
                            :disabled="index === props.modelValue.length - 1"
                            @select="moveTo(index, index + 1)"
                        >
                            <ChevronDown class="size-4" />
                            {{ $t('Move down') }}
                        </DropdownMenuItem>
                        <DropdownMenuItem
                            :disabled="index === props.modelValue.length - 1"
                            @select="moveTo(index, props.modelValue.length - 1)"
                        >
                            <ArrowDownToLine class="size-4" />
                            {{ $t('Move to bottom') }}
                        </DropdownMenuItem>
                        <DropdownMenuSub v-if="props.modelValue.length > 2">
                            <DropdownMenuSubTrigger>
                                {{ $t('Move to position…') }}
                            </DropdownMenuSubTrigger>
                            <DropdownMenuSubContent
                                class="max-h-72 overflow-y-auto"
                            >
                                <DropdownMenuItem
                                    v-for="position in props.modelValue.length"
                                    :key="position"
                                    :disabled="position - 1 === index"
                                    :data-test="`move-to-${position}`"
                                    @select="moveTo(index, position - 1)"
                                >
                                    {{ position }}
                                </DropdownMenuItem>
                            </DropdownMenuSubContent>
                        </DropdownMenuSub>
                        <template v-if="compact">
                            <DropdownMenuItem
                                class="sm:hidden"
                                data-test="menu-edit"
                                @select="edit(index)"
                            >
                                <Pencil class="size-4" />
                                {{ $t('Edit') }}
                            </DropdownMenuItem>
                            <DropdownMenuItem
                                class="text-danger sm:hidden"
                                data-test="menu-remove"
                                @select="remove(index)"
                            >
                                <Trash2 class="size-4" />
                                {{ $t('Remove') }}
                            </DropdownMenuItem>
                        </template>
                    </DropdownMenuContent>
                </DropdownMenu>
                <Button
                    type="button"
                    variant="ghost"
                    :size="compact ? 'icon-sm' : 'icon'"
                    :class="compact && 'hidden sm:inline-flex'"
                    :aria-label="
                        $t('Remove block :number', {
                            number: String(index + 1),
                        })
                    "
                    @click="remove(index)"
                >
                    <Trash2 class="size-4" />
                </Button>
            </CardHeader>
            <CardContent v-show="!compact">
                <p
                    v-if="props.errors[`${field}.${index}.type`]"
                    class="text-sm text-danger"
                >
                    {{ props.errors[`${field}.${index}.type`] }}
                </p>
                <component
                    :is="editorFor(block)"
                    v-if="editorFor(block)"
                    :model-value="block.data"
                    :errors="errorsFor(index)"
                    :context="props.context"
                    :options="optionsFor(block)"
                    @update:model-value="
                        (data: Record<string, unknown>) =>
                            updateData(index, data)
                    "
                />
                <p v-else class="text-sm text-text-muted">
                    {{
                        $t(
                            "This block's editor is not available — its module may be switched off for this brand.",
                        )
                    }}
                </p>
            </CardContent>
        </Card>

        <DropdownMenu>
            <DropdownMenuTrigger as-child>
                <Button
                    type="button"
                    variant="secondary"
                    size="sm"
                    class="self-start"
                >
                    <Plus class="size-4" />
                    {{ $t('Add block') }}
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="start">
                <DropdownMenuItem
                    v-for="type in props.types"
                    :key="type.key"
                    @select="add(type)"
                >
                    {{ type.label }}
                    <span class="ml-2 text-xs text-text-muted">{{
                        type.module
                    }}</span>
                </DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>
    </div>
</template>
