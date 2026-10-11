<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { ArrowDown, ArrowUp, Plus, X } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, useId } from 'vue';
import MediaPicker from '@/components/admin/MediaPicker.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { Textarea } from '@/components/ui/textarea';
import { useAdminCapabilities } from '@/composables/useAdminCapabilities';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { update as updatePrizes } from '@/routes/admin/competitions/prizes';
import { blankRow, moveRow, payloadOf, rowsOf } from './prizeRows';

/**
 * Competition › Prizes (competition sponsors and prizes design §4,
 * D-CSP-02): the competition's prizes in order — placement, prize text,
 * optional description, picture and sponsor — with up/down, add, remove and
 * one save (ADR-0038 guard). Nothing here decides who wins (D-CSP-03).
 *
 * The "Provided by" select appears only when the brand offers sponsors
 * (Sponsoring on, R10); a stored sponsor the list no longer offers stays
 * selected as "Unknown sponsor" and is kept on save.
 */
const props = defineProps<{
    competitionId: string;
    panel: Konventix.Competition.Data.PrizesPanelData;
    canManage: boolean;
}>();

const { canManageMedia } = useAdminCapabilities();
const id = useId();

const form = useForm({ prizes: rowsOf(props.panel.prizes) });

useUnsavedChanges(() => form.isDirty);

const offersSponsors = computed(() => props.panel.sponsors.length > 0);
const offered = computed(
    () => new Set(props.panel.sponsors.map((sponsor) => sponsor.id)),
);

function errorFor(index: number, field: string): string | undefined {
    return (form.errors as Record<string, string>)[`prizes.${index}.${field}`];
}

const listError = computed(
    () => (form.errors as Record<string, string>).prizes,
);

function rowName(index: number): string {
    const placement = form.prizes[index]?.placement.trim() ?? '';

    return placement !== ''
        ? placement
        : trans('Prize :number', { number: String(index + 1) });
}

function move(index: number, delta: -1 | 1): void {
    // Errors are keyed by row index (`prizes.1.prize`); once rows move they
    // would sit under the wrong row.
    form.clearErrors();
    form.prizes = moveRow(form.prizes, index, delta);
}

function add(): void {
    form.prizes = [...form.prizes, blankRow()];
}

function remove(index: number): void {
    form.clearErrors();
    form.prizes = form.prizes.filter((_, position) => position !== index);
}

function sponsorLabel(
    sponsor: Konventix.Platform.Data.SponsorChoiceData,
): string {
    return sponsor.active
        ? sponsor.name
        : trans(':name (inactive)', { name: sponsor.name });
}

function submit(): void {
    form.transform((data) => ({ prizes: payloadOf(data.prizes) })).put(
        updatePrizes(props.competitionId).url,
        {
            preserveScroll: true,
            onSuccess: () => form.defaults(),
        },
    );
}
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Prizes') }}</CardTitle>
        </CardHeader>
        <CardContent>
            <form
                class="flex flex-col gap-4"
                novalidate
                @submit.prevent="submit"
            >
                <p class="text-sm text-text-muted">
                    {{
                        $t(
                            'Shown on the competition page, in the tournament overview and in the live hub once the competition is published.',
                        )
                    }}
                </p>

                <p
                    v-if="form.prizes.length === 0"
                    class="text-sm text-text-muted"
                >
                    {{ $t('No prizes yet.') }}
                </p>

                <fieldset :disabled="!props.canManage" class="contents">
                    <ol class="flex flex-col gap-4">
                        <li
                            v-for="(row, index) in form.prizes"
                            :key="row.key"
                            class="grid gap-3 rounded-md border border-border bg-surface p-3 md:grid-cols-2"
                        >
                            <div class="grid gap-2">
                                <Label :for="`${id}-${row.key}-placement`">{{
                                    $t('Placement')
                                }}</Label>
                                <Input
                                    :id="`${id}-${row.key}-placement`"
                                    v-model="row.placement"
                                    maxlength="60"
                                    :placeholder="$t('e.g. 1st place')"
                                />
                                <InputError
                                    :message="errorFor(index, 'placement')"
                                />
                            </div>
                            <div class="grid gap-2">
                                <Label :for="`${id}-${row.key}-prize`">{{
                                    $t('Prize')
                                }}</Label>
                                <Input
                                    :id="`${id}-${row.key}-prize`"
                                    v-model="row.prize"
                                    maxlength="160"
                                    :placeholder="$t('e.g. 50 € voucher')"
                                />
                                <InputError
                                    :message="errorFor(index, 'prize')"
                                />
                            </div>
                            <div class="grid gap-2 md:col-span-2">
                                <Label :for="`${id}-${row.key}-description`">{{
                                    $t('Description (optional)')
                                }}</Label>
                                <Textarea
                                    :id="`${id}-${row.key}-description`"
                                    v-model="row.description"
                                    rows="2"
                                    maxlength="500"
                                />
                                <InputError
                                    :message="errorFor(index, 'description')"
                                />
                            </div>
                            <div class="grid gap-2">
                                <MediaPicker
                                    v-model="row.imageMediaId"
                                    :label="$t('Picture (optional)')"
                                    :media="props.panel.media"
                                    :brand-id="props.panel.brandId"
                                    :can-upload="canManageMedia"
                                />
                                <InputError
                                    :message="errorFor(index, 'imageMediaId')"
                                />
                            </div>
                            <div v-if="offersSponsors" class="grid gap-2">
                                <Label :for="`${id}-${row.key}-sponsor`">{{
                                    $t('Provided by')
                                }}</Label>
                                <NativeSelect
                                    :id="`${id}-${row.key}-sponsor`"
                                    v-model="row.sponsorId"
                                >
                                    <option :value="null">
                                        {{ $t('No sponsor') }}
                                    </option>
                                    <option
                                        v-if="
                                            row.sponsorId !== null &&
                                            !offered.has(row.sponsorId)
                                        "
                                        :value="row.sponsorId"
                                    >
                                        {{ $t('Unknown sponsor') }}
                                    </option>
                                    <option
                                        v-for="sponsor in props.panel.sponsors"
                                        :key="sponsor.id"
                                        :value="sponsor.id"
                                    >
                                        {{ sponsorLabel(sponsor) }}
                                    </option>
                                </NativeSelect>
                                <InputError
                                    :message="errorFor(index, 'sponsorId')"
                                />
                            </div>
                            <div
                                v-if="props.canManage"
                                class="flex items-center gap-1 md:col-span-2"
                            >
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    :disabled="index === 0"
                                    :aria-label="
                                        $t('Move :name up', {
                                            name: rowName(index),
                                        })
                                    "
                                    @click="move(index, -1)"
                                >
                                    <ArrowUp class="size-4" />
                                </Button>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    :disabled="index === form.prizes.length - 1"
                                    :aria-label="
                                        $t('Move :name down', {
                                            name: rowName(index),
                                        })
                                    "
                                    @click="move(index, 1)"
                                >
                                    <ArrowDown class="size-4" />
                                </Button>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    :aria-label="
                                        $t('Remove :name', {
                                            name: rowName(index),
                                        })
                                    "
                                    @click="remove(index)"
                                >
                                    <X class="size-4" />
                                </Button>
                            </div>
                        </li>
                    </ol>
                </fieldset>

                <InputError :message="listError" />

                <div
                    v-if="props.canManage"
                    class="flex flex-wrap items-center gap-3"
                >
                    <Button type="button" variant="secondary" @click="add">
                        <Plus class="size-4" />
                        {{ $t('Add a prize') }}
                    </Button>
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
            </form>
        </CardContent>
    </Card>
</template>
