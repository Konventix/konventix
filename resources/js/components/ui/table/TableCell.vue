<script setup lang="ts">
import type { HTMLAttributes } from "vue"
import { cn } from "@/lib/utils"

const props = defineProps<{ class?: HTMLAttributes["class"]; align?: "left" | "right" }>()
</script>

<template>
  <td data-slot="table-cell" :class="cn('p-3 align-middle', align === 'right' && 'text-right', props.class)"><slot /></td>
</template>
