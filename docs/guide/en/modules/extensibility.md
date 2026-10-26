# Extensibility (extensibility)

The token API is how programs from outside talk to Konventix: a script, a data
import, an integration. They use a versioned JSON interface under `/v1` and sign
in with a token that holds roles like a person. For everyday organising it is
rarely needed; it is a tool for the operator.

**Switchable per brand** (module switch, see
[Setting up a brand](../03-setting-up-a-brand.md#modules)), but here the switch
changes nothing: tokens and the API belong to the operator, not to a brand.

## Who works with it

- **Operator Admin** (operator users) issue tokens, change their roles and revoke
  them. This right cannot be given to a brand role, not even **Brand Admin**;
  someone with brand roles only does not see the page. See
  [What stays with the operator](../06-roles-and-users.md#what-stays-with-the-operator).

## Where to find it

- Console: **Extensibility › API tokens** (`/admin/settings/api-tokens`).
- Prerequisite under **Platform › Operator**: **Token API enabled**, see
  [Operator settings](../02-first-start.md#operator-settings). Without an API
  host of its own (set at installation) `/v1` is not served at all.
- The interface itself: `https://<api-host>/v1/…`, for example `/v1/me` and
  `/v1/openapi.json`.

## Key terms

- **Token** — a program's access key. It acts as an identity of its own, not as
  the person who issued it.
- **Roles** — what the token may do, exactly as with people. You can only hand out
  roles you hold yourself, and only operator-wide roles.
- **Valid for** — 30 days (the default), **Until a date** or **Never**. The
  token's secret appears only once.
- **Status** — **Active**, **Expired** or **Revoked**.
- **Last used** — shows whether a token is still needed (otherwise **Never
  used**).
- **API host** — the API's own host name; it differs from the admin host and from
  all brand domains.

## Everyday tasks

**Issue a token**

1. Open **Extensibility › API tokens**. Under **Issue a token** enter a **Name**,
   tick the **Roles** that are needed (as few as possible) and choose **Valid
   for**.
2. Click **Issue token**. The card **Your new token** shows the secret only once
   ("This secret is shown once. Store it now."): **Copy**, store it safely,
   **Done**.
3. Use it in the program as a bearer token:
   `curl -H "Authorization: Bearer <token>" https://<api-host>/v1/me` shows who
   the token is and which roles and rights it has.

**Change roles or revoke** — In the table open the actions of a row: **Change
roles** takes effect with the token's next request; **Revoke** refuses every
system using this token from its next request on and cannot be undone.

## Good to know

- Treat a token like a password: not in chats, tickets or repositories.
- Every module brings its own endpoints; `/v1/openapi.json` lists them all. Writes
  run through the same rules as the console, and the audit log names the token as
  the actor. On endpoints that offer it, `?dryRun=true` tries a call out without
  saving.
- If the operator switches the token API off, the interface refuses calls with a
  token; the tokens are kept and work again once it is on.
- By default 600 requests per minute are allowed per token.
- When an account is merged, a still active token of the closed account shows up
  in the report ("Still active, review"); issue it again if needed.
- There are no webhooks or OAuth applications; they are planned for later.

## Try it on the demo brand

The demo brand seeds no tokens, because tokens belong to the operator and not to
a brand; it does not switch the module on either. As **Brand Admin** you
therefore do not see the page. If you are **Operator Admin**, open **Extensibility
› API tokens**, issue a practice token with a short lifetime and the smallest
role that works, call `/v1/me` and revoke it afterwards. Agree on this with the
operator first, because the page applies to the whole instance.

## Further reading

- [Help and FAQ (faq)](faq.md): questions can be imported through the token API
- [Roles and users](../06-roles-and-users.md)
- For developers:
  [`app-modules/extensibility/SPEC.md`](../../../../app-modules/extensibility/SPEC.md),
  the [OpenAPI description](../../../api/openapi.json) and why the API exists:
  [ADR-0073](../../../decisions/0073-token-api-for-automation.md)
