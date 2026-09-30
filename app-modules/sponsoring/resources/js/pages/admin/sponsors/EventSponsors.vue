<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ArrowDown, ArrowLeft, ArrowUp, Plus, X } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { show as showEvent } from '@/routes/admin/events';
import { update as updateEventSponsors } from '@/routes/admin/events/sponsors';
import SponsorOptionRow from '../../../components/SponsorOptionRow.vue';
import { moveDown, moveUp, withId, withoutId } from '../../../lib/order';

/**
 * Event › Sponsors (event sponsors design §4, D-SPO-03): the event's pick
 * of its brand's sponsors, in the order the event page and the live hub
 * show them. Up/down and remove on the chosen list, "Add" on the others,
 * one save for choice and order (ADR-0038 guard).
 *
 * An inactive chosen sponsor stays in the list with a muted badge: it is
 * hidden while the event runs and shown once it has ended (D-SPO-04).
 */
type Option = Konventix.Sponsoring.Data.SponsorOptionData;

const props = defineProps<{
    page: Konventix.Sponsoring.Data.EventSponsorsPageData;
}>();

const options = computed(
    () =>
        new Map<string, Option>(
            [...props.page.selected, ...props.page.available].map((option) => [
                option.id,
                option,
            ]),
        ),
);

const form = useForm({
    sponsorIds: props.page.selected.map((option) => option.id),
});

useUnsavedChanges(() => form.isDirty);

/**
 * The chosen ids the options still know. A sponsor deleted since the page
 * loaded stays in `form.sponsorIds` but is invisible; moves and the save
 * work from this list so its absence cannot shift an index or fail the save.
 */
const knownIds = computed<string[]>(() =>
    form.sponsorIds.filter((id) => options.value.has(id)),
);

const chosen = computed<Option[]>(() =>
    knownIds.value.map((id) => options.value.get(id) as Option),
);

const others = computed<Option[]>(() =>
    [...options.value.values()]
        .filter((option) => !form.sponsorIds.includes(option.id))
        .sort((a, b) => a.name.localeCompare(b.name)),
);

const selectionError = computed(
    () =>
        Object.entries(form.errors as Record<string, string>).find(([key]) =>
            key.startsWith('sponsorIds'),
        )?.[1],
);

/** Why an inactive chosen sponsor is not on show (D-SPO-04). */
function inactiveBadge(option: Option): string | null {
    if (option.active) {
        return null;
    }

    return props.page.hasEnded
        ? trans('Inactive')
        : trans('Hidden while the event has not ended');
}

function up(index: number): void {
    form.sponsorIds = moveUp(knownIds.value, index);
}

function down(index: number): void {
    form.sponsorIds = moveDown(knownIds.value, index);
}

function remove(id: string): void {
    form.sponsorIds = withoutId(form.sponsorIds, id);
}

function add(id: string): void {
    form.sponsorIds = withId(form.sponsorIds, id);
}

function submit(): void {
    form.transform((data) => ({
        ...data,
        sponsorIds: knownIds.value,
    })).put(updateEventSponsors(props.page.eventId).url, {
        preserveScroll: true,
    });
}
</script>

<template>
    <Head :title="$t('Sponsors — :name', { name: props.page.eventName })" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Sponsors — :name', { name: props.page.eventName })"
            :description="props.page.brandName"
        >
            <Button variant="outline" as-child>
                <Link :href="showEvent(props.page.eventId).url">
                    <ArrowLeft class="size-4" />
                    {{ $t('Back to the event') }}
                </Link>
            </Button>
        </AdminPageHeader>

        <form class="grid gap-6 lg:grid-cols-2" @submit.prevent="submit">
            <Card>
                <CardHeader>
                    <CardTitle>{{ $t('Chosen sponsors') }}</CardTitle>
                </CardHeader>
                <CardContent class="grid gap-3">
                    <p class="text-sm text-text-muted">
                        {{
                            $t(
                                'Shown in this order on the event page and in the live hub.',
                            )
                        }}
                    </p>
                    <p
                        v-if="chosen.length === 0"
                        class="text-sm text-text-muted"
                    >
                        {{ $t('No sponsor chosen yet.') }}
                    </p>
                    <ol v-else class="flex flex-col gap-2">
                        <SponsorOptionRow
                            v-for="(option, index) in chosen"
                            :key="option.id"
                            :option="option"
                            :badge="inactiveBadge(option)"
                        >
                            <template #actions>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    :disabled="index === 0"
                                    :aria-label="
                                        $t('Move :name up', {
                                            name: option.name,
                                        })
                                    "
                                    @click="up(index)"
                                >
                                    <ArrowUp class="size-4" />
                                </Button>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    :disabled="index === chosen.length - 1"
                                    :aria-label="
                                        $t('Move :name down', {
                                            name: option.name,
                                        })
                                    "
                                    @click="down(index)"
                                >
                                    <ArrowDown class="size-4" />
                                </Button>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    :aria-label="
                                        $t('Remove :name', {
                                            name: option.name,
                                        })
                                    "
                                    @click="remove(option.id)"
                                >
                                    <X class="size-4" />
                                </Button>
                            </template>
                        </SponsorOptionRow>
                    </ol>
                    <InputError :message="selectionError" />
                    <div class="flex items-center gap-3">
                        <Button type="submit" :disabled="form.processing">
                            {{ $t('Save') }}
                        </Button>
                        <span
                            v-if="form.isDirty"
                            role="status"
                            class="text-sm text-warning"
                        >
                            {{ $t('Unsaved changes') }}
                        </span>
                    </div>
                </CardContent>
            </Card>

            <Card>
                <CardHeader>
                    <CardTitle>{{
                        $t('Other sponsors of this brand')
                    }}</CardTitle>
                </CardHeader>
                <CardContent class="grid gap-3">
                    <p
                        v-if="others.length === 0"
                        class="text-sm text-text-muted"
                    >
                        {{
                            options.size === 0
                                ? $t('This brand has no sponsors yet.')
                                : $t('Every sponsor of this brand is chosen.')
                        }}
                    </p>
                    <ul v-else class="flex flex-col gap-2">
                        <SponsorOptionRow
                            v-for="option in others"
                            :key="option.id"
                            :option="option"
                            :badge="option.active ? null : $t('Inactive')"
                        >
                            <template #actions>
                                <Button
                                    type="button"
                                    variant="secondary"
                                    size="sm"
                                    :aria-label="
                                        $t('Add :name', { name: option.name })
                                    "
                                    @click="add(option.id)"
                                >
                                    <Plus class="size-4" />
                                    {{ $t('Add') }}
                                </Button>
                            </template>
                        </SponsorOptionRow>
                    </ul>
                </CardContent>
            </Card>
        </form>
    </div>
</template>
