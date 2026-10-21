---
paths:
  - 'app-modules/*/src/Data/**'
---

# Data

## Never name a static Data method from* unless it is a magic creator
laravel-data treats ANY public static `from*` method on a Data class as a magic creation method and routes casts/`from()` through it by best-match signature. A helper like `fromEventPayload(array $payload)` silently hijacks the Eloquent JSON cast (which stores camelCase keys) and blows up with "Undefined array key". Name such helpers `of*`/`make*` instead — see BillingPartyData::ofEventPayload.

## A Data class or `#[TypeScript]` enum change ships with its regenerated `resources/js/types/generated/<module>.d.ts`
Run `php artisan typescript:transform` and commit the directory; `verify:format` fails on a stale or missing file (#579). `.ai/rules/js.md` has the layout and what to do when a generated file conflicts in a rebase.
