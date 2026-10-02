<script setup lang="ts">
import { Link } from "@inertiajs/vue3"
import { ExternalLink } from "@lucide/vue"
import { computed } from "vue"
import type { Href } from "@/lib/tableLink"
import { hrefUrl, tableLinkKind } from "@/lib/tableLink"
import { cn } from "@/lib/utils"

const props = withDefaults(defineProps<{
  href: Href | null
  external?: boolean
  variant?: "primary" | "default"
}>(), { external: false, variant: "default" })

const kind = computed(() => tableLinkKind(props.href, props.external))
const url = computed(() => (props.href === null ? "" : hrefUrl(props.href)))
const linkClass = computed(() => cn(
  "rounded-controls text-text underline decoration-border decoration-1 underline-offset-4 transition-colors hover:decoration-current focus-visible:outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50",
  props.variant === "primary" && "font-medium",
))
</script>

<template>
  <span v-if="kind === 'text'" :class="variant === 'primary' ? 'font-medium text-text' : 'text-text'"><slot /></span>
  <Link v-else-if="kind === 'inertia'" :href="url" :class="linkClass"><slot /></Link>
  <a v-else :href="url" target="_blank" rel="noopener" :class="cn(linkClass, 'inline-flex items-center gap-1')">
    <slot />
    <ExternalLink class="size-3 shrink-0" aria-hidden="true" />
    <span class="sr-only">{{ $t('(opens in a new tab)') }}</span>
  </a>
</template>
