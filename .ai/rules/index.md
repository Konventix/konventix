# Project Rules Index

Before planning or editing, find the row whose globs match the file's path and read that rule file.

| Applies to | Rule file |
| --- | --- |
| app-modules/*/src/** | .ai/rules/app-modules-src.md |
| config/octane.php, config/app.php, config/mail.php, config/cache.php | .ai/rules/config.md |
| app-modules/*/src/Data/** | .ai/rules/data.md |
| .gitlab-ci.yml, .github/workflows/** | .ai/rules/ci.md |
| app/Observability/**, app-modules/platform/src/Observability/**, app/Providers/ObservabilityServiceProvider.php, app-modules/*/src/Metrics/**, app-modules/*/src/Listeners/Metrics/**, contrib/observability/**, config/prometheus.php, config/logging.php, config/health.php, docs/operations.md | .ai/rules/observability.md |
| app-modules/admission/src/Documents/**, app-modules/admission/src/Tokens/**, app-modules/admission/src/Http/Controllers/TicketDownloadController.php, app-modules/admission/src/Support/BuildTicketPage.php, app-modules/event/src/Http/Controllers/EventLandingController.php, app-modules/platform/src/Documents/**, app-modules/platform/src/Calendar/**, app-modules/messaging/src/Data/AttachmentData.php | .ai/rules/tickets.md |
| phpstan.neon, compose.yaml, compose.prod-local.yaml, Dockerfile, contrib/**, .env.example, README.md | .ai/rules/general.md |
| resources/js/**, app-modules/*/resources/js/** | .ai/rules/js.md |
| app-modules/*/src/Listeners/** | .ai/rules/listeners.md |
| app-modules/*/src/Models/**, app-modules/*/database/** | .ai/rules/models.md |
| app-modules/*/resources/js/pages/**, resources/js/pages/** | .ai/rules/pages.md |
| app-modules/*/src/Providers/** | .ai/rules/providers.md |
| resources/**, app-modules/*/resources/** | .ai/rules/resources.md |
| app-modules/*/src/Social/** | .ai/rules/social.md |
| app-modules/resources/** | .ai/rules/seating.md |
| app-modules/*/routes/api/v1/**, app-modules/*/src/Http/Controllers/Api/** | .ai/rules/src.md (the token API section) |
| app-modules/** | .ai/rules/src.md |
| app-modules/*/tests/**, tests/**, lang/**, app-modules/*/lang/** | .ai/rules/tests.md (lang/ files: the as-is word lists) |
| tests/Unit/ArchitectureTest.php | .ai/rules/src.md (the authorization guard section) |
