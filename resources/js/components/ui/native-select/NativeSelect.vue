<script setup lang="ts">
import type { HTMLAttributes } from "vue"
import { computed, getCurrentInstance } from "vue"
import { cn } from "@/lib/utils"

/*
  The one native <select> of the app (GitLab #453). It never outgrows its
  column: `w-full min-w-0 max-w-full` keep a long <option> label from widening
  the grid or flex track around it (the select's min-content is its longest
  option). Shape and focus ring mirror ui/input/Input.vue, so it follows a
  brand theme on brand pages and keeps the console look on admin pages.

  `v-model` keeps the typed option values (numbers, null) because the inner
  <select> uses Vue's own select model. Without `v-model` the select is left
  alone, so `:value` + `@change` callers keep working.
*/
defineOptions({ inheritAttrs: false })

const props = defineProps<{
  modelValue?: unknown
  class?: HTMLAttributes["class"]
}>()

const emit = defineEmits<{
  (e: "update:modelValue", payload: unknown): void
}>()

const model = computed({
  get: () => props.modelValue,
  set: (value) => emit("update:modelValue", value),
})

const instance = getCurrentInstance()

function controlled(): boolean {
  const passed = instance?.vnode.props ?? {}

  return "modelValue" in passed || "model-value" in passed
}

const classes = () =>
  cn(
    "h-9 w-full min-w-0 max-w-full truncate rounded-controls edge-controls border-input bg-surface px-3 text-sm text-text shadow-controls outline-none transition-[color,box-shadow]",
    "focus-visible:border-ring focus-visible:ring-ring/50 focus-visible:ring-[3px]",
    "aria-invalid:ring-destructive/20 dark:aria-invalid:ring-destructive/40 aria-invalid:border-destructive",
    "disabled:cursor-not-allowed disabled:opacity-50",
    props.class,
  )
</script>

<template>
  <select
    v-if="controlled()"
    v-bind="$attrs"
    v-model="model"
    data-slot="native-select"
    :class="classes()"
  >
    <slot />
  </select>
  <select
    v-else
    v-bind="$attrs"
    data-slot="native-select"
    :class="classes()"
  >
    <slot />
  </select>
</template>
