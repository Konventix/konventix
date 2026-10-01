/*
  Which Vue files ADR-0074's brand shape guard reads (plan slice 5b,
  "Resolved" 21): every page and component a brand page can draw. Not the
  admin console — it keeps its fixed look (D-THM-10) — not the door PWA,
  which has no brand, and not the vendored primitives, which have their
  own, stricter block. Kept out of eslint.config.js so
  resources/js/lib/brandShapeScope.test.ts can prove the console-only list
  against the import graph.
*/

/**
 * Outside the console's own admin/ folders, rendered only by console
 * pages and console slots. A directory ends in `/`.
 */
export const consoleOnlySources = [
    'app-modules/admission/resources/js/components/attendees/',
    'app-modules/admission/resources/js/components/entrance/',
    'app-modules/community/resources/js/components/moderation/',
    'app-modules/content/resources/js/components/blocks/editors/',
    'app-modules/event/resources/js/components/blocks/editors/',
    'app-modules/platform/resources/js/components/blocks/editors/',
    'app-modules/registration/resources/js/components/blocks/editors/',
    'app-modules/sponsoring/resources/js/components/blocks/editors/',
    'app-modules/registration/resources/js/components/registrations/',
    'app-modules/resources/resources/js/components/plan/editor/',
    'app-modules/staffing/resources/js/components/roster/',
    'app-modules/compliance/resources/js/components/CheckoutLegalTextGapNotice.vue',
    'app-modules/compliance/resources/js/components/PolicyBindingsCard.vue',
    'app-modules/platform/resources/js/components/DiagnosticsCard.vue',
    'app-modules/registration/resources/js/components/EventStatsCard.vue',
    'app-modules/registration/resources/js/components/RegistrationTypeEntryConditionsCard.vue',
    'app-modules/registration/resources/js/components/RegistrationTypeGrantsCard.vue',
    'app-modules/resources/resources/js/components/SeatingGrantFields.vue',
    'app-modules/sponsoring/resources/js/components/SponsorOptionRow.vue',
    'app-modules/support/resources/js/components/requests/SupportThread.vue',
    'app-modules/support/resources/js/components/requests/SupportTriageCard.vue',
    'resources/js/components/AppContent.vue',
    'resources/js/components/AppSidebarHeader.vue',
    'resources/js/components/NavUser.vue',
];

export const brandShapeGuardFiles = [
    'resources/js/**/*.vue',
    'app-modules/*/resources/js/**/*.vue',
];

export const brandShapeGuardIgnores = [
    'resources/js/components/ui/**',
    'resources/js/entrance/**',
    'resources/js/layouts/AdminLayout.vue',
    '**/pages/admin/**',
    '**/components/admin/**',
    ...consoleOnlySources.map((source) =>
        source.endsWith('/') ? `${source}**` : source,
    ),
];
