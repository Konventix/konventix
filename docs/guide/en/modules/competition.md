# Competition (competition)

Competition is the tournament module. You decide what is played, open signup, draw the bracket, enter results and show standings and prizes publicly. Anyone with a ticket in their own name can take part.

**Switchable per brand** (module switch, see [Setting up a brand](../03-setting-up-a-brand.md#modules)). With the module off there are no tournaments, and the game-server automation ([Game Ops](game-ops.md)) does nothing either.

## Who works with it

- **Tournament Admin** may do everything except correct results after the fact; that stays with **Brand Admin** (or a role you give it to). **Tournament Desk** checks teams in, schedules matches and enters results ([Roles and users](../06-roles-and-users.md)).
- Players sign teams up, join with an invite code, check in and report results. Guests read the tournament pages.

## Where to find it

- Console: **Competition › Competitions**, **Competition › Competition board**, **Competition › Disciplines**. On a competition **Tournament desk** opens the desk. The **Demand overview** sits in the list header as soon as an event is picked.
- Public: the event's tournament overview (`/events/<slug>/tournaments`) and one page per competition. Players find their teams under **My tournaments**, reachable from the cards in the live hub and the links in the mails.

## Key terms

- **Discipline**: what is played (video game, tabletop, quiz, judged), with **Team size**, **Average match minutes** and **Draws are possible** as defaults for every competition in it.
- **Competition**: one tournament of an event with a signup window, a participant limit and a status.
- **Stage** (**Stages** in the editor): has a **Format**, such as **Single elimination**, **Round robin**, **Group stage** or **Leaderboard**.
- **Seeding**: the order the draw follows.
- **Dispute**: two teams report different results; the tournament desk decides.

## Everyday tasks

1. **Set up a competition:** Create a discipline under **Disciplines**, then **New competition** (event, discipline, **Signup opens**, **Signup closes**, **Participant limit**, first stage). It begins as a **Draft**. In the **Lifecycle** card you make it visible with **Publish**; signup is then open within the window you set. **Prizes** (with **Provided by**) are maintained in the same editor.
2. **Look after signup and start:** On the desk, **Entrants and rosters** leads to the team list. Incomplete teams you fill with **Fill up** from the interested list or turn down with **Decline**. After **Close signup** (or automatically at the signup deadline) you save the **Seeding** with **Save order**, click **Generate bracket** and then **Start** on the competition. Starting needs a drawn bracket and no incomplete teams.
3. **Match day:** On the desk you schedule matches (**Set time**, **Schedule round**), start them and enter results (**Record**). If the teams report themselves, the other side confirms; on disagreement a dispute arises and you decide it with a reason. **Finish** makes the standings final.
4. **Keep an eye on the schedule:** The **Competition board** lays all of an event's competitions on one time axis, with **Pauses** and the **Call to play**, which calls players to their match.

## Good to know

- As long as someone is entered in a team, their ticket is locked and cannot be reassigned. If the person loses the ticket, they drop out of the team.
- There is no waiting list: when the field is full, it is full. After the signup deadline only the tournament desk adds people. A person can stand in only one team per competition.
- Under **Check-in** you choose **No check-in**, **Self-service** or **At the desk**. Optionally everyone on the team must have been through the entrance first.
- **Who reports** is set per competition (**The desk only** or **The participants**); the desk can always enter. Correcting needs its own permission and pulls follow-up matches along.
- Prizes are display only: Konventix does not record who received a prize.
- **Swiss** can be chosen but generates only the first round; the interface does not pair later rounds yet. Do not plan a real tournament day on it.
- **Cancel competition** leaves the page online, marked as called off, and cannot be undone.

## Try it on the demo brand

- **Demo-LAN Vorverkauf**: pre-signup for the **CS2 5on5 Cup** is open (with a ticket only) and **David Demo** is already in. **Rocket League 2on2** is collecting interest (only someone with a ticket can register interest), the **Zeitrennen** is still a **Draft**. There are prizes, one is provided by Hexatech.
- **Demo-LAN Live**: the **CS2 5on5 Cup** is half played: a quarter-final is running on **Demo-CS2 Server 1**, the semi-final is set for tomorrow, and one match waits for the result report of David, captain of **Team David**, because the other side has reported already. **Rocket League 2on2** runs as a group stage with a dispute and a call to play, and there is the leaderboard **Zeitrennen** (seven confirmed times, two waiting for the tournament desk, one entry without a time). **Bens Clan** is on the team lists too. In the **Competition board** look at two night pauses and the **Call to play**, and on the desk at the dispute.
- **Demo-LAN Rückblick** shows finished competitions with standings next to the prize list (the prizes are display only), **Demo-LAN Archiv** a finished tournament, **Demo-Turniertag (abgesagt)** a called-off competition.
- **Demo-LAN Ankündigung** has the **CS2 5on5 Cup**, whose signup opens eight weeks before the event; nobody can register interest there yet, because that takes a ticket.

## Further reading

- [Game Ops (game-ops)](game-ops.md): game catalogue, servers and sessions
- [Agenda (agenda)](agenda.md): tournaments in the programme and pauses
- [Sponsoring (sponsoring)](sponsoring.md): sponsors on a competition and its prizes
- [Community (community)](community.md): chat for a competition and a match
- For developers: [`app-modules/competition/SPEC.md`](../../../../app-modules/competition/SPEC.md)
- Why it is like this: [ADR-0024](../../../decisions/0024-competition-disciplines.md) (disciplines), [ADR-0085](../../../decisions/0085-ticket-lock-and-ticket-holding.md) (ticket lock)
