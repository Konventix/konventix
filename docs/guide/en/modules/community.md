# Community (community)

Community is where a brand's attendees meet: profile pages with a wall, the shoutbox during an event, chats for tournaments and matches, and the moderation that goes with them. Profiles belong to the brand and outlast single events; chat rooms belong to an event, a competition or a match.

**Switchable per brand** (module switch, see [Setting up a brand](../03-setting-up-a-brand.md#modules)). With the module off there are no profile pages and no chats.

## Who works with it

- Attendees maintain their profile and write on walls and in the shoutbox.
- Whoever holds the permission `community.moderate-community` moderates the shoutbox: **Brand Admin** or a role of your own with it. Reported posts and profiles land in the moderation queue that the **Moderator** role works through ([Roles and users](../06-roles-and-users.md)).

## Where to find it

- Console: **Community › Blocked profiles**. You open an event's shoutbox with the **Shoutbox** button on its overview page. Reports are under **Platform › Moderation**. A competition's chats are in its **Chat inbox**.
- Public: profiles at `/u/<username>`. Admitted attendees reach the shoutbox through the **Shoutbox** hub card (**Open the whole room**); competitions and matches have a **Chat**.
- Setting up a profile: **Profile settings** (including the preview "View your profile as others see it").

## Key terms

- **Profile and wall**: a person's page with tagline, status emoji and posts from other members.
- **Shoutbox**: an event's chat ("wall"), only for admitted attendees.
- **Room**: a chat for an event, a competition or a match.
- **Mute** and **Lock the wall**: the moderation tools.
- **Blocked profile**: a brand blocks a person's page; they stay a member.

## Everyday tasks

1. **Moderate the shoutbox:** Open **Shoutbox** on the event. **Lock the wall** (with a note) keeps everything readable but nobody can post; **Unlock the wall** undoes it. On a message you take it down with **Remove** (the reason is for the moderation only) or silence the person for a while with **Mute**. The reason is shown to the person. **Lift mute** ends it.
2. **Handle a reported profile:** In **Platform › Moderation** (tab **Reports**) you pick **Block profile** or **Reset fields…** on a reported profile page; **Dismiss** closes a report that has no merit. You lift a block under **Community › Blocked profiles** with **Unblock**.
3. **Join in at a tournament:** In a competition's **Chat inbox** the tournament desk answers competition and match chats, locks a room or mutes someone.
4. **Connect with someone:** On a profile (for example from the QR code on a badge) tap **Connect**; the other person answers under **My contacts**. See [Badges at the entrance](../10-badges-at-the-entrance.md#connect).

## Good to know

- Only attendees who have been admitted at the entrance can read and write in the shoutbox, and only while the event is running. Once the event is concluded or called off it is read-only for good; the messages are deleted 30 days later (match chats after 90 days).
- Five messages per ten seconds and person are allowed, up to 500 characters each.
- Attendees appear with their username only, never their real name. Only in the tournament desk's chat inbox does the moderation also see real names.
- Each person sets who may see their profile page: **Public**, **Internal** (signed-in members, the default) or **Event only**. Only signed-in members of the brand see and write wall posts.
- A profile block applies only to the brand where it was set and makes the page unreachable for everyone, the person included.
- "Who's here" shows only who is in the room right now. It is no proof of attendance. Achievements do not exist yet.

## Try it on the demo brand

- **Demo-LAN Live**: open **Shoutbox** on the event. You see the weekend's history, a removed line (an advert the moderation deleted) and a person muted until the end, and you can lock the wall. You find the tournaments' chats in a competition's **Chat inbox** and on the match pages; there is a short chat on a match of David's team.
- **Demo-LAN Rückblick** and **Demo-LAN Archiv** have a short shoutbox history, read-only. It is deleted 30 days after the end and so is empty after a few weeks.
- You find profiles with wall posts and replies at `/u/demo-anna`, `/u/demo-ben`, `/u/demo-clara` and `/u/demo-david` and on some members; these four demo accounts have made their profile public. One profile is blocked: **Community › Blocked profiles** shows it with the reason, **Unblock** lifts the block.
- As **Anna Demo**, who is checked in at **Demo-LAN Live**, you can write yourself in the **Shoutbox** hub card.

## Further reading

- [Competition (competition)](competition.md): chats for a competition and a match
- [Identity (identity)](identity.md): profile, username and being listed as an attendee
- [Admission (admission)](admission.md): who counts as admitted
- For developers: [`app-modules/community/SPEC.md`](../../../../app-modules/community/SPEC.md)
- Why it is like this: [ADR-0065](../../../decisions/0065-participant-surfaces-show-the-handle.md) (username instead of real name), [ADR-0067](../../../decisions/0067-community-owns-event-scoped-rooms.md) (rooms belong to events)
