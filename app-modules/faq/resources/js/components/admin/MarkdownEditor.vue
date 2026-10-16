<script setup lang="ts">
import { useHttp } from '@inertiajs/vue3';
import { ImagePlus } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, useId } from 'vue';
import MediaAdminController from '@/actions/Konventix/Platform/Http/Controllers/Admin/MediaAdminController';
import {
    ACCEPT_ATTRIBUTE,
    refuseUploadCandidate,
} from '@/components/admin/mediaPickerUpload';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { preview as previewRoute } from '@/routes/admin/faq';
import { insertImageMarkdown } from '../../lib/markdownEditor';

/**
 * The answer's Markdown editor: a Write tab with an image upload (the
 * brand's media quick-store; the picture lands in the text as
 * `![alt](media:<id>)`) and a Preview tab that shows the server's rendering,
 * the same pipeline the public page uses.
 *
 * Uploading needs the media permission, which an FAQ editor does not
 * necessarily hold: without it the button is disabled and says why.
 */
type MediaItem = Konventix.Platform.Data.MediaItemData;
type Tab = 'write' | 'preview';

const props = defineProps<{
    modelValue: string;
    brandId: string;
    canUploadImages: boolean;
    /** The id and `aria-*` pair from `useFormField().inputAttrs()`, for the textarea. */
    fieldAttrs?: Record<string, string | undefined>;
}>();

const emit = defineEmits<{ (e: 'update:modelValue', value: string): void }>();

const uid = useId();
const tabs: { value: Tab; label: () => string }[] = [
    { value: 'write', label: () => trans('Write') },
    { value: 'preview', label: () => trans('Preview') },
];
const tab = ref<Tab>('write');
const tabButtons = ref<HTMLButtonElement[]>([]);

function selectTab(next: Tab, focus = false): void {
    tab.value = next;

    if (next === 'preview') {
        void loadPreview();
    }

    if (focus) {
        tabButtons.value[tabs.findIndex((t) => t.value === next)]?.focus();
    }
}

function onTabKey(event: KeyboardEvent): void {
    const index = tabs.findIndex((t) => t.value === tab.value);
    const target = {
        ArrowRight: (index + 1) % tabs.length,
        ArrowLeft: (index - 1 + tabs.length) % tabs.length,
        Home: 0,
        End: tabs.length - 1,
    }[event.key];

    if (target === undefined) {
        return;
    }

    event.preventDefault();
    selectTab(tabs[target].value, true);
}

// Write: the text and the image upload.
const textarea = ref<InstanceType<typeof Textarea> | null>(null);
const fileInput = ref<HTMLInputElement | null>(null);
const alt = ref('');
const uploadError = ref<string | null>(null);
const uploadHintId = `${uid}-upload-hint`;
const altId = `${uid}-alt`;
const uploadErrorId = `${uid}-upload-error`;

const upload = useHttp<
    { brand_id: string; file: File | null; alt_text: string },
    MediaItem
>({ brand_id: '', file: null, alt_text: '' });

function chooseFile(): void {
    fileInput.value?.click();
}

function onFile(event: Event): void {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0] ?? null;
    input.value = '';

    if (file === null || upload.processing) {
        return;
    }

    uploadError.value = refuseUploadCandidate(file);

    if (uploadError.value !== null) {
        return;
    }

    upload.brand_id = props.brandId;
    upload.file = file;
    upload.alt_text = alt.value;

    // `post()` rejects after the callbacks ran; the sentence they set is the answer.
    upload
        .post(MediaAdminController.quickStore.url(), {
            onSuccess: (item) => {
                insertImage(item.id);
                alt.value = '';
            },
            onError: (errors) => {
                uploadError.value =
                    Object.values(errors as Record<string, string>)[0] ??
                    trans('The upload was refused.');
            },
            onNetworkError: () => {
                uploadError.value = trans(
                    'The upload did not reach the server. Try again.',
                );
            },
            onHttpException: () => {
                uploadError.value = trans(
                    'The upload failed on the server. Try again.',
                );
            },
        })
        .catch(() => undefined);
}

function insertImage(mediaId: string): void {
    const element = textarea.value?.$el as HTMLTextAreaElement | undefined;
    const start = element?.selectionStart ?? props.modelValue.length;
    const end = element?.selectionEnd ?? props.modelValue.length;
    const result = insertImageMarkdown(
        props.modelValue,
        start,
        end,
        mediaId,
        alt.value,
    );

    emit('update:modelValue', result.value);

    // The caret moves once Vue has written the new text into the textarea.
    requestAnimationFrame(() => {
        element?.focus();
        element?.setSelectionRange(result.caret, result.caret);
    });
}

// Preview: what the server renders for the current text.
const previewHtml = ref('');
const previewError = ref<string | null>(null);
const previewLoading = ref(false);
let previewRun = 0;

const preview = useHttp<{ brand_id: string; answer: string }, { html: string }>(
    {
        brand_id: '',
        answer: '',
    },
);

