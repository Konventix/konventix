# Staffing (staffing)

Staffing is for the people who run an event rather than attend it: teams, shifts and who takes them. The lead builds the roster and fills gaps, helpers sign up themselves or give a shift back. Whoever belongs to the crew has one ticket that admits them to the whole event, whether a lead put them on the **crew list** by hand or they took a shift. Small events need no teams and no shifts at all.

**Switchable per brand** (module switch, see [Setting up a brand](../03-setting-up-a-brand.md#modules)). With the module off there are no teams, no roster and no crew section; registration and admission carry on.

## Who works with it

- **Staffing Lead** plans teams and shifts and places people on them. **Helper** sees the roster, takes shifts and gives them back. **Brand Admin** may do everything ([Roles and users](../06-roles-and-users.md)).
- Both roles work in the console and see only what their role allows there. Visitors see at most the public crew section.

## Where to find it

- Console: **Staffing › Staffing** picks the event. On an event's overview page the **Staffing** button opens its roster; from there **Crew list** leads to the crew list and **Teams** to the team list.
- Public: the **Crew** section on the event page.

## Key terms

- **Team**: an area of work (e.g. entrance, bar) with **Area** as a label. Teams belong to one event.
- **Shift**: a stretch of time for a team. It stays a **Draft** until you publish it and can be booked only after that. A shift has one or more **Roles** with **People** as the target.
- **Crew list**: who belongs to the event's crew, as a matrix. Rows are people, columns are teams, and the cell holds what the person does in the team as free text (**Lead**, **Deputy** and **Member** are suggestions, you can write anything up to 60 characters). An empty cell means not in the team. The function grants no rights.
- **Crew ticket**: one ticket per person and event, valid for the whole event, with no hours and no break rules, also before the doors open (build-up). Crew may leave and come back as often as they like, even where the event allows guests to enter only once.
- **Request**: on teams that need confirmation, helpers only request a slot (**Requested**) and a lead decides.
- **Gap**: even counting every open request there are fewer people than the target. Otherwise the shift reads **Requests pending** (enough only once the requests are confirmed) or **Fully staffed**.

## Everyday tasks

1. **Set up the roster:** Open **Teams** and create a team with **New team** (name, area; **Sign-ups need a lead’s confirmation** if helpers should only request). In the roster **New shift** sets team, title, day, **Start time**, **End time** and roles. The shift stays a draft until you **Publish** it.
2. **Take a shift:** In the roster **Mine** shows your shifts. On a free slot (**Open**) click **Take this**, on a team with confirmation **Request**. **Give back** (or **Withdraw request**) hands the shift in again.
3. **Put crew on the list without a shift:** Open **Crew list** and click **Add to the crew**. The search finds the brand's members by name, handle or email. The person has their crew ticket at once; no team and no shift is needed. **New team** creates a team right on the page. Click a cell to put the person in a team and write their function; **Take out of the team** empties the cell. **Remove** takes the person off the list: their ticket stops working, also if they are already checked in, and shifts they still hold are released (the confirmation names how many). People who are crew only through shifts are on the list as well and marked as such; with many people the **Find a person** field helps, with many teams the table scrolls sideways.
4. **Fill gaps:** The **Gaps only** filter shows where people are missing. **Assign** searches the brand's members by name, handle or email. You decide requests with **Confirm** or **Decline**, and **Release from shift** takes a person off a shift again. The **Timeline** view puts the shifts on a time axis; dragging a shift moves it.

## Good to know

- Signing up works only for published, not cancelled shifts, only while there is room, and only once per shift and person.
- Whoever gets a shift confirmed is crew and has **one** crew ticket with **one** QR code, however many shifts. When a person's last shift ends (given back, released, cancelled) and nobody put them on the crew list by hand, the ticket lapses. Someone added by hand keeps it until they are removed.
- **Nobody is notified** when they are added. Tell the person yourself; the ticket is among their tickets.
- Deleting a team removes only its cells in the crew list (the confirmation names how many); the people stay on the list.
- **Cancel shift** releases everyone on it.
- Times are in the event's timezone; an end before the start falls on the next morning.
- A team can be deleted only once it has no shifts left.
- The crew section names the people on the crew list who have a username and ticked **List me as an attendee on event pages I am registered for** in their profile. Each team shows at most twelve people and counts the rest; whoever is on shift right now is marked (**On duty now**, which exists for shifts only). Crew in no team appear under **Further crew**. The function from the crew list is never shown there.

## Planning by script or with Claude

The token API (`/v1`) and the Claude connection can plan the crew: read the crew list, add or remove someone and set their function in a team; list, create, change and delete teams; list, create, change, publish and cancel shifts; list who is on which shift; search the members who can be assigned; assign, confirm, decline and release. Nothing else is needed than the Staffing roles: a token or a person needs `staffing.view-roster` to read and `staffing.manage-teams`, `staffing.manage-shifts`, `staffing.manage-shift-roles` and `staffing.manage-assignments` to write, exactly as in the console. Taking a shift and giving it back are the helper's own acts and are not offered.

- Every call does what the console button does, nothing more: assigning, confirming or adding issues the crew ticket, releasing, cancelling or removing withdraws it (when nothing else makes the person crew). **No mail or message goes to the person** from the console or from the API.
- Every write is in the audit log, with the token or the person as the actor. With `dryRun` a write is tried and rolled back: nothing is saved, no ticket is issued and no audit entry is written.
- A shift edit names the version it was read at; if someone else changed the shift meanwhile it is refused (409) and the shift has to be read again.
- The roster, the crew list and the member search return people: id, name and handle, never an e-mail address (the address is only searched). Through Claude these reads are recorded in the audit log. Reading the crew list needs `staffing.view-roster`, writing it `staffing.manage-assignments`.

## Try it on the demo brand

- Log in as **Clara Demo** (role **Helper**) and open **Staffing**. On **Demo-LAN Live** one of her shifts at the Infopoint is running at seed time; on **Demo-LAN Vorverkauf** she has taken a shift and given one back. Hanna too has an accepted shift in team Einlass at **Demo-LAN Live**.
- As Brand Admin you see free, filled, one cancelled and one unpublished shift on **Demo-LAN Vorverkauf**, in the teams **Einlass**, **Bar**, **Technik**, **Turnierleitung** and **Auf- und Abbau**. Try **Gaps only**, **Assign** and the **Timeline** view.
- **Demo-LAN Rückblick** shows the roster after the event, **Demo-LAN Planung** only teams without shifts; **Demo-LAN Ankündigung** has no staffing yet.
- On **Demo-LAN Vorverkauf** **Crew list** shows the matrix with functions (Lead, Deputy, Member) and two people who are only on the list, with no team and no shift.
- The **Crew** section is on the event pages from the start: Clara and about two thirds of the members ticked the listing in their profile. Untick it as **Clara Demo** and reload the event page to see it disappear.

## Further reading

- [Admission (admission)](admission.md): the crew ticket as an access right
- [Agenda (agenda)](agenda.md): the public programme; a shift is not a programme item
- [Setting up a brand](../03-setting-up-a-brand.md#modules) and [Roles and users](../06-roles-and-users.md)
- For developers: [`app-modules/staffing/SPEC.md`](../../../../app-modules/staffing/SPEC.md)
