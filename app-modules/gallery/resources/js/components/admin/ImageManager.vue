<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { ArrowLeft, ArrowRight, GripVertical } from '@lucide/vue';
import { trans, transChoice } from 'laravel-vue-i18n';
import {
    computed,
    nextTick,
    onBeforeUnmount,
    onMounted,
    reactive,
    ref,
    watch,
} from 'vue';
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { NativeSelect } from '@/components/ui/native-select';
import { useConfirm } from '@/composables/useConfirm';
import { sendJson } from '@/lib/interactions/request';
import {
    index as imagesIndex,
    move as moveImages,
    remove as removeImages,
    reorder as reorderImages,
    store as storeImage,
    update as updateImage,
} from '@/routes/admin/galleries/images';
import {
    insertionIndex,
    moveOne,
    moveSelection,
    positionOf,
} from '../../lib/reorder';
import { uploadFile } from '../../lib/uploadFile';
import type { UploadItem } from '../../lib/uploadQueue';
import {
    enqueue,
    nextToStart,
    retried,
    summarize,
} from '../../lib/uploadQueue';
import UploadDropZone from './UploadDropZone.vue';

/**
 * A gallery's images (D-GAL-04): bulk upload with progress and retry, a
 * grid to caption, select, move, remove and reorder (drag, or the buttons
 * for the keyboard). While an image is still processing the grid polls the
 * gallery's image list every three seconds and stops when none is.
 */
// local-type: the editable working copy of a generated grid row (readonly stripped) that the grid reorders and captions in place.
type Row = {
    -readonly [
        K in keyof Konventix.Gallery.Data.GalleryImageRowData
    ]: Konventix.Gallery.Data.GalleryImageRowData[K];
};

const props = defineProps<{
    galleryId: string;
    images: Row[];
    coverImageId: string | null;
    targets: Konventix.Gallery.Data.GalleryOptionData[];
}>();

const rows = ref<Row[]>(props.images.map((image) => ({ ...image })));

watch(
    () => props.images,
    (next) => {
        rows.value = next.map((image) => ({ ...image }));
        remember(rows.value);
    },
);

const ids = computed(() => rows.value.map((row) => row.id));

/** The polite status line (WCAG 4.1.3): upload outcomes and keyboard moves. */
const announcement = ref('');

/** Caption and alt text as last saved, so a blur without a change sends nothing. */
const saved = new Map<string, { caption: string; altText: string }>();
const rowErrors = reactive<Record<string, string | undefined>>({});

function remember(list: Row[]): void {
    for (const row of list) {
        saved.set(row.id, {
            caption: row.caption ?? '',
            altText: row.altText ?? '',
        });
    }
}

remember(rows.value);

/* Uploads */

const items = ref<UploadItem[]>([]);
const files = new Map<string, File>();
let counter = 0;

const pendingUploads = computed(() =>
    items.value.filter((item) => item.status !== 'done'),
);

function patchItem(key: string, change: Partial<UploadItem>): void {
    items.value = items.value.map((item) =>
        item.key === key ? { ...item, ...change } : item,
    );
}

function pump(): void {
    for (const key of nextToStart(items.value)) {
        const file = files.get(key);

        if (file === undefined) {
            continue;
        }

        patchItem(key, { status: 'uploading', progress: 0 });

        void uploadFile(storeImage(props.galleryId).url, file, (fraction) =>
            patchItem(key, { progress: fraction }),
        ).then((answer) => {
            if (answer.ok) {
                files.delete(key);
                patchItem(key, { status: 'done', progress: 1 });

                if (!rows.value.some((row) => row.id === answer.data.id)) {
                    rows.value = [...rows.value, answer.data];
                    remember([answer.data]);
                }
            } else {
                patchItem(key, { status: 'failed', error: answer.message });
            }

            pump();
            announceUploads();
        });
    }
}

