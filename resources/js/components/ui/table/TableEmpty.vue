<script setup lang="ts">
import { Link } from "@inertiajs/vue3"
import type { Href } from "@/lib/tableLink"
import { hrefUrl } from "@/lib/tableLink"
import { Button } from "@/components/ui/button"

defineProps<{ colspan: number; message: string; action?: { label: string; href: Href } }>()
</script>

<template>
  <tr data-slot="table-empty">
    <td :colspan="colspan" class="p-6 text-center text-text-muted">
      <div class="flex flex-col items-center gap-3">
        <span>{{ message }}</span>
        <Button v-if="action" as-child size="sm" variant="outline">
          <Link :href="hrefUrl(action.href)">{{ action.label }}</Link>
        </Button>
      </div>
    </td>
  </tr>
</template>
