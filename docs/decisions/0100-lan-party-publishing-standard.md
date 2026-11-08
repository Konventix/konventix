# ADR-0100: Publishing the LAN Party Publishing Standard from Event, per brand

**Status:** accepted (2026-11-08, operator; decision log Round 31, D-PUB-01 to
D-PUB-03; GitLab #757). Built in 0.42.3. Builds on ADR-0004, ADR-0010, ADR-0015,
ADR-0027 and ADR-0029. It reverses the inventory's "drop" of the LAN fields
(EVT-F-013, PUB-F-006 in `docs/inventory/content-messaging-community.md`) and
settles the "defer post-release" of the document itself (PUB-F-001..008).

## Context

LAN directories read a machine-readable document from
`/.well-known/lan-party.json`, defined by the LAN Party Publishing Standard
(LPPS, https://github.com/jamesread/lan-party-publishing-standard). LanCore
published one; the migration inventory moved it to Event after the release and
dropped the LAN-specific fields as a baked-in assumption. A brand that runs LANs
(SXLAN, the demo brand) wants to be found by those directories, so the fields come
back. A brand that runs anything else must not publish a LAN document by accident.

Three facts shaped the design:

- **The document is a public view of data other modules own.** Capacity and tickets
  belong to Registration (ADR-0005); Event may not read them (ADR-0004).
- **Brands share one application.** Each brand host answers for itself; the
  operator's and the MCP host have no brand to publish.
- **The standard is the contract.** The v2 JSON schema fixes types, enums and
  required fields. Dates are local, without an offset ("as stated by the organiser").

## Decision

1. **Scope: the full v2 document** (D-PUB-01), LAN details included: attendance mode,
   sleeping, showers, alcohol, smoking, age and food policy, and the three connection
   speeds. They live in one optional record per event (`event_lan_details`, at most one
   row per event), not as columns on `events`. The policies are the standard's 0-15
   bitsets, stored as sent. An event with no record says nothing about them.
2. **Off until a brand switches it on** (D-PUB-02). A per-brand row
   (`lpps_brand_settings`: the switch, the Steam group and the Discord invite) owned by
   Event, keyed by brand id. Then every public event that is announced, published or
   running, plus cancelled ones until their end, whose end has not passed, is listed,
   unless its record says "not listed". Listing stays separate from publishing.
3. **The endpoint.** `GET /.well-known/lan-party.json` on every brand host and nowhere
   else, 404 while the switch is off. It sits in the `lean` route group: no session,
   no cookie. `application/json`, `Access-Control-Allow-Origin: *`,
   `Cache-Control: public, max-age=300`, an ETag.
4. **Cached about five minutes per brand, not invalidated on every write.** LanCore
   rebuilt on any Event, Venue, Address or ticket write. A document is read a few times
   a day by crawlers, and the figures it carries (places left, a sale window opening)
   change with registrations, which would invalidate it all the time. A five-minute
   `BrandCache` entry is simpler and bounded. Saving LAN details or the brand's settings
   moves it at once, because the person who just edited it looks at it next.
5. **Public data only, built from what the public page shows.** Events come from
   `PublicEventsQuery`, the public list's own rule. Capacity and remaining places come
   from Platform's `Sales\EventCapacity` (the numbers behind the hero's bar); tickets
   from a new Platform contract, `Sales\PublicTicketOffers`, which Registration binds to
   `Offers\PublicOffers`, the query the landing page already uses. A hidden, link-only,
   invite-only or crew ticket type, and one whose sale is over, cannot be listed. No
   person's data is read. A test holds the document to the schema's own property names.
6. **Mapping choices where the schema leaves room.**
   - `publisherUniqueId` of the organisation is the brand's id, so it survives a domain
     change; `websiteUrl` is the brand's primary host.
   - An event without a venue (online only) is left out: the standard nests events in
     venues. LanCore does the same. An event with several venues is nested under its
     primary one, once.
   - A cancelled event is `EventCancelled` and advertises no tickets; every other is
     `EventScheduled`. The model has no postponed or rescheduled state to report.
   - Ticket availability: before the sale `PreSale`, on sale `InStock`, quota gone (or
     held only in carts) `SoldOut`, sale over `Discontinued`. `LimitedAvailability` is
     not used: "few left" is a per-block threshold, not a fact of the ticket.
   - The price is what the public page prints: the end price for a gross type, the net
     amount for a net type or where none could be computed. The sale window is
     `availabilityStarts`/`availabilityEnds`, in the event's local time. `validFrom` and
     `validThrough` (the admission window) are not filled.
   - The organisation's `description` is omitted: a brand has no public description.
7. **Console.** A "LAN directories" card on the brand edit page (switch, Steam group,
   Discord invite) through `SaveLppsBrandSettings`, behind `platform.manage-brands`, the
   right that edits the brand, which is operator-only; and a "LAN details" card on the
   event edit page, shown only while the brand has LPPS on, through
   `SaveEventLanDetails`, behind `event.update-event`. Both audit. The links must be
   https on steamcommunity.com, discord.gg or discord.com.
8. **Discovery.** While the switch is on, the brand host's pages carry
   `<link rel="alternate" type="application/json" href="/.well-known/lan-party.json" title="LAN Party">`.
9. **Validated against the schema in a test**, with the v2 schema vendored unchanged
   (`app-modules/event/tests/Fixtures`, source URL and date beside it).

## Consequences

- Event gains a second per-brand table and a second per-event table, both additive and
  reversible. No column of `events` changes.
- A brand's people other than the operator cannot yet switch LPPS on; if that is wanted,
  Event needs a brand-holdable right of its own (as Commerce did with
  `commerce.manage-brand-settings`).
- The directory sees changes up to five minutes late. A crawler that wants fresher data
  gets it from the ETag round trip, not from us.
- The token API does not carry the listing switch or the LAN details yet. Both have
  Actions to call; adding them is a later, small step through the same Actions.
