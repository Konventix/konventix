<script setup lang="ts">
// One hit of the console search (#677), the same in the palette and on the
// results page: title, a state badge, the second line and a snippet, with the
// term marked. The page around it supplies the link or the listbox item.
import { computed } from 'vue';
import { Badge } from '@/components/ui/badge';
import { highlightSegments } from '@/lib/consoleSearch';
import type { SearchResultRow } from '@/lib/consoleSearch';

const props = defineProps<{
    row: SearchResultRow;
    term: string;
}>();

const title = computed(() => highlightSegments(props.row.title, props.term));
const subtitle = computed(() =>
    props.row.subtitle === null
        ? []
        : highlightSegments(props.row.subtitle, props.term),
);
const snippet = computed(() =>
    props.row.snippet === null
        ? []
        : highlightSegments(props.row.snippet, props.term),
);

const badgeClass = computed(() => {
    switch (props.row.badgeState) {
        case 'ok':
            return 'text-success';
        case 'warning':
            return 'text-warning';
        case 'danger':
            return 'text-danger';
        default:
            return 'text-text-muted';
    }
});
</script>

<template>
    <span class="grid w-full min-w-0 grid-cols-[minmax(0,1fr)_auto] gap-x-3">
        <span class="min-w-0 font-medium [overflow-wrap:anywhere]">
            <template v-for="(part, index) in title" :key="index"
                ><mark
                    v-if="part.mark"
                    class="bg-transparent font-bold text-inherit underline decoration-2 underline-offset-2"
                    >{{ part.text }}</mark
                ><template v-else>{{ part.text }}</template></template
            >
        </span>
        <Badge
            v-if="row.badge !== null"
            variant="outline"
            class="row-span-2 self-center tabular-nums"
            :class="badgeClass"
            >{{ row.badge }}</Badge
        >
        <span
            v-if="subtitle.length > 0"
            class="col-start-1 min-w-0 text-xs [overflow-wrap:anywhere] text-text-muted"
        >
            <template v-for="(part, index) in subtitle" :key="index"
                ><mark
                    v-if="part.mark"
                    class="bg-transparent font-bold text-inherit underline decoration-2 underline-offset-2"
                    >{{ part.text }}</mark
                ><template v-else>{{ part.text }}</template></template
            >
        </span>
        <span
            v-if="snippet.length > 0"
            class="col-span-2 mt-0.5 min-w-0 text-xs [overflow-wrap:anywhere] text-text-muted"
        >
            <template v-for="(part, index) in snippet" :key="index"
                ><mark
                    v-if="part.mark"
                    class="bg-transparent font-bold text-inherit underline decoration-2 underline-offset-2"
                    >{{ part.text }}</mark
                ><template v-else>{{ part.text }}</template></template
            >
        </span>
    </span>
</template>
