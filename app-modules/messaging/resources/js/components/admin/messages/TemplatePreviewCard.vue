<script setup lang="ts">
import { watchDebounced } from '@vueuse/core';
import { trans } from 'laravel-vue-i18n';
import { ref } from 'vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { preview as previewTemplate } from '@/routes/admin/messages/templates';

/**
 * The template editor's live preview of the active locale's draft, rendered
 * server-side against a sample payload.
 */
const props = defineProps<{
    templateKey: string;
    locale: string;
    subject: string;
    body: string;
}>();

// The live preview (500ms debounced): a plain XHR, not an Inertia visit —
// this pane refreshes on every keystroke pause and must never touch
// browser history or the page's own props.
const previewHtml = ref('');
const previewError = ref<string | null>(null);
const previewLoading = ref(false);

function xsrfToken(): string | undefined {
    // Only ever called from refreshPreview(), itself only reachable through
    // the debounced watcher below — but `immediate: true` fires it during
    // the component's own setup(), which SSR also runs. `document` does not
    // exist there, and reading it kills the Node SSR process outright
    // rather than failing one request (#338, #325).
    if (typeof document === 'undefined') {
        return undefined;
    }

    const raw = document.cookie
        .split('; ')
        .find((row) => row.startsWith('XSRF-TOKEN='))
        ?.split('=')[1];

    return raw ? decodeURIComponent(raw) : undefined;
}

async function refreshPreview(): Promise<void> {
    const locale = props.locale;
    const token = xsrfToken();

    previewLoading.value = true;

    try {
        const response = await fetch(previewTemplate(props.templateKey).url, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                ...(token ? { 'X-XSRF-TOKEN': token } : {}),
            },
            credentials: 'same-origin',
            body: JSON.stringify({
                subject: props.subject,
                body: props.body,
                locale,
            }),
        });

        const data = (await response.json()) as {
            subject?: string;
            html?: string;
            message?: string;
        };

        if (!response.ok) {
            previewError.value = data.message ?? trans('Preview failed.');
            previewHtml.value = '';

            return;
        }

        previewError.value = null;
        previewHtml.value = data.html ?? '';
    } catch {
        previewError.value = trans('Preview failed.');
    } finally {
        previewLoading.value = false;
    }
}

watchDebounced(
    () => [props.locale, props.subject, props.body],
    () => {
        void refreshPreview();
    },
    { debounce: 500, immediate: true },
);
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Preview') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-3">
            <p class="text-xs text-text-muted">
                {{
                    $t(
                        'Rendered against a sample payload — real mail carries real recipient data.',
                    )
                }}
            </p>
            <p
                v-if="previewError"
                class="rounded-md border border-danger/40 bg-danger/10 p-3 text-sm text-danger"
                role="status"
            >
                {{ previewError }}
            </p>
            <!--
            Sandboxed with no allowances at all (`sandbox=""`): this
            is a brand-controlled template render, and it must not
            run script, submit forms or navigate the console.
        -->
            <iframe
                :srcdoc="previewHtml"
                sandbox=""
                :title="$t('Template preview')"
                class="h-[32rem] w-full rounded-md border border-border bg-surface"
            />
        </CardContent>
    </Card>
</template>
