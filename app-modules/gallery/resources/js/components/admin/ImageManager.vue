<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { ArrowLeft, ArrowRight } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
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
import { moveOne, moveSelection } from '../../lib/reorder';
import { uploadFile } from '../../lib/uploadFile';
import type { UploadItem } from '../../lib/uploadQueue';
import { enqueue, nextToStart, retried } from '../../lib/uploadQueue';
import UploadDropZone from './UploadDropZone.vue';

/**
 * A gallery's images (D-GAL-04): bulk upload with progress and retry, a
 * grid to caption, select, move, remove and reorder (drag, or the buttons
 * for the keyboard). While an image is still processing the grid polls the
 * gallery's image list every three seconds and stops when none is.
 */
type Row = {
    -readonly [
        K in keyof Konventix.Gallery.Data.GalleryImageRowData
    ]: Konventix.Gallery.Data.GalleryImageRowData[K];
};

const props = defineProps<{
    galleryId: string;
    images: Row[];
    coverImageId: string | null;
    targets: { id: string; name: string }[];
}>();

const rows = ref<Row[]>(props.images.map((image) => ({ ...image })));

watch(
    () => props.images,
    (next) => {
        rows.value = next.map((image) => ({ ...image }));
    },
);

const ids = computed(() => rows.value.map((row) => row.id));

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
                }
            } else {
                patchItem(key, { status: 'failed', error: answer.message });
            }

            pump();
        });
    }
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
    persistOrder(moveOne(ids.value, id, delta));
}

let dragging: Set<string> | null = null;

function dragStart(event: DragEvent, id: string): void {
    dragging = selected.value.has(id) ? selected.value : new Set([id]);
    event.dataTransfer?.setData('text/plain', id);
}

function drop(index: number): void {
    if (dragging === null) {
        return;
    }

    persistOrder(moveSelection(ids.value, dragging, index));
    dragging = null;
}

/* Captions */

function save(row: Row): void {
    router.patch(
        updateImage({ gallery: props.galleryId, image: row.id }).url,
        { caption: row.caption, alt_text: row.altText },
        { preserveScroll: true, preserveState: true, only: [] },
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
                        <select
                            id="gallery-move-target"
                            v-model="target"
                            class="h-8 rounded-md border border-border bg-surface px-2 text-sm"
                        >
                            <option value="">{{ $t('Move to…') }}</option>
                            <option
                                v-for="option in props.targets"
                                :key="option.id"
                                :value="option.id"
                            >
                                {{ option.name }}
                            </option>
                        </select>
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
                        :class="{ 'border-primary': selected.has(row.id) }"
                        draggable="true"
                        @dragstart="dragStart($event, row.id)"
                        @dragover.prevent
                        @drop.prevent="drop(index)"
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
                        <div class="flex justify-between">
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                :disabled="index === 0"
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
            </div>
            <p v-else class="text-sm text-text-muted">
                {{ $t('No images yet — upload the first photos above.') }}
            </p>
        </CardContent>
    </Card>
</template>
