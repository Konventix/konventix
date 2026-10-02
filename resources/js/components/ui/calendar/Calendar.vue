<script setup lang="ts">
import type { CalendarRootEmits, CalendarRootProps } from "reka-ui"
import type { HTMLAttributes } from "vue"
import { ChevronLeft, ChevronRight } from "@lucide/vue"
import { reactiveOmit } from "@vueuse/core"
import {
  CalendarCell,
  CalendarCellTrigger,
  CalendarGrid,
  CalendarGridBody,
  CalendarGridHead,
  CalendarGridRow,
  CalendarHeadCell,
  CalendarHeader,
  CalendarHeading,
  CalendarNext,
  CalendarPrev,
  CalendarRoot,
  useForwardPropsEmits,
} from "reka-ui"
import { cn } from "@/lib/utils"

/**
 * A one-month calendar on reka-ui's Calendar. Week start and month and day
 * names follow `locale` (a BCP-47 tag; the caller passes `numberLocale(...)`),
 * and Monday starts the week unless a caller says otherwise.
 */
const props = withDefaults(
  defineProps<CalendarRootProps & { class?: HTMLAttributes["class"] }>(),
  {
    weekStartsOn: 1,
    fixedWeeks: true,
  },
)
const emits = defineEmits<CalendarRootEmits>()

const delegatedProps = reactiveOmit(props, "class")

const forwarded = useForwardPropsEmits(delegatedProps, emits)

const navButton =
  "inline-flex size-8 items-center justify-center rounded-controls text-text outline-none hover:bg-text/10 focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:opacity-50 [&_svg]:size-4"
</script>

<template>
  <CalendarRoot
    v-slot="{ grid, weekDays }"
    data-slot="calendar"
    :class="cn('p-1', props.class)"
    v-bind="forwarded"
  >
    <CalendarHeader class="flex items-center justify-between gap-2 pb-2">
      <CalendarPrev :class="navButton">
        <ChevronLeft />
        <span class="sr-only">{{ $t('Previous month') }}</span>
      </CalendarPrev>
      <CalendarHeading class="text-sm font-medium" />
      <CalendarNext :class="navButton">
        <ChevronRight />
        <span class="sr-only">{{ $t('Next month') }}</span>
      </CalendarNext>
    </CalendarHeader>

    <CalendarGrid
      v-for="month in grid"
      :key="month.value.toString()"
      class="w-full border-collapse"
    >
      <CalendarGridHead>
        <CalendarGridRow>
          <CalendarHeadCell
            v-for="day in weekDays"
            :key="day"
            class="size-9 text-xs font-normal text-text-muted"
          >
            {{ day }}
          </CalendarHeadCell>
        </CalendarGridRow>
      </CalendarGridHead>
      <CalendarGridBody>
        <CalendarGridRow
          v-for="(weekDates, index) in month.rows"
          :key="`weekDate-${index}`"
        >
          <CalendarCell
            v-for="weekDate in weekDates"
            :key="weekDate.toString()"
            :date="weekDate"
            class="p-0 text-center"
          >
            <CalendarCellTrigger
              :day="weekDate"
              :month="month.value"
              class="inline-flex size-9 items-center justify-center rounded-controls text-sm text-text outline-none hover:bg-text/10 focus-visible:ring-[3px] focus-visible:ring-ring/50 data-[today]:bg-text/10 data-[selected]:bg-primary data-[selected]:text-primary-foreground data-[selected]:hover:bg-primary/80 data-[outside-view]:text-text-muted data-[outside-view]:opacity-60 data-[disabled]:pointer-events-none data-[disabled]:opacity-40 data-[unavailable]:pointer-events-none data-[unavailable]:line-through data-[unavailable]:opacity-40"
            />
          </CalendarCell>
        </CalendarGridRow>
      </CalendarGridBody>
    </CalendarGrid>
  </CalendarRoot>
</template>
