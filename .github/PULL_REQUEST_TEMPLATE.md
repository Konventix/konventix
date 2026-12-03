<!--
Thanks for contributing! The canonical repository is on GitLab; accepted pull requests are applied
there and come back through the mirror (see CONTRIBUTING.md). Larger changes need a signed CLA.
-->

## What and why

## How it was tested

- [ ] `./vendor/bin/sail composer verify`
- [ ] the tests of the touched module (`./vendor/bin/sail artisan test --compact <path>`)
- [ ] `./vendor/bin/sail npm run test:js` (frontend changes)

## Checklist

- [ ] Behaviour changes are in the module's `SPEC.md` (and an ADR, where one is touched) in the same change
- [ ] Brand-owned data stays scoped (`BelongsToBrand`), and no module reads another module's tables
- [ ] No personal data, credentials or tokens in logs, mails, caches or responses
- [ ] User-facing text is translated (de and en)
