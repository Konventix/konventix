<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { focusFirstInvalid, useFormField } from '@/composables/useFormField';
import { store } from '@/routes/admin/events/staffing/crew';
import { search as membersSearch } from '@/routes/admin/events/staffing/members';

type Member = {
    userId: string;
    displayName: string | null;
    username: string | null;
};

/**
 * Puts a person on the crew list (#661): one search box over the event
 * brand's members, the same search the shift picker uses (name, handle or
 * email; the server never returns the email), at most twenty results, added on
 * pick. A person already on the list is offered all the same: adding twice
 * changes nothing. No team and no shift is asked for.
 *
 * No unsaved-changes guard: a search term is not an edit.
 */
const props = defineProps<{
    open: boolean;
    eventId: string;
    /** Ids already on the list, shown as such so nobody is added twice by mistake. */
    listed: string[];
}>();

const emit = defineEmits<{ 'update:open': [boolean] }>();

const page = usePage();
const field = useFormField('search', { scope: 'crew-add' });
const root = ref<HTMLElement | null>(null);

const term = ref('');
const results = ref<Member[]>([]);
const searching = ref(false);
const submitting = ref(false);

let timer: ReturnType<typeof setTimeout> | undefined;
let inflight: AbortController | null = null;

const error = computed(
    () => (page.props.errors as Record<string, string | undefined>).userId,
);

async function runSearch(value: string): Promise<void> {
    inflight?.abort();

    if (value.trim() === '') {
        results.value = [];
        searching.value = false;

        return;
    }

    inflight = new AbortController();
    searching.value = true;

    try {
        const response = await fetch(
            membersSearch(props.eventId, { query: { search: value.trim() } })
                .url,
            {
                headers: { Accept: 'application/json' },
                signal: inflight.signal,
            },
        );

        results.value = response.ok
            ? ((await response.json()) as Member[])
            : [];
        searching.value = false;
    } catch (caught) {
        // An aborted search was replaced by a newer one, which owns the state.
        if (!(caught instanceof DOMException && caught.name === 'AbortError')) {
            results.value = [];
            searching.value = false;
        }
    }
}

watch(term, (value) => {
    clearTimeout(timer);
    searching.value = value.trim() !== '';
    timer = setTimeout(() => void runSearch(value), 250);
});

watch(
    () => props.open,
    (open) => {
        if (open) {
            return;
        }

        clearTimeout(timer);
        inflight?.abort();
        term.value = '';
        results.value = [];
        searching.value = false;
    },
);

onBeforeUnmount(() => {
    clearTimeout(timer);
    inflight?.abort();
});

function pick(member: Member): void {
    if (submitting.value) {
        return;
    }

    submitting.value = true;
    router.post(
        store(props.eventId).url,
        { userId: member.userId },
        {
            preserveScroll: true,
            onSuccess: () => emit('update:open', false),
            onError: () => void focusFirstInvalid(root.value),
            onFinish: () => (submitting.value = false),
        },
    );
}
</script>

<template>
    <Dialog
        :open="open"
        @update:open="(value: boolean) => emit('update:open', value)"
    >
        <DialogContent>
            <DialogHeader>
                <DialogTitle>{{ $t('Add to the crew') }}</DialogTitle>
                <DialogDescription>
                    {{
                        $t(
                            'Search the members of this event’s brand by name, handle or email. Everyone on the crew list has entry to the whole event.',
                        )
                    }}
                </DialogDescription>
            </DialogHeader>
            <div ref="root" class="flex flex-col gap-3">
                <div class="grid gap-2">
                    <Label :for="field.id">{{ $t('Member') }}</Label>
                    <Input
                        v-model="term"
                        v-bind="field.inputAttrs(error)"
                        type="search"
                        autocomplete="off"
                    />
                    <InputError :id="field.errorId" :message="error" />
                </div>
                <p role="status" class="text-sm text-text-muted">
                    <template v-if="searching">{{ $t('Searching…') }}</template>
                    <template
                        v-else-if="term.trim() !== '' && results.length === 0"
                    >
                        {{ $t('No member matches this search.') }}
                    </template>
                </p>
                <ul
                    v-if="results.length > 0"
                    class="flex max-h-72 flex-col gap-1 overflow-y-auto"
                >
                    <li v-for="member in results" :key="member.userId">
                        <Button
                            type="button"
                            variant="ghost"
                            class="w-full justify-start"
                            :disabled="submitting"
                            @click="pick(member)"
                        >
                            <span class="font-medium">
                                {{ member.displayName ?? $t('Unnamed member') }}
                            </span>
                            <span
                                v-if="member.username"
                                class="text-text-muted"
                            >
                                @{{ member.username }}
                            </span>
                            <span
                                v-if="listed.includes(member.userId)"
                                class="ml-auto text-xs text-text-muted"
                            >
                                {{ $t('Already on the crew') }}
                            </span>
                        </Button>
                    </li>
                </ul>
            </div>
        </DialogContent>
    </Dialog>
</template>
