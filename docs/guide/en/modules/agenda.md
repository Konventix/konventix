# Agenda (agenda)

Agenda is the published programme of an event: what happens when and where. The programme is public, with no account and no ticket. You maintain tracks, locations and programme items, bring competitions into the programme and can turn a programme item into a pause for the tournaments.

**Switchable per brand** (module switch, see [Setting up a brand](../03-setting-up-a-brand.md#modules)). With the module off there is neither the public programme page nor the editor.

## Who works with it

- **Programme Editor** puts the programme together and publishes it; **Brand Admin** may do so as well ([Roles and users](../06-roles-and-users.md)).
- Everyone else reads: guests on the programme page, admitted attendees also in the **Now / Up next** hub card.

## Where to find it

- Console: Agenda has no menu entry of its own. On an event's overview page the **Programme** button opens the editor.
- Public: `/events/<slug>/programm` with a day switcher, a column per track and a list view for phones.
- Live hub (`/live`): the **Now / Up next** card. The organisers set the card's place in the hub layout (**Live hub** button on the overview page).

## Key terms

- **Programme item**: an entry with title, description, **Speaker**, track, location, start and end. It is a **Draft** until you publish it.
- **Track**: a column of the programme (stage, room, theme).
- **Location**: a room from your own list (e.g. "Halle 3"); alternatively a **Location note** as free text.
- **Competition in the programme**: a published competition that you pull into the plan; it shows as an open-ended block, marked **Tournament**.
- **Pauses tournaments**: turns a programme item into a pause for the competition board.

## Everyday tasks

1. **Build the programme:** Create your columns and rooms with **Add track** and **Add location** and keep them with **Save tracks and locations**. Then **Add item**: title, track, location, start, end, **Save item**. It stays a draft until you click **Publish**.
2. **Change or call something off:** Published items can be moved. With **Call off** and a reason the item stays on the programme, struck through, so nobody turns up in vain. **Delete item** removes it entirely; call it off instead if anyone has seen it.
3. **Bring tournaments in:** In the **Competitions** section you pick the competitions, assign them to a **Track** and sort them. **Save competitions** puts them on the programme. The start time comes from the competition.
4. **A pause for tournaments:** On the programme item set **Pauses tournaments** to **Fully** or **Slows them** (then **Pace (0.05–0.95)**). The **Competition board** takes the pause over.

## Good to know

- A programme item needs at least a start or an end ("from 12:00", "until 08:00"). A pause needs both and takes effect only once the item is published.
- The public programme page exists only for events that are published, running or concluded. Without event days the programme has nothing to group items under.
- All times are in the event's timezone, not the reader's.
- Competitions appear only once they are published and have a start time; a called-off one stays on, struck through. Single matches never enter the programme.
- If you remove a track, its items stay without a column; if you remove a location, they keep only their location note.
- A shift in [Staffing](staffing.md) is not a programme item, even when it takes place at the same time.

## Editing by script or with Claude

The token API (`/v1`) and the Claude connection can edit an event's programme: read and write the tracks, the places and the competition selection, and list (with their state), create, change, publish, cancel and delete programme items. All that is needed is the role holding `agenda.manage-agenda`, exactly as in the console.

- **Tracks, places and the competition selection are always replaced as a whole:** whatever is not named is removed (items on a removed track or place stay, without a track or place). `dryRun` shows beforehand what would happen.
- A new item is a draft; only **Publish** makes it public, **Cancel** leaves it on the page, struck through, with the reason. A published item cannot be deleted, only cancelled.
- Every write is in the audit log (the console's too), with the token or the person. With `dryRun` nothing is saved, nothing is logged and no competition pause changes. No mail or message goes out.

## Try it on the demo brand

- **Demo-LAN Vorverkauf**: in the editor (**Programme** button) you see the tracks **Bühne**, **Turniere** and **Orga**, the locations (Hauptbühne, Turnierbereich, Infopoint, Kaffeebar, Foyer, Haupthalle) and the three-day programme: published and still unpublished items, a called-off one, an item "from 10:00" and one "until 09:00", one running through the night and two that pause tournaments (the lunch break completely, the pizza break slowed down). Try **Publish** and **Call off**.
- **Demo-LAN Live**: the programme page lists items that are running right now or follow soon; the **Now / Up next** hub card shows the same. Pauses from the programme appear in the **Competition board**.
- **Demo-LAN Rückblick** and **Demo-LAN Archiv** have a short history with one called-off item, **Demo-LAN Ankündigung** and **Demo-LAN Planung** only drafts, and **Demo-Turniertag (abgesagt)** a one-day programme that was called off with the event.
- You can pull the event's competitions into the programme in the **Competitions** section of the editor.

## Further reading

- [Competition (competition)](competition.md): start times and the competition board
- [Event (event)](event.md): event days, status and the live hub layout
- For developers: [`app-modules/agenda/SPEC.md`](../../../../app-modules/agenda/SPEC.md)
