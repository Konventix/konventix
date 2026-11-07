<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ArrowLeft } from '@lucide/vue';
import { computed, watch } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { Button } from '@/components/ui/button';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { index as policiesIndex } from '@/routes/admin/policies';
import PolicyIdentityCard from '../../../components/admin/policies/PolicyIdentityCard.vue';
import PolicyPublishCard from '../../../components/admin/policies/PolicyPublishCard.vue';
import PolicyVersionEditorCard from '../../../components/admin/policies/PolicyVersionEditorCard.vue';
import PolicyVersionsCard from '../../../components/admin/policies/PolicyVersionsCard.vue';
import CheckoutLegalTextGapNotice from '../../../components/CheckoutLegalTextGapNotice.vue';
import type {
    BindingKind,
    BindingRow,
} from '../../../components/policyBindings';
import PolicyBindingsCard from '../../../components/PolicyBindingsCard.vue';
import { versionFormValues } from './versionForm';

/**
 * One policy: its identity on the left, its versions on the right.
 *
 * The split is the domain's. A published version is immutable — consent rows
 * point at it and mean "agreed to this text" — so the editor turns read-only
 * the moment a version leaves draft, and the way forward is a new version,
 * not an edit. The console refuses exactly what `UpdatePolicyVersion` would.
 */
const props = defineProps<{
    policy: Konventix.Compliance.Data.PolicyEditData;
    /**
     * The role this policy's slug plays at checkout, null where it plays
     * none (#200) — and the whole catalogue, so the editor can say what
     * the alternative is.
     */
    checkoutRole: Konventix.Compliance.Data.CheckoutLegalTextRoleData | null;
    checkoutRoles: Konventix.Compliance.Data.CheckoutLegalTextRoleData[];
    /**
     * Brands whose checkout resolves neither text (#222) — this policy's
     * own brand, or every brand for an operator-wide text.
     */
    checkoutGaps: Konventix.Compliance.Data.CheckoutLegalTextGapData[];
    /**
     * ADR-0066: what this text is bound to, what a picker may bind it to,
     * and whether this reader may change either (D-CPL-16). A label is
     * null when Platform's registry cannot name the target any more.
     */
    bindings: BindingRow[];
    bindingOptions: Konventix.Platform.Data.TargetOptionData[];
    bindingKinds: BindingKind[];
    canManageBindings: boolean;
    versions: Konventix.Compliance.Data.PolicyVersionLineData[];
    selected: Konventix.Compliance.Data.PolicyVersionEditData | null;
}>();

const policyForm = useForm({
    name: props.policy.name,
    slug: props.policy.slug,
});

const versionForm = useForm(versionFormValues(props.selected));

/**
 * Inertia reuses this component across a redirect that renders the same page,
 * so `setup()` — and with it `useForm`'s initial values — runs once for the
 * whole session. Creating a draft redirects to the new draft's editor, and
 * without this the form still held the *previous* version's label and wrote it
 * onto the new row: a violation of `policy_versions(policy_id, version)`, a
 * 500, and the draft standing anyway.
 *
 * Only the identity of the selection is watched. Re-seeding on every prop
 * change would throw away edits the operator has not saved yet.
 */
watch(
    () => props.selected?.id ?? null,
    () => {
        versionForm.defaults(versionFormValues(props.selected));
        versionForm.reset();
        versionForm.clearErrors();
    },
);

useUnsavedChanges(() => policyForm.isDirty || versionForm.isDirty);

const canPublish = computed(
    () => props.selected !== null && props.selected.state === 'draft',
);
</script>

<template>
    <Head :title="$t(':name — Policies', { name: props.policy.name })" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="props.policy.name"
            :description="
                props.policy.scope === 'operator'
                    ? $t(
                          ':slug · :brand — every brand inherits this text unless it publishes its own',
                          {
                              slug: props.policy.slug,
                              brand: props.policy.brandName,
                          },
                      )
                    : `${props.policy.slug} · ${props.policy.brandName}`
            "
        >
            <Button variant="outline" as-child>
                <Link :href="policiesIndex().url">
                    <ArrowLeft class="size-4" />
                    {{ $t('All policies') }}
                </Link>
            </Button>
        </AdminPageHeader>

        <!--
            #222: the warning follows the operator onto the page they fix it
            on. It links back to the list's create dialog, because the text
            this editor is open on is rarely the missing one — a brand
            editing its AGB is usually the brand with no Widerrufsbelehrung.
        -->
        <CheckoutLegalTextGapNotice
            :gaps="props.checkoutGaps"
            :roles="props.checkoutRoles"
            :policies-url="policiesIndex().url"
        />

        <p
            v-if="props.policy.inherited"
            class="rounded-md bg-surface-muted p-3 text-sm text-text-muted"
            role="status"
        >
            {{
                $t(
                    'The operator sets this text for every brand. Your brand inherits it and can read it here; only the operator can change it.',
                )
            }}
        </p>

        <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
            <div class="flex flex-col gap-6 lg:col-span-2">
                <PolicyVersionEditorCard
                    :policy="props.policy"
                    :selected="props.selected"
                    :version-form="versionForm"
                />
            </div>

            <div class="flex flex-col gap-6">
                <PolicyIdentityCard
                    :policy="props.policy"
                    :checkout-role="props.checkoutRole"
                    :checkout-roles="props.checkoutRoles"
                    :policy-form="policyForm"
                />

                <PolicyBindingsCard
                    :policy-id="props.policy.id"
                    :bindings="props.bindings"
                    :options="props.bindingOptions"
                    :kinds="props.bindingKinds"
                    :can-manage="props.canManageBindings"
                />

                <PolicyVersionsCard
                    :policy="props.policy"
                    :versions="props.versions"
                    :selected="props.selected"
                />

                <PolicyPublishCard
                    v-if="canPublish"
                    :selected="props.selected"
                />
            </div>
        </div>
    </div>
</template>
