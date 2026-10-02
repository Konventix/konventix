<script setup lang="ts">
import type { HTMLAttributes } from "vue"
import { cn } from "@/lib/utils"

const props = defineProps<{ class?: HTMLAttributes["class"]; align?: "left" | "right" }>()
</script>

<template>
  <th data-slot="table-head" scope="col" :class="cn('h-10 px-3 text-left align-middle font-medium whitespace-nowrap text-text-muted', align === 'right' && 'text-right', props.class)"><slot /></th>
</template>