function announceUploads(): void {
    const { active, done, failed } = summarize(items.value);

    if (active > 0 || done + failed === 0) {
        return;
    }

    announcement.value =
        failed === 0
            ? transChoice(
                  '{1} :count image uploaded.|[2,*] :count images uploaded.',
                  done,
              )
            : trans(':done uploaded, :failed failed.', {
                  done: String(done),
                  failed: String(failed),
              });
}

function onFiles(list: File[]): void {
    const before = items.value.length;

    items.value = enqueue(
        items.value,
        list.map((file) => ({
            name: file.name,
            size: file.size,
            type: file.type,
        })),
        () => `upload-${++counter}`,
    );

    items.value.slice(before).forEach((item, index) => {
        files.set(item.key, list[index]);
    });

    pump();
}

function retry(key: string): void {
    items.value = retried(items.value, key);
    pump();
}

function dismiss(key: string): void {
    files.delete(key);
    items.value = items.value.filter((item) => item.key !== key);
}

/* Polling while an image is still processing */

const processing = computed(() =>
    rows.value.some((row) => row.processingState === 'pending'),
);

let timer: ReturnType<typeof setInterval> | null = null;

async function poll(): Promise<void> {
    const answer = await sendJson<Row[]>(
        imagesIndex(props.galleryId).url,
        'get',
    );

    if (!answer.ok) {
        return;
    }

    // Only what processing changes: a caption being typed must survive.
    for (const fresh of answer.data) {
        const known = rows.value.find((row) => row.id === fresh.id);

        if (known === undefined) {
            rows.value = [...rows.value, fresh];
        } else {
            known.processingState = fresh.processingState;
            known.thumbUrl = fresh.thumbUrl;
            known.capturedAt = fresh.capturedAt;
        }

        remember(rows.value.filter((row) => !saved.has(row.id)));
    }
}

function stopPolling(): void {
    if (timer !== null) {
        clearInterval(timer);
        timer = null;
    }
}

watch(
    processing,
    (active) => {
        stopPolling();

        if (active) {
            timer = setInterval(() => void poll(), 3000);
        }
    },
    { immediate: true },
);

onBeforeUnmount(stopPolling);

/* Selection, removal, move */

const selected = ref<Set<string>>(new Set());
const ask = useConfirm();
const target = ref('');
const errors = reactive<{ ids?: string; target?: string }>({});

function toggle(id: string, on: boolean): void {
    const next = new Set(selected.value);

    if (on) {
        next.add(id);
    } else {
        next.delete(id);
    }

    selected.value = next;
}

function selectAll(on: boolean): void {
    selected.value = on ? new Set(ids.value) : new Set();
}

function clearErrors(): void {
    errors.ids = undefined;
    errors.target = undefined;
}

const afterBulk = {
    preserveScroll: true,
    onSuccess: () => {
        selected.value = new Set();
        target.value = '';
    },
    onError: (bag: Record<string, string>) => {
        errors.ids = bag.ids;
        errors.target = bag.target;
    },
};

async function removeSelected(): Promise<void> {
    if (
        selected.value.size === 0 ||
        !(await ask({
            title: trans('Remove the selected images? This cannot be undone.'),
            confirmLabel: trans('Remove'),
            destructive: true,
        }))
    ) {
        return;
    }

    clearErrors();
    router.post(
        removeImages(props.galleryId).url,
        { ids: [...selected.value] },
        afterBulk,
    );
}

function moveSelected(): void {
    if (selected.value.size === 0 || target.value === '') {
        return;
    }

    clearErrors();
    router.post(
        moveImages(props.galleryId).url,
        { ids: [...selected.value], target: target.value },
        afterBulk,
    );
}

/* Order */

function persistOrder(order: string[]): void {
    const byId = new Map(rows.value.map((row) => [row.id, row]));

    rows.value = order.flatMap((id) => {
        const row = byId.get(id);

        return row === undefined ? [] : [row];
    });

    router.put(
        reorderImages(props.galleryId).url,
        { ids: order },
        {
            preserveScroll: true,
            only: [],
            onError: () => router.reload({ only: ['gallery'] }),
        },
    );
}

