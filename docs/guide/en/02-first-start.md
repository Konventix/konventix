# First start

## Installation

Konventix is installed with the `konventix-helm` chart. The chart sets the
instance up on first install when you fill in the `install` block of the
values:

```yaml
install:
  enabled: true
  operatorName: "My Association e.V."
  adminHost: admin.example.org      # host of the admin console
  adminEmail: admin@example.org     # first admin account
  passwordSecret:
    name: konventix-install          # Secret holding KONVENTIX_ADMIN_PASSWORD
  brandName: "My LAN"                # optional, always together with brandDomain
  brandDomain: www.my-lan.de
```

The password never goes into the values; it lives in a Kubernetes Secret.

Without Helm (or to add something later) the same step runs as a command:

```sh
KONVENTIX_ADMIN_PASSWORD='…' php artisan konventix:install \
  --operator-name="My Association e.V." \
  --admin-host=admin.example.org \
  --admin-email=admin@example.org \
  --brand-name="My LAN" --brand-domain=www.my-lan.de
```

The command may run any number of times; what already exists is left as it
is. `--reset-admin-password` sets a forgotten admin password again.

The setup creates:

- the **operator** with its admin host,
- the **Operator Admin** role and the first admin account holding it,
- optionally the first **brand** with its host,
- the signing keys for admission tickets,
- **placeholders** for the terms of participation, withdrawal information and
  privacy policy. Replace them before you sell anything (see
  [Legal texts](07-legal-texts-and-privacy.md)).

> **DNS:** the admin host and every brand host must point at the instance
> before you can open them in a browser.

## First login

Open `https://<admin-host>/admin` and sign in with the email address and
password from the installation. You land on the console's **Dashboard**. The
sidebar groups the menu, for example **Platform**, **Identity**, **Content**,
**Commerce**, **Messaging** and **Compliance**.

## Operator settings

Under **Platform › Operator** (`/admin/settings/operator`) you maintain what
applies to the whole instance:

- **Name** and **Legal name**, address — shown on invoices and in legal texts.
- Tax details: VAT ID or the small-business rule (§ 19 UStG).
- **Default language**, date and time format.
- **Let visitors create accounts** — opens or closes public sign-up. Existing
  accounts keep signing in. When sign-up is closed in the instance
  configuration (`SIGNUPS_ENABLED=false`, typical for test systems), the
  console says so next to the switch, and the switch has no effect.
- **Token API enabled** — only needed when external programs should access
  Konventix with API tokens (**API tokens**, `/admin/settings/api-tokens`).
  For this you can optionally set a separate API host (`--api-host`, or the
  chart value `install.apiHost`); it must differ from the admin host and from
  every brand domain.

Next: [Setting up a brand](03-setting-up-a-brand.md).
