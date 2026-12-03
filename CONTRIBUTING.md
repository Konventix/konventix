# Contributing to Konventix

Thanks for your interest. Bug reports, questions, documentation fixes and code are all welcome.

## Where things happen

- **Issues and discussions:** here on GitHub. Commit messages carry issue numbers of the
  maintainer's own tracker (`Refs #123`), so a number in a commit does not name a GitHub issue.
- **Code:** the canonical repository is on the maintainer's own GitLab, and this repository mirrors
  its `main` branch and release tags. Open pull requests here as usual. A maintainer reviews them
  here, applies accepted changes upstream with your authorship kept, and the change comes back
  through the mirror. Your pull request is then closed with a link to the commit instead of being
  merged on GitHub.
- **Security problems:** never in a public issue, see [SECURITY.md](SECURITY.md).
- **Conduct:** everyone taking part follows the [Code of Conduct](CODE_OF_CONDUCT.md).

## Contributor License Agreement

Konventix is licensed under the AGPL-3.0-or-later, and its copyright is held by a single author so
that dual licensing remains possible
([ADR-0011](docs/decisions/0011-agpl-open-core.md)). We therefore need a signed Contributor License
Agreement (CLA) before we can accept a code contribution. You keep the copyright to your
contribution; the CLA grants the project the rights it needs to distribute it under the AGPL and
under other licenses.

We send you the CLA when you open your first pull request. Small fixes such as typos do not need a
CLA. If you plan something larger, open an issue first so we can agree on the approach before you
invest the time.

## Development setup

The [README](README.md#getting-started) has the first run on the Docker stack, and
[docs/development.md](docs/development.md) its traps, the tests and the code conventions.

```sh
./vendor/bin/sail composer verify                  # Pint, PHPStan and the tests the changed paths map to
./vendor/bin/sail artisan test --compact <path>    # one test file or one module's tests
./vendor/bin/sail npm run test:js                  # Vitest
```

## How the code is built

Konventix is a modular monolith. Each module under `app-modules/` has a `SPEC.md` that says what it
does and a `TODO.md` that says what is open. Decisions are recorded as ADRs in
[docs/decisions/](docs/decisions/). Read the module's `SPEC.md` and the ADRs it names before
changing behaviour, and update them in the same change.

- Modules talk to each other through events and read models, never through each other's tables.
- Every tenant-scoped model uses `BelongsToBrand`.
- A change comes with its tests. The full suite runs in CI.
- Proposals and discussions in English or German are fine. Code, comments and commit messages are
  in English.