function step(id: string, delta: -1 | 1): void {
    const order = moveOne(ids.value, id, delta);

    persistOrder(order);

    const position = positionOf(order, id);

    if (position !== null) {
        announcement.value = trans(
            'Image moved to position :position of :total.',
            {
                position: String(position),
                total: String(order.length),
            },
        );
    }

    // The keyed tile moves in the DOM and the button that had focus may go
    // with it; put focus back on the same direction, or the other at an end.
    void nextTick(() => {
        const own = `[data-step="${id}:${delta}"]:not(:disabled)`;
        const other = `[data-step="${id}:${-delta}"]:not(:disabled)`;

        const next =
            document.querySelector<HTMLElement>(own) ??
            document.querySelector<HTMLElement>(other);

        next?.focus();
    });
}

let dragging: Set<string> | null = null;
const overIndex = ref<number | null>(null);
const overEnd = ref(false);
const isDragging = ref(false);

function dragStart(event: DragEvent, id: string): void {
    dragging = selected.value.has(id) ? selected.value : new Set([id]);
    isDragging.value = true;
    event.dataTransfer?.setData('text/plain', id);

    const tile = (event.currentTarget as HTMLElement).closest('li');

    if (tile !== null && event.dataTransfer) {
        event.dataTransfer.setDragImage(tile, 16, 16);
    }
}

function dragEnd(): void {
    dragging = null;
    isDragging.value = false;
    overIndex.value = null;
    overEnd.value = false;
}

function dropIndexFor(event: DragEvent, index: number): number {
    const rect = (event.currentTarget as HTMLElement).getBoundingClientRect();

    return insertionIndex(index, event.clientX > rect.left + rect.width / 2);
}

function dragOverTile(event: DragEvent, index: number): void {
    if (dragging === null) {
        return;
    }

    event.preventDefault();
    overEnd.value = false;
    overIndex.value = dropIndexFor(event, index);
}

function dropOnTile(event: DragEvent, index: number): void {
    if (dragging !== null) {
        persistOrder(
            moveSelection(ids.value, dragging, dropIndexFor(event, index)),
        );
    }

    dragEnd();
}

function dropAtEnd(): void {
    if (dragging !== null) {
        persistOrder(moveSelection(ids.value, dragging, rows.value.length));
    }

    dragEnd();
}

/*
 * A file dropped beside the drop zone would make the browser open it and
 * leave this page, uploads and all. Only mounted code touches `window`.
 */
function swallow(event: DragEvent): void {
    event.preventDefault();
}

onMounted(() => {
    window.addEventListener('dragover', swallow);
    window.addEventListener('drop', swallow);
});

onBeforeUnmount(() => {
    window.removeEventListener('dragover', swallow);
    window.removeEventListener('drop', swallow);
});

/* Captions */

function save(row: Row): void {
    const before = saved.get(row.id);
    const now = { caption: row.caption ?? '', altText: row.altText ?? '' };

    if (before?.caption === now.caption && before?.altText === now.altText) {
        return;
    }

    router.patch(
        updateImage({ gallery: props.galleryId, image: row.id }).url,
        { caption: row.caption, alt_text: row.altText },
        {
            preserveScroll: true,
            preserveState: true,
            only: [],
            onSuccess: () => {
                saved.set(row.id, now);
                rowErrors[row.id] = undefined;
            },
            onError: (bag) => {
                rowErrors[row.id] = bag.caption ?? bag.alt_text;
            },
        },
    );
}

function label(row: Row, index: number): string {
    return row.caption || row.originalFilename || String(index + 1);
}

