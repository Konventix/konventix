<script setup lang="ts">
import RowGroupNameController from '@/actions/Konventix/Resources/Http/Controllers/RowGroupNameController';
import RowGroupNameForm from './RowGroupNameForm.vue';

/**
 * Resources' second contribution to Registration's account page, registered by
 * `ResourcesServiceProvider::registerSlots()` on `registration.mine.show`
 * beside the seat summary: the group name of a row ticket's row (ADR-0090,
 * D-RES-14). `group` is null for any registration that is not the signed-in
 * person's row ticket — the common case — and then this renders nothing.
 *
 * The buyer can change the name until the event starts (`group.canEdit`);
 * afterwards it is shown as text and only the organisers can change it. The
 * address is Wayfinder's, never carried in the props.
 */
type Group = Konventix.Resources.Data.RowGroupFormData;

const props = defineProps<{
    group: Group | null;
}>();
</script>

<template>
    <section
        v-if="props.group"
        class="flex flex-col gap-3"
        aria-labelledby="registration-row-group"
        data-test="row-group-name"
    >
        <h2 id="registration-row-group" class="text-lg font-medium">
            {{
                props.group.rowLabel
                    ? $t('Your row: :row', { row: props.group.rowLabel })
                    : $t('Your row')
            }}
        </h2>

        <RowGroupNameForm
            :url="RowGroupNameController.update.url(props.group.registrationId)"
            :group-name="props.group.groupName"
            :max-length="props.group.maxLength"
            :can-edit="props.group.canEdit"
            scope="registration-row-group"
        />
    </section>
</template>
