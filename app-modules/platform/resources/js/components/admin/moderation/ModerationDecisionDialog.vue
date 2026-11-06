<script setup lang="ts">
import { ref } from 'vue';
import ModerationActionDialog from '../../dialogs/ModerationActionDialog.vue';
import { decide } from './moderationDecisions';
import type { ModerationRow } from './moderationDecisions';

/**
 * The reason / field-choice dialog behind a queue row's "Reset fields…" and
 * blocking actions; the page opens it through `open()`.
 */
const dialog = ref<{ row: ModerationRow; mode: 'block' | 'reset' } | null>(
    null,
);

function open(row: ModerationRow, mode: 'block' | 'reset'): void {
    dialog.value = { row, mode };
}

function confirmDialog(payload: { reason: string; fields: string[] }): void {
    const current = dialog.value;
    dialog.value = null;

    if (current === null) {
        return;
    }

    if (current.mode === 'reset') {
        decide(current.row, 'upheld', 'fields_reset', {
            reason: payload.reason,
            fields: payload.fields,
        });
    } else {
        decide(current.row, 'upheld', 'subject_removed', {
            reason: payload.reason,
        });
    }
}

defineExpose({ open });
</script>

<template>
    <ModerationActionDialog
        :open="dialog !== null"
        :title="
            dialog?.mode === 'reset'
                ? $t('Reset fields')
                : (dialog?.row.removeLabel ?? '')
        "
        :description="
            dialog?.mode === 'reset'
                ? $t(
                      'The chosen fields are emptied and the reports are closed. Tagline, status emoji and links belong to the account and are emptied on every brand; avatar and banner only on this brand. The person is told what you write here.',
                  )
                : $t(
                      'The reports are closed. The person is told what you write here.',
                  )
        "
        :confirm-label="
            dialog?.mode === 'reset'
                ? $t('Reset fields')
                : (dialog?.row.removeLabel ?? '')
        "
        :fields="
            dialog?.mode === 'reset'
                ? Object.entries(dialog.row.resettableFields).map(
                      ([key, label]) => ({ key, label }),
                  )
                : null
        "
        :reason-required="dialog?.mode !== 'reset'"
        @close="dialog = null"
        @confirm="confirmDialog"
    />
</template>
