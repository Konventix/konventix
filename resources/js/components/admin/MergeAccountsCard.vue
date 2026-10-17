<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import UserSearchCombobox from '@/components/admin/UserSearchCombobox.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Label } from '@/components/ui/label';
import {
    merge as mergeUser,
    search as searchUsers,
} from '@/routes/admin/users';
import { preview as previewMerge } from '@/routes/admin/users/merge';

/**
 * #285: merge another account into this one. The operator first previews
 * what would move (a dry run on the server, rolled back), then confirms;
 * the merge button only unlocks for the address the preview was made for.
 * After the merge the same list shows what actually moved.
 *
 * The other account is picked from a search by name, username or e-mail
 * (#486) rather than typed; the server contract stays the e-mail, which a
 * pick writes into the form. Typing again after a pick clears it.
 *
 * The binding of confirm to preview is a client-side UX gate; the server's
 * `ManageUsers` gate on the merge route is the security boundary. The server
 * looks the address up as typed (the request is trimmed, the match is exact
 * and case-sensitive), so the confirm check trims and compares exactly too.
 *
 * `aria-live` and `role="status"` sit on elements that stay mounted; only
 * their content changes, so a screen reader announces the text.
 */
type Report = Konventix.Identity.Data.AccountMergeReportData;

const props = defineProps<{
    userId: string;
    preview: Report | null;
    result: Report | null;
}>();

const form = useForm({ email: props.preview?.email ?? '' });

type Hit = { id: string; name: string; email: string; username: string };

const pickedId = ref('');
const picked = ref<Hit | null>(null);

function onPick(hit: Hit): void {
    picked.value = hit;
    form.email = hit.email;
}

function onPickedId(id: string): void {
    pickedId.value = id;

    if (id === '') {
        picked.value = null;
        form.email = '';
    }
}

const previewMatches = computed(
    () =>
        props.preview !== null &&
        props.preview.email.trim() === form.email.trim(),
);

const shown = computed<Report | null>(
    () => props.result ?? (previewMatches.value ? props.preview : null),
);

function submitPreview(): void {
    form.post(previewMerge(props.userId).url, { preserveScroll: true });
}

function submitMerge(): void {
    form.post(mergeUser(props.userId).url, {
        preserveScroll: true,
        onSuccess: () => {
            form.reset();
            onPickedId('');
        },
    });
}
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Merge accounts') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-4">
            <p class="text-sm text-text-muted">
                {{
                    $t(
                        "Moves a duplicate account's sign-ins, registrations, orders, tickets, memberships, roles and everything else it holds into this one. This account is kept; the other one closes and can no longer sign in.",
                    )
                }}
            </p>
            <form class="flex flex-col gap-3" @submit.prevent="submitPreview">
                <div class="grid gap-2">
                    <Label for="merge-email">
                        {{ $t('Other account') }}
                    </Label>
                    <UserSearchCombobox
                        id="merge-email"
                        :model-value="pickedId"
                        :search-url="
                            (term) => searchUsers({ query: { q: term } }).url
                        "
                        @update:model-value="onPickedId"
                        @pick="onPick"
                    />
                    <p v-if="picked" class="text-sm" data-testid="merge-picked">
                        <span class="font-medium">{{ picked.name }}</span>
                        <span class="ml-1 text-text-muted"
                            >@{{ picked.username }} · {{ picked.email }}</span
                        >
                    </p>
                    <InputError :message="form.errors.email" />
                </div>
                <Button
                    type="submit"
                    variant="outline"
                    class="self-start"
                    :disabled="form.processing || form.email.trim() === ''"
                >
                    {{ $t('Preview the merge') }}
                </Button>
            </form>

            <section
                :class="shown ? 'flex flex-col gap-3' : 'sr-only'"
                aria-live="polite"
                data-testid="merge-report"
            >
                <template v-if="shown">
                    <h3 class="text-sm font-medium">
                        {{
                            shown.dryRun
                                ? $t('What the merge will move')
                                : $t('What the merge moved')
                        }}
                    </h3>
                    <p
                        v-if="shown.moved.length === 0"
                        class="text-sm text-text-muted"
                    >
                        {{ $t('Nothing besides the sign-in methods.') }}
                    </p>
                    <ul v-else class="flex flex-col gap-1 text-sm">
                        <li
                            v-for="line in shown.moved"
                            :key="`${line.module}-${line.what}`"
                            class="flex justify-between gap-4"
                        >
                            <span>{{ $t(line.what) }}</span>
                            <span class="text-text-muted tabular-nums">{{
                                line.count
                            }}</span>
                        </li>
                    </ul>
                    <template v-if="shown.conflicts.length > 0">
                        <h3 class="text-sm font-medium">
                            {{ $t('Held by both accounts') }}
                        </h3>
                        <ul class="flex flex-col gap-2 text-sm">
                            <li
                                v-for="(conflict, index) in shown.conflicts"
                                :key="index"
                            >
                                <span class="font-medium">{{
                                    $t(conflict.what)
                                }}</span>
                                <span
                                    v-if="conflict.detail"
                                    class="ml-1 font-mono"
                                >
                                    {{ conflict.detail }}</span
                                >
                                <span class="text-text-muted">
                                    — {{ $t(conflict.resolution) }}</span
                                >
                            </li>
                        </ul>
                    </template>
                </template>
            </section>

            <p
                :class="shown?.dryRun ? 'text-sm text-warning' : 'sr-only'"
                role="status"
            >
                {{
                    shown?.dryRun
                        ? $t(
                              'Merging moves everything listed above to this account and closes the other one. This cannot be undone.',
                          )
                        : ''
                }}
            </p>
            <Button
                v-if="shown?.dryRun"
                type="button"
                variant="destructive"
                class="self-start"
                :disabled="form.processing || !previewMatches"
                @click="submitMerge"
            >
                {{ $t('Merge into this account') }}
            </Button>
        </CardContent>
    </Card>
</template>
