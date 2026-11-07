# Sponsoring (sponsoring)

Sponsoring manages a brand's sponsors and shows them where visitors and attendees look: on the event page, in the live hub, at competitions, as donors of prizes and in two page blocks. The money behind a sponsorship deal (quotes, invoices) is not part of it; that belongs to the shop.

**Switchable per brand** (module switch, see [Setting up a brand](../03-setting-up-a-brand.md#modules)). With the module off, nothing shows sponsors, not even a prize; the stored data stays.

## Who works with it

- **Sponsor Manager** maintains the sponsors, picks them for events and competitions, and may look through the media library to choose a logo (read only; uploading needs the media role). **Event Sponsors** may only pick, not maintain. **Brand Admin** may do both ([Roles and users](../06-roles-and-users.md)).
- Whoever edits pages can put sponsors into the two blocks.
- Visitors see the logos and can open the sponsor's website.

## Where to find it

- Console: **Sponsoring › Sponsors**. On an event the **Sponsors** button opens its selection, on a competition the **Sponsors** link with a count.
- Public: the **Sponsors** section on the event page, the **Sponsors** hub card, "Sponsored by" and "Presented by" on tournament pages and "Provided by" on prizes.
- Page editor (**Content › Pages**): the **Sponsors** and **Sponsor hero** blocks.

## Key terms

- **Sponsor**: name, website, logo in light and optionally dark, a description and the **Active** switch. Sponsors belong to the brand.
- **Selection**: the ordered list of sponsors of an event or a competition. Each event picks from the brand's list.
- **Sponsors block**: an ordered row of logos with **Heading (optional)** and **Logo size** (**Small** or **Large**).
- **Sponsor hero**: one single sponsor, presented large, with its own text or its description.
- **Provided by**: a prize names its sponsor.

## Everyday tasks

1. **Add a sponsor:** **New sponsor**, then name, website and **Logo (light mode)** from the brand's media library (landscape). A **Logo (dark mode)** is optional; without it the light one is used in both themes. The **Preview** shows both backgrounds. **Save**.
2. **Pick for an event:** Open **Sponsors** on the event, add from **Other sponsors of this brand** with **Add**, sort with "Move … up"/"Move … down" and **Save**. For a competition it works the same through **Sponsors** in the editor.
3. **Show on a page:** In the page editor put in the **Sponsors** block (pick sponsors, **Logo size**) or **Sponsor hero** (**Sponsor to present**, optionally **Heading** and **Text**). For a prize you name the sponsor under **Provided by**.

## Good to know

- An active sponsor is shown. An inactive one stays hidden until the event has ended and shows up afterwards; that keeps the retrospective complete. Page blocks show active sponsors only.
- "Ended" means the event's scheduled end has passed, not its status.
- You can delete a sponsor only once no event, competition, prize or page block uses it any more. Deactivate it instead.
- A logo must be an image and wider than it is tall.
- A called-off competition keeps showing its sponsors on its page.

## Managing sponsors by script or with Claude

The token API (`/v1`) and the Claude connection can list, create, change and delete sponsors, and show and replace the sponsors of an event or a competition. The roles are the console's: **Sponsor Manager** (`sponsoring.manage-sponsors`) for the sponsors themselves, **Event Sponsors** (`sponsoring.select-event-sponsors`) for the selections.

- A logo is **a file's id in the media library**. Upload the picture with `POST /v1/brands/{brand}/media` (a multipart form with `file` and optionally `altText`; JPEG, PNG, GIF, WebP or PDF up to 10 MB, no SVG; needs `platform.manage-media`) and the answer carries its id. Or list the library (`platform.view-media`, images only on request, with each file's size and whether it is landscape) and pick an id. Then give that id on the sponsor. Claude cannot upload a file; the token API can.
- A selection is **replaced as a whole**: the sponsors you name, in that order, are the selection, and any sponsor not named is removed from it (the sponsor itself stays). Read the selection first and send the full list.
- A sponsor that an event, a competition, a prize or a page block still uses cannot be deleted: the API answers 409 `in_use`. Deactivate it instead.
- Every write is in the audit log, with the token or the person as the actor. With `dryRun` a write is tried and rolled back: nothing is saved and nothing is logged.

## Try it on the demo brand

- Under **Sponsoring › Sponsors** there are four sponsors, **Hexatech**, **Northwind Energy**, **Byteforge** and **Pixelwerk**, which is **Inactive**, all with a logo for light and dark mode. The **Preview** shows both. The home page shows them in the **Sponsors** block.
- **Demo-LAN Rückblick** (concluded) has sponsors picked, the inactive Pixelwerk among them: because the event is over, it appears on the event page. If you pick it on a running event, it stays in the selection with the note **Hidden while the event has not ended** and appears only after the end.
- On **Demo-LAN Vorverkauf** one of the prizes is provided by Hexatech: open the competition and look under **Prizes** at **Provided by**.

## Further reading

- [Competition (competition)](competition.md): prizes and sponsors on a competition
- [Event (event)](event.md): event page and live hub
- [Content (content)](content.md): editing pages and blocks
- For developers: [`app-modules/sponsoring/SPEC.md`](../../../../app-modules/sponsoring/SPEC.md)
