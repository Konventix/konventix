<script setup lang="ts">
import { doorCheckOutcomeLabel } from '../../lib/labels';

/** The door checks of one ticket with their answers, on the console ticket page. */
defineProps<{
    checks: Konventix.Admission.Data.TicketDetailData['doorChecks'];
}>();
</script>

<template>
    <section class="flex flex-col gap-2">
        <h2 class="text-base font-semibold">{{ $t('Door checks') }}</h2>
        <p v-if="checks.length === 0" class="text-sm text-text-muted">
            {{ $t('This ticket carries no entry conditions.') }}
        </p>
        <ul v-else class="grid gap-2 text-sm">
            <li
                v-for="check in checks"
                :key="check.key"
                class="flex flex-wrap items-baseline gap-x-2 rounded-md border border-border p-3"
            >
                <span class="font-medium">{{ check.label }}</span>
                <span v-if="check.documentHint" class="text-text-muted">
                    {{ check.documentHint }}
                </span>
                <span
                    class="ml-auto"
                    :class="
                        check.outcome === 'refused'
                            ? 'text-danger'
                            : check.outcome === 'confirmed'
                              ? 'text-success'
                              : 'text-text-muted'
                    "
                >
                    {{
                        check.outcome === null
                            ? check.verification === 'document_at_door'
                                ? $t('Not answered yet')
                                : $t('Not checked at the door')
                            : doorCheckOutcomeLabel(check.outcome)
                    }}
                </span>
            </li>
        </ul>
    </section>
</template>
