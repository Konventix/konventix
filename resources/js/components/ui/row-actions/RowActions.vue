<script setup lang="ts">
import { Link } from "@inertiajs/vue3"
import { Ellipsis } from "@lucide/vue"
import { unrefElement } from "@vueuse/core"
import { computed, ref } from "vue"
import { Button } from "@/components/ui/button"
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from "@/components/ui/dropdown-menu"
import { useConfirm } from "@/composables/useConfirm"
import type { RowAction } from "@/lib/rowActions"
import { runRowAction, splitRowActions } from "@/lib/rowActions"
import { hrefUrl } from "@/lib/tableLink"

const props = defineProps<{ actions: RowAction[]; label: string }>()
const ask = useConfirm()
const split = computed(() => splitRowActions(props.actions))
const firstDestructive = computed(() => split.value.menu.findIndex((action) => action.destructive === true))
const trigger = ref<InstanceType<typeof Button> | null>(null)

/** The menu item vanishes with its menu, so focus returns to the "⋯" trigger. */
function runFromMenu(action: RowAction): void {
  void runRowAction(action, ask, unrefElement(trigger) as HTMLElement | null)
}
</script>

<template>
  <div class="flex items-center justify-end gap-1">
    <template v-for="action in split.inline" :key="action.label">
      <Button v-if="'href' in action" as-child variant="ghost" size="sm">
        <Link :href="hrefUrl(action.href)" :aria-label="action.ariaLabel"><component :is="action.icon" v-if="action.icon" class="size-4" />{{ action.label }}</Link>
      </Button>
      <Button v-else variant="ghost" size="sm" :aria-label="action.ariaLabel" @click="runRowAction(action, ask)">
        <component :is="action.icon" v-if="action.icon" class="size-4" />{{ action.label }}
      </Button>
    </template>
    <DropdownMenu v-if="split.menu.length">
      <DropdownMenuTrigger as-child>
        <Button ref="trigger" variant="ghost" size="icon-sm" :aria-label="label"><Ellipsis class="size-4" /></Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="end">
        <template v-for="(action, index) in split.menu" :key="action.label">
          <DropdownMenuSeparator v-if="index === firstDestructive && index > 0" />
          <DropdownMenuItem v-if="'href' in action" as-child>
            <Link :href="hrefUrl(action.href)"><component :is="action.icon" v-if="action.icon" />{{ action.label }}</Link>
          </DropdownMenuItem>
          <DropdownMenuItem v-else :variant="action.destructive ? 'destructive' : 'default'" @select="runFromMenu(action)">
            <component :is="action.icon" v-if="action.icon" />{{ action.label }}
          </DropdownMenuItem>
        </template>
      </DropdownMenuContent>
    </DropdownMenu>
  </div>
</template>
