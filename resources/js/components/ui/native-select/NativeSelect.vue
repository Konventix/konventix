<script setup lang="ts">
import type { HTMLAttributes, VNode, VNodeArrayChildren } from "vue"
import {
  cloneVNode,
  computed,
  Fragment,
  getCurrentInstance,
  h,
  useSlots,
  useSSRContext,
} from "vue"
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

  `v-model.number` / `.trim` work: `modelModifiers` is declared (so it never
  lands on the <select> as an attribute) and Vue's emit applies the modifiers
  to the value this component emits.

  On the server only, the default slot's <option> VNodes are walked and the
  one matching the bound value gets `selected`, because compiler-ssr marks
  `selected` just on options written in the same template as the v-model, not
  on options that arrive through a slot. The client is untouched: its own
  vModelSelect selects on mount, and a client-side `selected` would only
  fight it.
*/
defineOptions({ inheritAttrs: false })

const props = defineProps<{
  modelValue?: unknown
  modelModifiers?: { number?: boolean; trim?: boolean }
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

const slots = useSlots()
const serverRendering = useSSRContext() !== undefined

function sameValue(a: unknown, b: unknown): boolean {
  if (a === null || a === undefined || b === null || b === undefined) {
    return (a ?? null) === (b ?? null)
  }

  if (typeof a === "object" || typeof b === "object") {
    return false
  }

  return String(a) === String(b)
}

function optionValue(vnode: VNode): unknown {
  const props = vnode.props ?? {}

  if ("value" in props) {
    return props.value
  }

  return typeof vnode.children === "string" ? vnode.children.trim() : undefined
}

function isChosen(vnode: VNode): boolean {
  const bound = props.modelValue
  const value = optionValue(vnode)

  return Array.isArray(bound)
    ? bound.some((entry) => sameValue(entry, value))
    : sameValue(bound, value)
}

function withChildren(vnode: VNode, children: VNodeArrayChildren): VNode {
  const copy = cloneVNode(vnode)

  copy.children = children

  return copy
}

function markSelected(nodes: VNodeArrayChildren): VNodeArrayChildren {
  return nodes.map((node) => {
    if (Array.isArray(node)) {
      return markSelected(node)
    }

    if (typeof node !== "object" || node === null) {
      return node
    }

    const vnode = node as VNode

    if (vnode.type === Fragment && Array.isArray(vnode.children)) {
      return withChildren(vnode, markSelected(vnode.children))
    }

    if (vnode.type === "optgroup" && Array.isArray(vnode.children)) {
      return withChildren(vnode, markSelected(vnode.children))
    }

    if (vnode.type === "option" && isChosen(vnode)) {
      return cloneVNode(vnode, { selected: true })
    }

    return vnode
  })
}

const Options = () => {
  const nodes = slots.default?.() ?? []

  return serverRendering && controlled()
    ? h(Fragment, markSelected(nodes))
    : h(Fragment, nodes)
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
    <Options />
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
