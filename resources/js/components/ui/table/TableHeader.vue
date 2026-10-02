<script setup lang="ts">
import type { HTMLAttributes } from "vue"
import { cn } from "@/lib/utils"

const props = defineProps<{ class?: HTMLAttributes["class"] }>()
</script>

<template>
  <thead data-slot="table-header" :class="cn('[&_tr]:border-b [&_tr]:border-border [&_tr]:bg-surface [&_tr:hover]:bg-surface', props.class)"><slot /></thead>
</template>
