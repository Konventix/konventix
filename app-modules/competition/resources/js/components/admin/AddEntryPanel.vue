<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { store as storeEntry } from '@/routes/admin/competitions/entrants';
import { entryIsComplete } from './addEntry';

/**
 * "Add an entry" (#680, `ManageEntrants`): the organizer enters a person who
 * holds a ticket in their own name, found with the same search the roster
 * editor uses (`people`, a partial reload). A solo contest gets a team of one,
 * a team contest a new team the person captains, named here. The server holds
 * every rule and tells the person; a refusal comes back on `entrant` (shown
 * under the panel by the page) and a taken name on `name`.
 */
const props = defineProps<{
    competitionId: string;
    teamSize: number;
    people: Konventix.Competition.Data.PersonOptionData[];
}>();

const form = useForm({ userId: '', name: '' });
const search = ref('');

let pending: ReturnType<typeof setTimeout> | undefined;

watch(search, (term) => {
    clearTimeout(pending);
    pending = setTimeout(
        () =>
            router.reload({
                only: ['people'],
                data: { search: term },
            }),
        250,
    );
});

function add(userId: string): void {
    form.transform((data) => ({ ...data, userId })).post(
        storeEntry(props.competitionId).url,
        {
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                search.value = '';
            },
        },
    );
}
</script>

<template>
    <section
        class="flex flex-col gap-3 rounded-xl border border-border bg-surface-raised p-4"
        aria-labelledby="add-entry-heading"
    >
        <h2 id="add-entry-heading" class="text-lg font-medium text-text">
            {{ $t('Add an entry') }}
        </h2>
        <p class="text-sm text-text-muted">
            {{
                props.teamSize <= 1
                    ? $t(
                          'Enters a person with a ticket in their own name. They are told by mail.',
                      )
                    : $t(
                          'Enters a person with a ticket in their own name as captain of a new team. They are told by mail and add the rest of the team with its invite code, or you add players here.',
                      )
            }}
        </p>

        <p class="text-sm text-text-muted">
            {{
                $t(
                    'Entering a person locks their ticket, so its holder cannot change. The lock ends when the entry is withdrawn or the competition is over.',
                )
            }}
        </p>

        <div class="grid gap-1">
            <Label for="add-entry-search">{{ $t('Person') }}</Label>
            <Input
                id="add-entry-search"
                v-model="search"
                type="search"
                :placeholder="$t('Name or username')"
                autocomplete="off"
            />
        </div>

        <div class="grid gap-1">
            <Label for="add-entry-name">{{
                props.teamSize <= 1
                    ? $t('Name of the entry (optional)')
                    : $t('Team name')
            }}</Label>
            <Input
                id="add-entry-name"
                v-model="form.name"
                maxlength="80"
                :required="props.teamSize > 1"
                :aria-invalid="form.errors.name ? 'true' : undefined"
                :aria-describedby="
                    form.errors.name ? 'add-entry-name-error' : undefined
                "
            />
            <p v-if="props.teamSize <= 1" class="text-xs text-text-muted">
                {{ $t('Left empty, the entry is named after their handle.') }}
            </p>
            <InputError id="add-entry-name-error" :message="form.errors.name" />
        </div>

        <ul
            v-if="search.length >= 2"
            class="flex flex-col gap-2 text-sm"
            aria-live="polite"
        >
            <li
                v-for="person in props.people"
                :key="person.userId"
                class="flex flex-wrap items-center gap-2"
            >
                <span class="text-text">{{ person.displayName }}</span>
                <span class="text-text-muted">@{{ person.username }}</span>
                <Button
                    size="sm"
                    variant="outline"
                    :disabled="
                        form.processing ||
                        !entryIsComplete(props.teamSize, form.name)
                    "
                    @click="add(person.userId)"
                >
                    {{ $t('Add entry') }}
                    <span class="sr-only">{{ person.displayName }}</span>
                </Button>
            </li>
            <li v-if="props.people.length === 0" class="text-text-muted">
                {{ $t('Nobody with a ticket in their own name matches.') }}
            </li>
        </ul>
    </section>
</template>