function progressPercent(item: UploadItem): number {
    return Math.round(item.progress * 100);
}
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Images') }}</CardTitle>
        </CardHeader>
        <CardContent class="grid gap-6">
            <p role="status" class="sr-only">{{ announcement }}</p>
            <UploadDropZone @files="onFiles" />

            <ul v-if="pendingUploads.length > 0" class="grid gap-2">
                <li
                    v-for="item in pendingUploads"
                    :key="item.key"
                    class="grid gap-1 rounded-md border border-border p-2 text-sm"
                >
                    <div class="flex items-center justify-between gap-2">
                        <span class="truncate text-text">{{ item.name }}</span>
                        <span class="flex shrink-0 items-center gap-2">
                            <Button
                                v-if="item.status === 'failed'"
                                type="button"
                                size="sm"
                                variant="outline"
                                :aria-label="
                                    $t('Retry :name', { name: item.name })
                                "
                                @click="retry(item.key)"
                            >
                                {{ $t('Retry') }}
                            </Button>
                            <Button
                                v-if="
                                    item.status === 'failed' ||
                                    item.status === 'refused'
                                "
                                type="button"
                                size="sm"
                                variant="outline"
                                :aria-label="
                                    $t('Dismiss :name', { name: item.name })
                                "
                                @click="dismiss(item.key)"
                            >
                                {{ $t('Dismiss') }}
                            </Button>
                        </span>
                    </div>
                    <div
                        v-if="
                            item.status === 'uploading' ||
                            item.status === 'queued'
                        "
                        role="progressbar"
                        :aria-label="item.name"
                        aria-valuemin="0"
                        aria-valuemax="100"
                        :aria-valuenow="progressPercent(item)"
                        class="h-2 overflow-hidden rounded-full bg-surface-muted"
                    >
                        <div
                            class="h-full bg-primary transition-[width]"
                            :style="{ width: `${progressPercent(item)}%` }"
                        />
                    </div>
                    <p
                        v-if="item.error"
                        class="text-xs text-danger"
                        role="alert"
                    >
                        {{ item.error }}
                    </p>
                </li>
            </ul>

            <div v-if="rows.length > 0" class="grid gap-4">
                <div class="flex flex-wrap items-center gap-3">
                    <label class="flex items-center gap-2 text-sm">
                        <input
                            type="checkbox"
                            class="size-4 rounded border-border"
                            :checked="
                                selected.size > 0 &&
                                selected.size === rows.length
                            "
                            @change="
                                selectAll(
                                    ($event.target as HTMLInputElement).checked,
                                )
                            "
                        />
                        {{ $t('Select all') }}
                    </label>
                    <span
                        v-if="selected.size > 0"
                        role="status"
                        class="text-sm text-text-muted"
                    >
                        {{
                            $t(':count selected', {
                                count: String(selected.size),
                            })
                        }}
                    </span>
                    <Button
                        type="button"
                        variant="destructive"
                        size="sm"
                        :disabled="selected.size === 0"
                        @click="removeSelected"
                    >
                        {{ $t('Remove selected') }}
                    </Button>
                    <template v-if="props.targets.length > 0">
                        <label class="sr-only" for="gallery-move-target">
                            {{ $t('Move to…') }}
                        </label>
                        <NativeSelect
                            id="gallery-move-target"
                            v-model="target"
                            class="h-8 px-2"
                        >
                            <option value="">{{ $t('Move to…') }}</option>
                            <option
                                v-for="option in props.targets"
                                :key="option.id"
                                :value="option.id"
                            >
                                {{ option.name }}
                            </option>
                        </NativeSelect>
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            :disabled="selected.size === 0 || target === ''"
                            @click="moveSelected"
                        >
                            {{ $t('Move selected') }}
                        </Button>
                    </template>
                </div>
                <InputError :message="errors.ids ?? errors.target" />

                <ul
                    class="grid grid-cols-[repeat(auto-fill,minmax(14rem,1fr))] gap-4"
                >
                    <li
                        v-for="(row, index) in rows"
                        :key="row.id"
                        class="grid content-start gap-2 rounded-lg border border-border p-2"
                        :class="{
                            'border-primary': selected.has(row.id),
                            'border-l-4 border-l-primary':
                                overIndex === index && isDragging,
                            'border-r-4 border-r-primary':
                                overIndex === index + 1 &&
                                index === rows.length - 1 &&
                                isDragging,
                        }"
                        @dragover="dragOverTile($event, index)"
                        @drop.prevent="dropOnTile($event, index)"
                    >
                        <div
                            class="relative aspect-square overflow-hidden rounded-md bg-surface-muted"
                        >
                            <img
                                v-if="row.thumbUrl"
                                :src="row.thumbUrl"
                                alt=""
                                class="size-full object-cover"
                                draggable="false"
                            />
                            <Badge
                                v-else
                                :variant="
                                    row.processingState === 'failed'
                                        ? 'destructive'
                                        : 'outline'
                                "
                                class="absolute inset-0 m-auto"
                            >
                                {{
                                    row.processingState === 'failed'
                                        ? $t('Processing failed')
                                        : $t('Processing…')
                                }}
                            </Badge>
                            <Badge
                                v-if="row.id === props.coverImageId"
                                class="absolute top-1 left-1"
                            >
                                {{ $t('Cover') }}
                            </Badge>
                            <span
                                class="absolute bottom-1 left-1 cursor-grab rounded bg-surface p-1 text-text-muted"
                                draggable="true"
                                aria-hidden="true"
                                @dragstart="dragStart($event, row.id)"
                                @dragend="dragEnd"
                            >
                                <GripVertical class="size-4" />
                            </span>
                            <input
                                type="checkbox"
                                class="absolute top-1 right-1 size-5"
                                :checked="selected.has(row.id)"
                                :aria-label="
                                    $t('Select image :name', {
                                        name: label(row, index),
                                    })
                                "
                                @change="
                                    toggle(
                                        row.id,
                                        ($event.target as HTMLInputElement)
                                            .checked,
                                    )
                                "
                            />
                        </div>
                        <Input
                            v-model="row.caption"
                            maxlength="300"
                            :aria-label="
                                $t('Caption of image :name', {
                                    name: label(row, index),
                                })
                            "
                            :placeholder="$t('Caption')"
                            @blur="save(row)"
                        />
                        <Input
                            v-model="row.altText"
                            maxlength="255"
                            :aria-label="
                                $t('Alt text of image :name', {
                                    name: label(row, index),
                                })
                            "
                            :placeholder="$t('Alt text')"
                            @blur="save(row)"
                        />
                        <InputError :message="rowErrors[row.id]" />
                        <div class="flex justify-between">
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                :disabled="index === 0"
                                :data-step="`${row.id}:-1`"
                                :aria-label="
                                    $t('Move image :name earlier', {
                                        name: label(row, index),
                                    })
                                "
                                @click="step(row.id, -1)"
                            >
                                <ArrowLeft class="size-4" />
                            </Button>
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                :disabled="index === rows.length - 1"
                                :data-step="`${row.id}:1`"
                                :aria-label="
                                    $t('Move image :name later', {
                                        name: label(row, index),
                                    })
                                "
                                @click="step(row.id, 1)"
                            >
                                <ArrowRight class="size-4" />
                            </Button>
                        </div>
                    </li>
                </ul>
                <div
                    v-if="isDragging"
                    class="rounded-md border-2 border-dashed border-border p-3 text-center text-sm text-text-muted"
                    :class="{ 'border-primary': overEnd }"
                    @dragover.prevent="
                        overEnd = true;
                        overIndex = null;
                    "
                    @dragleave="overEnd = false"
                    @drop.prevent="dropAtEnd"
                >
                    {{ $t('Drop here to move to the end') }}
                </div>
            </div>
            <p v-else class="text-sm text-text-muted">
                {{ $t('No images yet — upload the first photos above.') }}
            </p>
        </CardContent>
    </Card>
</template>
