# Compliance (compliance)

Compliance manages the legal obligations around data and texts: which policies (terms, withdrawal information, privacy policy, house rules) apply in which version, who agreed when, how long data is kept, and how requests from people about their data are answered. The module explains functions; it does not replace legal advice.

**Always on** — part of every brand's core and cannot be switched off (see [Setting up a brand](../03-setting-up-a-brand.md#modules)).

## Who works with it

- **Brand Admin** maintains the brand's own policies and decides where a text applies. The module ships no default role of its own.
- **Operator Admin** maintains texts and retention rules for all brands and alone handles **Data requests** and the **Audit trail**.
- **Guests** agree to policies, see their agreements and file data requests.

## Where to find it

- **Compliance › Policies**, **Data requests**, **Audit trail**, **Retention**.
- Public: every policy at `/policies/<slug>` and the form `/privacy/request`.
- For guests: in the account **Settings › Privacy** (**Privacy settings**) and, when a required text has changed, the page **Before you continue**.

## Key terms

- **Policy** and **Version** — a text with a sequence of versions; each has **Effective from**. A published version is frozen.
- **Requires explicit agreement** — whoever has not agreed to a new version yet is asked before continuing.
- **Lawful basis** — "Consent" (withdrawable any time), "Contract" or "Legitimate interest" (there a withdrawal is only a request).
- **Checkout role** — the checkout asks for just two texts, the terms (`terms`) and the withdrawal information (`withdrawal`).
- **Where this applies** — assignment to an event, registration type, payment provider or entry condition; without one, the text applies everywhere the brand sells.
- **Data request** — a person's export, deletion or rectification request, with a **Deadline**.

## Everyday tasks

**Publish a new version**

**Compliance › Policies**, open the policy, **New draft version**, set text and **Effective from**, **Save draft**, then **Publish this version**. The steps are described in full in [Legal texts and privacy](../07-legal-texts-and-privacy.md).

**Assign a text to an event**

On the policy's page open the card **Where this applies** and choose the event, registration type or payment provider.

**Handle a data request** (Operator Admin only)

**Compliance › Data requests**, open the request. You see which modules have answered (**Module responses**) and can **Re-dispatch fan-out**, **Refuse request**, **Accept withdrawal** or download the export archive.

## Good to know

- The operator's texts apply to all brands unless a brand publishes its own under the same slug; the brand can only read them.
- A new version of a required policy asks everyone again: do not use it for typos.
- Data requests have a statutory deadline (30 days); a request via the form only starts once the person has opened their confirmation link (valid for 24 hours). A deletion anonymizes records; documents that must be kept by law, such as invoices, remain without personal details.
- **Retention** only takes effect for data categories a module implements, such as the audit trail, the messaging delivery log and entry-condition declarations. **Clock starts** at the **Age of each record** or the **End of the event**.
- Do not mix up: **Registration › Entry conditions** are declarations for reduced or age-restricted tickets ([Registration](registration.md)), not policies.
- In the privacy policy, link the form `/privacy/request`.

## Try it on the demo brand

- **Compliance › Policies** of the demo brand: **Teilnahmebedingungen** (the brand's terms, in three versions: the first superseded, the second current, the third a draft), **Datenschutzerklärung**, **Hausordnung** and **Foto- und Videoeinwilligung**. The house rules and the photo consent are bound to events (**Where this applies**). The terms rest on the lawful basis "contract": a withdrawal there is only a request that the operator approves, and whoever has not agreed to the current version sees the page **Before you continue** when signing in. The texts are examples, not legal advice.
- There are 105 agreements. Withdrawals exist on both paths: effective at once for the photo consent, as a request for the terms, one open and one approved.
- As Anna: **Settings › Privacy** shows the account's agreements with version and date.
- As **Operator Admin**: **Data requests** contains Anna's data export (fulfilled), Emil's export (refused), Ben's export, a deletion and a correction (all still open); open one and look at the module responses. A completed deletion is deliberately missing. The rules are under **Retention**, one of them switched off.
- The form `/privacy/request` needs no account. The confirmation mail goes to the address you enter; use your own, because the demo addresses receive nothing.

## Further reading

- [Legal texts and privacy](../07-legal-texts-and-privacy.md), [Roles and users](../06-roles-and-users.md)
- [Registration](registration.md), [Commerce](commerce.md), [Identity](identity.md)
- For developers: [`app-modules/compliance/SPEC.md`](../../../../app-modules/compliance/SPEC.md); for the "why" of assignments [ADR-0066](../../../decisions/0066-policies-bind-to-what-they-govern.md)
