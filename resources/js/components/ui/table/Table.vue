<script setup lang="ts">
import type { HTMLAttributes } from "vue"
import { cn } from "@/lib/utils"

const props = defineProps<{
  class?: HTMLAttributes["class"]
  /** D-TBL-05: pin the first column while the table scrolls sideways. */
  stickyFirst?: boolean
}>()
</script>

<template>
  <div
    data-slot="table-container"
    class="relative w-full overflow-x-auto rounded-surfaces edge-surfaces border-border bg-surface"
  >
    <table
      data-slot="table"
      :data-sticky-first="stickyFirst ? '' : undefined"
      :class="cn('w-full caption-bottom text-sm', stickyFirst && '[&_tr>*:first-child]:sticky [&_tr>*:first-child]:left-0 [&_tr>*:first-child]:z-10 [&_tr>*:first-child]:bg-surface [&_tbody_tr:hover>*:first-child]:bg-surface-muted', props.class)"
    >
      <slot />
    </table>
  </div>
</template>
