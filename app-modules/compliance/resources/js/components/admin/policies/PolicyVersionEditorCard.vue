<script setup lang="ts">
import type { InertiaForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import DateTimeField from '@/components/datetime/DateTimeField.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { update as updateVersion } from '@/routes/admin/policy-versions';
import { policyVersionStateLabel } from '../../../lib/labels';
import { toInstant } from '../../../pages/admin/policies/versionForm';
import type { VersionFormValues } from '../../../pages/admin/policies/versionForm';

/**
 * The selected version's editor. The page owns the form (it feeds the
 * unsaved-changes guard and re-seeds on a change of selection); the card owns
 * the submit and the preview toggle.
 */
const props = defineProps<{
    policy: Konventix.Compliance.Data.PolicyEditData;
    selected: Konventix.Compliance.Data.PolicyVersionEditData | null;
    versionForm: InertiaForm<VersionFormValues>;
}>();

/** Same object the page owns: edits land in its form, not in a copy. */
const form = props.versionForm;

const showPreview = ref(false);

function saveVersion(): void {
    if (props.selected === null) {
        return;
    }

    form.transform((data) => ({
        ...data,
        effectiveAt: toInstant(data.effectiveAt),
    })).put(updateVersion(props.selected.id).url, { preserveScroll: true });
}
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>
                {{
                    props.selected
                        ? $t('Version :version', {
                              version: props.selected.version,
                          })
                        : $t('No versions yet')
                }}
            </CardTitle>
        </CardHeader>
        <CardContent>
            <p v-if="props.selected === null" class="text-sm text-text-muted">
                {{ $t('Draft the first version to give this policy a text.') }}
            </p>

            <form
                v-else
                class="flex flex-col gap-4"
                @submit.prevent="saveVersion"
            >
                <p
                    v-if="!props.selected.editable && !props.policy.inherited"
                    class="rounded-md bg-warning/10 p-3 text-sm text-warning"
                    role="status"
                >
                    {{
                        $t(
                            'This version is :state and can no longer be edited — people agreed to this exact text. Draft a new version instead.',
                            {
                                state: policyVersionStateLabel(
                                    props.selected.state,
                                ),
                            },
                        )
                    }}
                </p>

                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div class="grid gap-2">
                        <Label for="version-label">{{ $t('Version') }}</Label>
                        <Input
                            id="version-label"
                            v-model="form.version"
                            :disabled="!props.selected.editable"
                        />
                        <InputError :message="form.errors.version" />
                    </div>
                    <DateTimeField
                        id="version-effective"
                        v-model="form.effectiveAt"
                        :label="$t('Effective from')"
                        :hint="
                            $t(
                                'Before this moment the public page answers 404.',
                            )
                        "
                        :disabled="!props.selected.editable"
                        :error="form.errors.effectiveAt"
                    />
                </div>

                <div class="flex items-center gap-2">
                    <Checkbox
                        id="version-consent"
                        :model-value="form.requiresConsent"
                        :disabled="!props.selected.editable"
                        @update:model-value="
                            (value: boolean | 'indeterminate') => {
                                form.requiresConsent = value === true;
                            }
                        "
                    />
                    <Label for="version-consent">
                        {{ $t('Requires explicit agreement') }}
                    </Label>
                </div>
                <p class="text-xs text-text-muted">
                    {{
                        $t(
                            'A required version puts the consent screen in front of everyone who has not agreed to it, on every route that carries the gate.',
                        )
                    }}
                </p>

                <div class="grid grid-cols-1 gap-2">
                    <Label for="version-lawful-basis">
                        {{ $t('Lawful basis') }}
                    </Label>
                    <Select
                        v-model="form.lawfulBasis"
                        :disabled="!props.selected.editable"
                    >
                        <SelectTrigger id="version-lawful-basis" class="w-full">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="consent">
                                {{
                                    $t(
                                        'Consent — the person may withdraw at any time',
                                    )
                                }}
                            </SelectItem>
                            <SelectItem value="contract">
                                {{ $t('Contract — withdrawal is a request') }}
                            </SelectItem>
                            <SelectItem value="legitimate_interest">
                                {{
                                    $t(
                                        'Legitimate interest — withdrawal is a request',
                                    )
                                }}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                    <InputError :message="form.errors.lawfulBasis" />
                </div>

                <div class="grid gap-2">
                    <div class="flex items-center justify-between">
                        <Label for="version-content">
                            {{ $t('Text (Markdown)') }}
                        </Label>
                        <button
                            type="button"
                            class="text-xs text-text-muted underline hover:text-text"
                            @click="showPreview = !showPreview"
                        >
                            {{
                                showPreview
                                    ? $t('Hide preview')
                                    : $t('Show preview')
                            }}
                        </button>
                    </div>
                    <textarea
                        id="version-content"
                        v-model="form.content"
                        rows="20"
                        :disabled="!props.selected.editable"
                        class="rounded-md border border-border bg-surface px-3 py-2 font-mono text-sm"
                    />
                    <InputError :message="form.errors.content" />
                    <!-- Rendered server-side by PolicyMarkdown, which strips raw HTML. -->
                    <!-- eslint-disable-next-line vue/no-v-html -->
                    <article
                        v-if="showPreview"
                        class="rounded-md border border-border p-3 text-sm"
                        v-html="props.selected.preview"
                    />
                </div>

                <div
                    v-if="props.selected.editable"
                    class="flex items-center gap-3"
                >
                    <Button type="submit" :disabled="form.processing">
                        {{ $t('Save draft') }}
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
        </CardContent>
    </Card>
</template>
