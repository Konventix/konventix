<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { Plus } from '@lucide/vue';
import { ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { formatDateTime, withZoneName } from '@/lib/datetime';
import { edit as editPolicy } from '@/routes/admin/policies';
import { store as storeVersion } from '@/routes/admin/policy-versions';
import { policyVersionStateLabel } from '../../../lib/labels';
import { toInstant } from '../../../pages/admin/policies/versionForm';

/** The version list and the "New draft version" dialog, which owns its form. */
const props = defineProps<{
    policy: Konventix.Compliance.Data.PolicyEditData;
    versions: Konventix.Compliance.Data.PolicyVersionLineData[];
    selected: Konventix.Compliance.Data.PolicyVersionEditData | null;
}>();

const stateClasses: Record<
    Konventix.Compliance.Enums.PolicyVersionState,
    string
> = {
    draft: 'bg-subtle text-text-muted',
    published: 'bg-success/15 text-success',
    superseded: 'bg-warning/15 text-warning',
};

const draftOpen = ref(false);

const draftForm = useForm({
    version: '',
    content: '',
    requiresConsent: true,
    lawfulBasis: 'consent',
    effectiveAt: '',
});

function createDraft(): void {
    draftForm
        .transform((data) => ({
            ...data,
            effectiveAt: toInstant(data.effectiveAt),
        }))
        .post(storeVersion(props.policy.id).url, {
            onSuccess: () => {
                draftForm.reset();
                draftOpen.value = false;
            },
        });
}

function openVersion(id: string): void {
    router.get(
        editPolicy(props.policy.id).url,
        { version: id },
        { preserveScroll: true, preserveState: false },
    );
}
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Versions') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-3">
            <button
                v-for="version in props.versions"
                :key="version.id"
                type="button"
                class="flex flex-col gap-1 rounded-md border p-3 text-left"
                :class="
                    version.id === props.selected?.id
                        ? 'border-accent'
                        : 'border-border hover:bg-surface-muted'
                "
                @click="openVersion(version.id)"
            >
                <span class="flex items-center justify-between">
                    <span class="font-medium">
                        {{ version.version }}
                    </span>
                    <span
                        class="inline-flex rounded-full px-2 py-0.5 text-xs font-medium"
                        :class="stateClasses[version.state]"
                    >
                        {{ policyVersionStateLabel(version.state) }}
                    </span>
                </span>
                <span class="text-xs text-text-muted">
                    <time
                        v-if="version.effectiveAt"
                        :datetime="version.effectiveAt"
                        >{{
                            formatDateTime(version.effectiveAt, withZoneName)
                        }}</time
                    >
                    <template v-else>{{ $t('no date') }}</template>
                    ·
                    {{
                        $tChoice(
                            '{1} :count agreement|[0,*] :count agreements',
                            version.consents,
                        )
                    }}
                </span>
            </button>

            <p
                v-if="props.versions.length === 0"
                class="text-sm text-text-muted"
            >
                {{ $t('No versions yet.') }}
            </p>

            <Dialog v-if="!props.policy.inherited" v-model:open="draftOpen">
                <DialogTrigger as-child>
                    <Button variant="outline">
                        <Plus class="size-4" />
                        {{ $t('New draft version') }}
                    </Button>
                </DialogTrigger>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{{ $t('New version') }}</DialogTitle>
                    </DialogHeader>
                    <form
                        class="flex flex-col gap-4"
                        @submit.prevent="createDraft"
                    >
                        <div class="grid gap-2">
                            <Label for="draft-version">
                                {{ $t('Version label') }}
                            </Label>
                            <Input
                                id="draft-version"
                                v-model="draftForm.version"
                                :placeholder="'2026-01'"
                            />
                            <InputError :message="draftForm.errors.version" />
                        </div>
                        <div class="grid gap-2">
                            <Label for="draft-content">
                                {{ $t('Text (Markdown)') }}
                            </Label>
                            <textarea
                                id="draft-content"
                                v-model="draftForm.content"
                                rows="8"
                                class="rounded-md border border-border bg-surface px-3 py-2 font-mono text-sm"
                            />
                            <InputError :message="draftForm.errors.content" />
                        </div>
                        <div class="flex items-center gap-2">
                            <Checkbox
                                id="draft-consent"
                                :model-value="draftForm.requiresConsent"
                                @update:model-value="
                                    (value: boolean | 'indeterminate') => {
                                        draftForm.requiresConsent =
                                            value === true;
                                    }
                                "
                            />
                            <Label for="draft-consent">
                                {{ $t('Requires explicit agreement') }}
                            </Label>
                        </div>
                        <div class="grid gap-2">
                            <Label for="draft-lawful-basis">
                                {{ $t('Lawful basis') }}
                            </Label>
                            <Select v-model="draftForm.lawfulBasis">
                                <SelectTrigger
                                    id="draft-lawful-basis"
                                    class="w-full"
                                >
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
                                        {{
                                            $t(
                                                'Contract — withdrawal is a request',
                                            )
                                        }}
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
                            <InputError
                                :message="draftForm.errors.lawfulBasis"
                            />
                        </div>
                        <Button type="submit" :disabled="draftForm.processing">
                            {{ $t('Create draft') }}
                        </Button>
                    </form>
                </DialogContent>
            </Dialog>
        </CardContent>
    </Card>
</template>
