<script setup lang="ts">
import type { CheckboxRootEmits, CheckboxRootProps } from "reka-ui"
import type { HTMLAttributes } from "vue"
import { Check } from "@lucide/vue"
import { reactiveOmit } from "@vueuse/core"
import { CheckboxIndicator, CheckboxRoot, useForwardPropsEmits } from "reka-ui"
import { cn } from "@/lib/utils"

const props = defineProps<CheckboxRootProps & { class?: HTMLAttributes["class"] }>()
const emits = defineEmits<CheckboxRootEmits>()

const delegatedProps = reactiveOmit(props, "class")

const forwarded = useForwardPropsEmits(delegatedProps, emits)

/*
 * reka-ui's `CheckboxRoot` writes `aria-required` from its own `required`
 * prop over any attribute (`CheckboxRoot.js:125`), and that prop also puts a
 * native `required` on the hidden input (`:159`), which would block the
 * submit with a browser bubble instead of the server's message (#361).
 * Rendered as-child, the root merges its props under our own `<button>`'s
 * (`Primitive/Slot.js`, `mergeProps(attrs, child.props)`), so the button's
 * binding in the template wins: an `aria-required` attribute reaches the
 * box, a consumer that passes `required` still gets `aria-required="true"`,
 * and a box that asks for neither renders no `aria-required` at all. Read
 * from `$attrs` in the template, because `useAttrs()` is not reactive inside
 * a `computed`.
 */
</script>

<template>
  <CheckboxRoot
    v-slot="slotProps"
    data-slot="checkbox"
    v-bind="forwarded"
    as-child
    :class="
      cn('peer border-input data-[state=checked]:bg-primary data-[state=checked]:text-primary-foreground data-[state=checked]:border-primary focus-visible:border-ring focus-visible:ring-ring/50 aria-invalid:ring-destructive/20 dark:aria-invalid:ring-destructive/40 aria-invalid:border-destructive size-4 shrink-0 rounded-controls-inner edge-controls shadow-controls transition-shadow outline-none focus-visible:ring-[3px] disabled:cursor-not-allowed disabled:opacity-50',
         props.class)"
  >
    <button
      type="button"
      :aria-required="($attrs['aria-required'] as HTMLAttributes['aria-required']) ?? (props.required ? 'true' : undefined)"
    >
      <CheckboxIndicator
        data-slot="checkbox-indicator"
        class="grid place-content-center text-current transition-none"
      >
        <slot v-bind="slotProps">
          <Check class="size-3.5" />
        </slot>
      </CheckboxIndicator>
    </button>
  </CheckboxRoot>
</template>
