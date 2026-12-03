<h1>
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="docs/assets/logo/konventix-horizontal-travertine.svg">
    <img src="docs/assets/logo/konventix-horizontal-ink.svg" alt="Konventix" height="48">
  </picture>
</h1>

Self-hostable event management for associations and organisers in the DACH region:
tickets, admission, shop, seat plans, staff planning, tournaments, programme and content,
for many brands and events on one instance.

One **operator** (the legal entity running the instance) runs several **brands**, each
with its own domains, theme and set of modules; each brand runs its **events**. A request's
host decides the brand. This is brand scoping, not multi-tenancy
([overview](docs/architecture/overview.md)).

## Features

- **Tickets and registration**: ticket types with sales windows, quotas, approval and
  invite-only types, waitlist, entry conditions, row tickets for groups.
- **Checkout and shop**: cart, orders and invoices, Stripe, Mollie, Unzer, bank transfer
  and on-site payment, vouchers, a waiting room for the rush, pre-orders collected at the
  event.
- **Admission**: signed tickets with named holders and claim links, check-in desk and
  offline-capable entrance devices, checkpoints, badges.
- **Seat plans and resources**: plan editor, seat picker, row tickets, stations, a public
  seat plan with opt-in names.
- **Staff planning**: teams, shifts, self-service or approval, crew badges.
- **Competitions**: brackets, groups, leaderboards, pre-signup tied to tickets, CS2 game
  servers through Spawnpoint and TMT2.
- **Programme and content**: agenda, news and announcements, block-based pages, galleries,
  FAQ, sponsors, profiles and event chat.
- **Operations**: mail, in-app and push messages, a support desk, GDPR tooling (consents,
  data requests, retention, audit log), a token API.

Each module has a short introduction for organisers:
[Deutsch](docs/guide/de/modules/README.md) · [English](docs/guide/en/modules/README.md).

## Tech stack

PHP 8.5, Laravel 13, Inertia 3, Vue 3, TypeScript, Tailwind CSS 4 · PostgreSQL, Redis
(Valkey in production) · Octane on FrankenPHP, Horizon, Reverb · Pest, PHPStan, Pint,
Vitest, ESLint, Prettier. It ships as one container image, deployed with a Helm chart. Every
[release](https://github.com/Konventix/konventix/releases) publishes the image as
`ghcr.io/konventix/konventix:X.Y.Z`; `docker build .` gives you the same from a checkout. The
chart lives in a repository of its own that is not public yet; what it has to provide is in
[docs/helm-chart-requirements.md](docs/helm-chart-requirements.md).

## Getting started

Requirements: Docker. PHP on the host is optional.

```bash
cp .env.example .env    # before the first `sail up`, see docs/development.md
docker run --rm -v "$(pwd)":/opt -w /opt laravelsail/php85-composer:latest composer install
./vendor/bin/sail up -d
./vendor/bin/sail artisan key:generate
./vendor/bin/sail artisan konventix:seed --default --fresh   # migrate and seed demo data
./vendor/bin/sail npm install && ./vendor/bin/sail npm run build
```

Then open:

| What | Where |
| --- | --- |
| Admin console | <http://admin.localhost/admin>, `admin@konventix.test` / `password` |
| Demo brands | <http://sxlan.localhost>, <http://xpertise.localhost>, <http://nordcon.localhost> |
| Mail (Mailpit) | <http://localhost:8025> |

`konventix:seed --showcase` adds the showcase brand **Konventix Demo** on
<http://demo.localhost>: every module in use, one event per lifecycle stage and log-in
personas. Unlike `--default`, it only adds data, so it is also the way to put demo data on a
test instance.

## Development

| Command | Does |
| --- | --- |
| `./vendor/bin/sail composer verify` | Pint, PHPStan and the tests the changed paths map to |
| `./vendor/bin/sail artisan test --compact <path>` | one test file or one module's tests |
| `./vendor/bin/sail composer test` | the full suite in parallel; usually left to CI |
| `./vendor/bin/sail npm run dev` | Vite dev server |
| `./vendor/bin/sail artisan make:module <name>` | a new module from `stubs/app-modules/` |
| `./vendor/bin/sail artisan octane:reload` | reload the workers after a change outside the watch list |

Setup traps, object storage, the file watcher, Stripe webhooks, load tests and the code
conventions are in [docs/development.md](docs/development.md).

## Project layout

```
app/            host layer: framework wiring and the composition root (demo seed)
app-modules/    the domain modules, one composer package each (InterNACHI/modular)
resources/      host frontend: layouts, shared components, design tokens
database/       host migrations and the demo seeders
docs/           guide, architecture, decisions, operations
tests/          cross-module, architecture and load tests
contrib/        CI helpers, hooks, observability, scripts
```

| Tier | Modules | Active |
| --- | --- | --- |
| Kernel | platform, identity, event, compliance, messaging, support | always |
| Core | registration, admission, commerce, content | always |
| Modules | staffing, resources, competition, game-ops, agenda, community, sponsoring, gallery, faq, newsletter, extensibility | per brand |

Modules depend only on `platform`. They share no models and talk through ID-only events and
Platform contracts; business logic lives in Actions; brand-owned data is scoped by
`BelongsToBrand`. The rules are in [CLAUDE_extra.md](CLAUDE_extra.md) and `.ai/rules/`, and
the reasons in [docs/architecture/](docs/architecture/) and the ADRs.

## Documentation

| Topic | Where |
| --- | --- |
| Guide for operators and admins | [docs/guide](docs/guide/README.md) (Deutsch, English) |
| Module introductions | [Deutsch](docs/guide/de/modules/README.md) · [English](docs/guide/en/modules/README.md) |
| Demo brand and test instance | [Deutsch](docs/guide/de/08-demo-brand-und-testumgebung.md) · [English](docs/guide/en/08-demo-brand-and-test-instance.md) |
| Architecture | [overview](docs/architecture/overview.md), [module map](docs/architecture/module-map.md), [theming](docs/architecture/theming.md) |
| Decisions | [ADRs](docs/decisions/), [decision log](docs/inventory/decision-log.md) |
| Operations | [operations](docs/operations.md), [restore](docs/restore.md), [acceptance runbook](docs/runbook-acceptance.md) |
| Deployment | [chart requirements](docs/helm-chart-requirements.md) |
| API | [OpenAPI](docs/api/openapi.json), served by an instance at `/v1/openapi.json` |
| Development | [docs/development.md](docs/development.md) |

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md). Each module's `SPEC.md` says what it does and its
`TODO.md` what is open. Code contributions require a contributor licence agreement
([ADR-0011](docs/decisions/0011-agpl-open-core.md)). Report security problems privately, see
[SECURITY.md](SECURITY.md).

## License

Copyright © 2026 Markus Kohn. Licensed under the GNU Affero General Public License, version 3
or later, see [LICENSE](LICENSE). Copyright is held solely by the author, which keeps dual
licensing open (ADR-0011).

The Konventix name and logo (`docs/assets/logo/`) are brand identifiers of the project and are
not licensed under the AGPL: use them unmodified to refer to Konventix, not as the identity of a
fork.
