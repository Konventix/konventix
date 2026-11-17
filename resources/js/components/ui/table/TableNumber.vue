<script setup lang="ts">
import { computed } from "vue"
import { numberLocale } from "@/lib/numberLocale"
import { activeLanguage } from "@/lib/renderContext"

const props = withDefaults(defineProps<{
  value: number | null
  format?: "int" | "decimal" | "money" | "percent"
  currency?: string
}>(), { format: "int", currency: "EUR" })

const text = computed(() => {
  if (props.value === null) return "—"
  const options: Intl.NumberFormatOptions =
    props.format === "money" ? { style: "currency", currency: props.currency }
    : props.format === "percent" ? { style: "percent", maximumFractionDigits: 1 }
    : props.format === "decimal" ? { maximumFractionDigits: 1 }
    : { maximumFractionDigits: 0 }
  const locale = numberLocale(activeLanguage())
  try {
    return new Intl.NumberFormat(locale, options).format(props.value)
  } catch {
    return new Intl.NumberFormat("de", options).format(props.value)
  }
})
</script>

<template>
  <span class="tabular-nums">{{ text }}</span>
</template>
