import { useHttp } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import type { Ref } from 'vue';
import { ref } from 'vue';
import { store as storePreset } from '@/routes/admin/seating/plans/views';
import {
    destroy as destroyPreset,
    update as updatePreset,
} from '@/routes/admin/seating/views';
import type { View } from './transform';

type Preset = Konventix.Resources.Data.PlanViewPresetData;

/**
 * The saved views of the organiser's plan view (D-RES-03), created, renamed
 * and deleted ad hoc without leaving the page: three small JSON requests
 * through `useHttp`, and the list they keep is the page's own `presets` ref,
 * so the select and the buttons around it update at once. Authorization is
 * the server's (saving needs `view-resources`, changing a view its author or
 * `manage-plans`): a name that is taken or too long comes back on the
 * request's `errors.name`; anything else — a refusal, a view somebody deleted
 * meanwhile, a lost connection — is `error`, one sentence for the page.
 */
export function usePlanPresets(presets: Ref<Preset[]>) {
    const saving = useHttp<
        {
            name: string;
            quarterTurns: number;
            panX: number;
            panY: number;
            zoom: number;
            stationId: string | null;
        },
        Preset
    >({
        name: '',
        quarterTurns: 0,
        panX: 0,
        panY: 0,
        zoom: 1,
        stationId: null,
    });
    const renaming = useHttp<{ name: string }, Preset>({ name: '' });
    const removing = useHttp<Record<string, never>, null>({});
    const error = ref<string | null>(null);

    function failed(validation: boolean): void {
        error.value = validation
            ? null
            : trans('That did not work. Reload the page and try again.');
    }

    /**
     * Save the view as `name`; `null` when the server refused. `useHttp` does
     * not reject for an answer it has a callback for, so what happened is read
     * from the callbacks: `onSuccess` carries the created view, `onError` a 422
     * (the message is on `saving.errors.name`), anything else is `error`.
     */
    async function save(
        planId: string,
        name: string,
        quarterTurns: number,
        view: View,
        stationId: string | null,
    ): Promise<Preset | null> {
        saving.name = name;
        saving.quarterTurns = quarterTurns;
        saving.panX = Math.round(view.panX);
        saving.panY = Math.round(view.panY);
        saving.zoom = view.zoom;
        saving.stationId = stationId;
        saving.clearErrors();
        error.value = null;

        let created: Preset | null = null;
        let invalid = false;

        await saving
            .post(storePreset(planId).url, {
                onSuccess: (response) => {
                    created = response;
                },
                onError: () => {
                    invalid = true;
                },
            })
            .catch(() => undefined);

        if (created === null) {
            failed(invalid);

            return null;
        }

        presets.value = [...presets.value, created];

        return created;
    }

    async function rename(id: string, name: string): Promise<Preset | null> {
        renaming.name = name;
        renaming.clearErrors();
        error.value = null;

        let renamed: Preset | null = null;
        let invalid = false;

        await renaming
            .put(updatePreset(id).url, {
                onSuccess: (response) => {
                    renamed = response;
                },
                onError: () => {
                    invalid = true;
                },
            })
            .catch(() => undefined);

        if (renamed === null) {
            failed(invalid);

            return null;
        }

        const next: Preset = renamed;

        presets.value = presets.value.map((p) => (p.id === id ? next : p));

        return next;
    }

    /** `true` when the view is gone from the list. */
    async function remove(id: string): Promise<boolean> {
        error.value = null;

        let gone = false;

        await removing
            .delete(destroyPreset(id).url, {
                onSuccess: () => {
                    gone = true;
                },
            })
            .catch(() => undefined);

        if (!gone) {
            failed(false);

            return false;
        }

        presets.value = presets.value.filter((p) => p.id !== id);

        return true;
    }

    return { saving, renaming, error, save, rename, remove };
}
