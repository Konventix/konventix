<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

/**
 * The corner ribbon every non-production instance wears (GitLab #68): the
 * environment's label, with the release underneath it.
 *
 * Fixed to the top-right corner of the viewport and fully click-through —
 * `pointer-events: none` on every element of it, because the brand topbar
 * keeps its account menu and cart in exactly that corner. That is also why
 * the release is a second line rather than a hover tooltip: a tooltip needs
 * pointer events, and the ribbon may have none. `title` is still set for
 * assistive technology, and the `aside` carries an accessible name.
 *
 * Small and translucent (#351): a 6-rem corner whose band *background* is
 * 75 % opaque, so what sits beneath it shows through while the text keeps
 * full contrast. The fill is its own layer under the text, carrying the
 * opacity, because `opacity` on the band would fade the label too, and a
 * colour function over the configured colour is what ADR-0008's lint rule
 * forbids (the colour may be a token such as `var(--danger)`, so no hex
 * arithmetic either).
 *
 * The band's label row sits about 55px from the corner along the diagonal,
 * which leaves about 110px of it visible — room for a configured label like
 * `sxlan staging` (about 100px in bold 12px with `tracking-wide`) — while
 * both ends of the band still leave the box through its top and right
 * edges, so it reads as a band across the corner rather than a tag in it.
 *
 * Absent on production, where the shared prop is null: the decision is the
 * server's (`DeploymentEnvironment`), never this component's.
 */
const page = usePage();

const environment = computed(() => page.props.environment ?? null);
</script>

<template>
    <aside
        v-if="environment"
        class="pointer-events-none fixed top-0 right-0 z-50 h-24 w-24 overflow-hidden print:hidden"
        :aria-label="
            $t(':environment instance, release :release', {
                environment: environment.label,
                release: environment.release,
            })
        "
        :title="`${environment.label} · ${environment.release}`"
        data-environment-ribbon
    >
        <div
            class="absolute top-6 -right-7 w-36 rotate-45 py-1 text-center text-danger-contrast"
        >
            <!-- Operator chrome, not brand content: its look stays (plan "Resolved" 25). -->
            <!-- eslint-disable konventix/no-raw-shape-utilities -->
            <span
                class="absolute inset-0 opacity-75 shadow-md"
                :style="{ backgroundColor: environment.color }"
                aria-hidden="true"
            />
            <!-- eslint-enable konventix/no-raw-shape-utilities -->
            <span
                class="relative block text-xs font-bold tracking-wide uppercase"
            >
                {{ environment.label }}
            </span>
            <span class="relative block text-[10px] leading-tight opacity-90">
                {{ environment.release }}
            </span>
        </div>
    </aside>
</template>