const previewEmpty = computed(() => props.modelValue.trim() === '');

async function loadPreview(): Promise<void> {
    previewError.value = null;

    if (previewEmpty.value) {
        previewHtml.value = '';

        return;
    }

    const run = ++previewRun;
    previewLoading.value = true;
    preview.brand_id = props.brandId;
    preview.answer = props.modelValue;

    // A slower, older answer must not overwrite a newer one.
    await preview
        .post(previewRoute().url, {
            onSuccess: (response) => {
                if (run === previewRun) {
                    previewHtml.value = response.html;
                }
            },
            onError: () => {
                if (run === previewRun) {
                    previewError.value = trans(
                        'The preview could not be loaded.',
                    );
                }
            },
            onNetworkError: () => {
                if (run === previewRun) {
                    previewError.value = trans(
                        'The preview could not be loaded.',
                    );
                }
            },
            onHttpException: () => {
                if (run === previewRun) {
                    previewError.value = trans(
                        'The preview could not be loaded.',
                    );
                }
            },
        })
        .catch(() => undefined);

    if (run === previewRun) {
        previewLoading.value = false;
    }
}
</script>

<template>
    <div class="grid gap-3">
        <div
            role="tablist"
            :aria-label="trans('Answer')"
            class="inline-flex w-fit rounded-lg border border-border p-1"
        >
            <button
                v-for="option in tabs"
                :id="`${uid}-tab-${option.value}`"
                :key="option.value"
                ref="tabButtons"
                type="button"
                role="tab"
                :aria-selected="tab === option.value"
                :aria-controls="`${uid}-panel-${option.value}`"
                :tabindex="tab === option.value ? 0 : -1"
                :class="[
                    'rounded-md px-3 py-1 text-sm transition',
                    tab === option.value
                        ? 'bg-accent text-on-accent'
                        : 'text-text-muted hover:text-text',
                ]"
                @click="selectTab(option.value)"
                @keydown="onTabKey"
            >
                {{ option.label() }}
            </button>
        </div>

        <div
            v-show="tab === 'write'"
            :id="`${uid}-panel-write`"
            role="tabpanel"
            :aria-labelledby="`${uid}-tab-write`"
            class="grid gap-3"
        >
            <Textarea
                ref="textarea"
                v-bind="fieldAttrs"
                :model-value="modelValue"
                rows="12"
                class="font-mono"
                @update:model-value="
                    emit('update:modelValue', String($event ?? ''))
                "
            />

            <div class="flex flex-wrap items-end gap-3">
                <div class="grid gap-1">
                    <Label :for="altId">{{ $t('Image description') }}</Label>
                    <Input :id="altId" v-model="alt" maxlength="200" />
                </div>
                <input
                    ref="fileInput"
                    type="file"
                    class="hidden"
                    tabindex="-1"
                    :accept="ACCEPT_ATTRIBUTE"
                    @change="onFile"
                />
                <Button
                    type="button"
                    variant="outline"
                    :disabled="!canUploadImages || upload.processing"
                    :aria-describedby="
                        [
                            canUploadImages ? null : uploadHintId,
                            uploadError ? uploadErrorId : null,
                        ]
                            .filter(Boolean)
                            .join(' ') || undefined
                    "
                    @click="chooseFile"
                >
                    <ImagePlus class="size-4" />
                    {{ $t('Insert image') }}
                </Button>
            </div>
            <p
                v-if="!canUploadImages"
                :id="uploadHintId"
                class="text-xs text-text-muted"
            >
                {{
                    $t(
                        'You need the permission to manage media to upload images.',
                    )
                }}
            </p>
            <InputError
                :id="uploadErrorId"
                :message="uploadError ?? undefined"
            />
        </div>

        <div
            v-show="tab === 'preview'"
            :id="`${uid}-panel-preview`"
            role="tabpanel"
            tabindex="0"
            :aria-labelledby="`${uid}-tab-preview`"
            class="min-h-24 rounded-md border border-border p-3 text-sm text-text"
        >
            <p v-if="previewEmpty" class="text-text-muted">
                {{ $t('Nothing to preview yet.') }}
            </p>
            <p v-else-if="previewLoading" role="status" class="text-text-muted">
                {{ $t('Loading the preview…') }}
            </p>
            <p v-else-if="previewError" role="alert" class="text-danger">
                {{ previewError }}
            </p>
            <!-- Rendered server-side by FaqMarkdown, which strips raw HTML. -->
            <!-- eslint-disable-next-line vue/no-v-html -->
            <div v-else class="faq-preview" v-html="previewHtml" />
        </div>
    </div>
</template>

<style scoped>
.faq-preview :deep(p + p) {
    margin-top: 0.5rem;
}

.faq-preview :deep(a) {
    text-decoration: underline;
}

.faq-preview :deep(img) {
    max-width: 100%;
    height: auto;
}
</style>
