<script setup lang="ts">
/**
 * A brand's theme settings (D-THM-06): the theme visitors see by default,
 * the catalogue themes signed-in members may choose, and the reset that
 * sends every member back to the default — confirmed with the number of
 * choices it removes.
 */
import { router, useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { useConfirm } from '@/composables/useConfirm';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { resetChoices } from '@/routes/admin/brands/theme';
import { update as updateSettings } from '@/routes/admin/brands/theme/settings';

const props = defineProps<{
    brand: Konventix.Platform.Data.BrandSummaryData;
    settings: Konventix.Platform.Data.BrandThemeSettingsViewData;
}>();

/** The select's value for "the brand's own theme". */
const BRAND_THEME = '';

const open = ref(false);

/**
 * The stored default as the form holds it: the brand theme is `null`, and so
 * is any id the picker cannot show (no longer offered), so the form is not
 * dirty at the start and never submits a stale id.
 */
function formDefault(): string | null {
    const id = props.settings.defaultThemeId;

    return id !== null &&
        id !== props.settings.brandThemeId &&
        props.settings.offeredThemeIds.includes(id)
        ? id
        : null;
}

const form = useForm<{
    defaultThemeId: string | null;
    offeredThemeIds: string[];
}>({
    defaultThemeId: formDefault(),
    offeredThemeIds: [...props.settings.offeredThemeIds],
});

useUnsavedChanges(() => open.value && form.isDirty);

const defaultOptions = computed(() => [
    {
        value: BRAND_THEME,
        label: trans('Brand theme (:brand)', { brand: props.brand.name }),
    },
    ...props.settings.catalogue
        .filter((theme) => form.offeredThemeIds.includes(theme.id))
        .map((theme) => ({ value: theme.id, label: theme.name })),
]);

const defaultValue = computed<string>(() =>
    form.defaultThemeId === null ||
    form.defaultThemeId === props.settings.brandThemeId
        ? BRAND_THEME
        : form.defaultThemeId,
);

function setDefault(event: Event): void {
    const value = (event.target as HTMLSelectElement).value;

    form.defaultThemeId = value === BRAND_THEME ? null : value;
}

function setOffered(themeId: string, on: boolean): void {
    const chosen = new Set(form.offeredThemeIds);

    if (on) {
        chosen.add(themeId);
    } else {
        chosen.delete(themeId);
    }

    form.offeredThemeIds = props.settings.catalogue
        .map((theme) => theme.id)
        .filter((id) => chosen.has(id));

    if (!on && form.defaultThemeId === themeId) {
        form.defaultThemeId = null;
    }
}

function submit(): void {
    form.put(updateSettings(props.brand.id).url, {
        preserveScroll: true,
        onSuccess: () => {
            form.defaults({
                defaultThemeId: formDefault(),
                offeredThemeIds: [...props.settings.offeredThemeIds],
            });
            form.reset();
            open.value = false;
        },
    });
}

const ask = useConfirm();

async function resetMembers(): Promise<void> {
    if (
        !(await ask({
            title: trans(
                'Reset :count stored theme choices for :brand? Every member sees the default theme until they choose again.',
                {
                    count: String(props.settings.choiceCount),
                    brand: props.brand.name,
                },
            ),
            confirmLabel: trans('Reset'),
            destructive: true,
        }))
    ) {
        return;
    }

    router.post(resetChoices(props.brand.id).url, {}, { preserveScroll: true });
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogTrigger as-child>
            <Button type="button" variant="outline">{{
                $t('Theme settings')
            }}</Button>
        </DialogTrigger>
        <DialogContent class="sm:max-w-lg">
            <DialogHeader>
                <DialogTitle>{{ $t('Theme settings') }}</DialogTitle>
                <DialogDescription>
                    {{
                        $t(
                            'Signed-in members can choose any offered theme in their settings; everyone else sees the default.',
                        )
                    }}
                </DialogDescription>
            </DialogHeader>

            <form class="grid gap-4" novalidate @submit.prevent="submit">
                <fieldset class="grid gap-2">
                    <legend class="text-sm font-medium">
                        {{ $t('Offered themes') }}
                    </legend>
                    <p
                        v-if="settings.catalogue.length === 0"
                        class="text-sm text-text-muted"
                    >
                        {{
                            $t(
                                'No catalogue themes yet. The operator creates them under Themes.',
                            )
                        }}
                    </p>
                    <label
                        v-for="theme in settings.catalogue"
                        :key="theme.id"
                        class="flex items-center gap-2 text-sm"
                    >
                        <Checkbox
                            :model-value="
                                form.offeredThemeIds.includes(theme.id)
                            "
                            @update:model-value="
                                (value: boolean | 'indeterminate') =>
                                    setOffered(theme.id, value === true)
                            "
                        />
                        {{ theme.name }}
                    </label>
                    <InputError :message="form.errors.offeredThemeIds" />
                </fieldset>

                <div class="grid gap-1.5">
                    <Label for="brand-theme-default">{{
                        $t('Default theme')
                    }}</Label>
                    <select
                        id="brand-theme-default"
                        class="h-9 rounded-md border border-input bg-surface px-3 text-sm text-text"
                        :value="defaultValue"
                        :aria-invalid="
                            form.errors.defaultThemeId ? 'true' : undefined
                        "
                        @change="setDefault"
                    >
                        <option
                            v-for="option in defaultOptions"
                            :key="option.value"
                            :value="option.value"
                        >
                            {{ option.label }}
                        </option>
                    </select>
                    <InputError :message="form.errors.defaultThemeId" />
                </div>

                <div class="flex items-center gap-3">
                    <Button type="submit" :disabled="form.processing">
                        {{ form.processing ? $t('Saving…') : $t('Save') }}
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

            <section
                aria-labelledby="theme-reset-heading"
                class="grid gap-2 border-t border-border pt-4"
            >
                <h3 id="theme-reset-heading" class="text-sm font-medium">
                    {{ $t("Reset members' theme choices") }}
                </h3>
                <p class="text-xs text-text-muted">
                    {{
                        $t('Stored member choices: :count', {
                            count: String(settings.choiceCount),
                        })
                    }}
                </p>
                <Button
                    type="button"
                    variant="outline"
                    class="justify-self-start"
                    :disabled="settings.choiceCount === 0"
                    @click="resetMembers"
                >
                    {{ $t("Reset members' theme choices") }}
                </Button>
            </section>
        </DialogContent>
    </Dialog>
</template>
