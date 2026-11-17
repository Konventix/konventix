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
3. **Add someone by hand:** Anybody who does not sign up themselves you enter on the **Entrants and rosters** page under **Add an entry** (permission `competition.manage-entrants`). Search for the person (name or username) and click **Add entry**. In a solo tournament this makes a team of one, named after their handle if you leave the name empty. In a team tournament you type the team name, the person becomes captain, and the team stays incomplete until the others join with the invite code or you add them with **Add a player**. The person gets a mail, so nobody ends up in a tournament without knowing. The self-service rules apply (a ticket in their own name, one team per competition, a linked account, the entrant limit); a refusal names the reason. This also works after the signup deadline, as long as the competition is published or its signup is closed and no bracket has been drawn.
4. **Match day:** On the desk you schedule matches (**Set time**, **Schedule round**), start them and enter results (**Record**). If the teams report themselves, the other side confirms; on disagreement a dispute arises and you decide it with a reason. **Finish** makes the standings final.
5. **Keep an eye on the schedule:** The **Competition board** lays all of an event's competitions on one time axis, with **Pauses** and the **Call to play**, which calls players to their match.

**Editing a later stage.** As long as a later stage has not started, its row under **Stages** has an **Edit stage** button. It opens the same fields as adding, in that row and filled with the stage's values: name, format, field, **How many advance** and the format's settings. **Save** keeps the change, **Cancel** discards it. The checks are the same as when adding. How many advance is stored on the stage before and applied when this stage is drawn, so it can change even when the stage before is already drawn or finished. A stage has started once it is drawn or has matches, results or times; then there is no button, and the change is refused by any other route as well. You still change the first stage in the **First stage** card. When the format changes, the stage's plan takes the new format's default durations unless you adjusted them yourself, and the projected end in the public programme follows. The change is recorded in the audit log.

## Teams before the start

- **Incomplete teams** are listed on the desk in the **Incomplete rosters** section (under the entrants page). Each one holds a slot. You fill it from the interested list with **Fill up**, or free the slot with **Decline**. The competition does not start while one is left, and there is deliberately no "start anyway" option (D-CMP-62).
- **One team per team size (from 0.45.0, D-CMP-61).** A team that still plays in a competition of another team size (for example a running 1v1) cannot enter a 2v2. The entry is refused and names that competition; the link **Start a new team for this tournament** leads to the **Start a new team** form. When you add someone in the console, it always creates a new team, so the case does not arise there.
- **Finished competitions no longer bind a team (from 0.45.0, D-CMP-59).** A competition that is **finished** or **cancelled** no longer holds a team. A team from a completed 1v1 can grow into a 2v2, by invite code and through you in the console alike. While the 1v1 still runs, the refusal stands.

## Playing a match

The player's view. The example is a CS2 match; where another game differs, it says so.

1. **Link Steam before you sign up.** Without a linked Steam account there is no CS2 match: the server needs your Steam ID. The competition page says so in the **Play** box ("This tournament needs a linked Steam account for everyone on the team") and offers **Link your Steam account**, which leads to **Linked accounts** in your settings. It applies to everyone on the team; if one person is missing it, the match waits for the tournament desk ([Game Ops](game-ops.md)).
2. **Find your next match.** In the live hub the **Next games** card lists your matches with time, opponent and chat. All your teams are under **My tournaments**. Click the match to open its page.
3. **Connect to the server.** Once the server is ready, the card and the match page show a **Game server** section, only for the players of that match. It holds the command `connect address:port; password …`. Two ways in: **Join in Steam** starts CS2 directly, or copy the command with the copy button (**Copy the connect command**) and paste it into the CS2 console. Until a server runs, the section is missing. The server is fetched shortly before the match, so do not expect it hours ahead.
4. **Games without server control.** A game on the **No server control** engine (a Minecraft tournament, say) has no server per match and no **Game server** section. You play where the organizers told you to, and the result is reported by hand (step 6).
5. **Chat.** The match page has a chat for the match. For CS2 the general in-game chat is mirrored with the match chat; the page then says **Also shown in the game server**. Team chat and commands stay out.
6. **Report the result.** Under **Your result** you enter the scores of both sides and click **Report result**. The organizers set per competition who may report; if it says "In this tournament, the organizers enter the results", see the tournament desk after the match. When one team reports, the other side sees "Your opponent reports: …" and clicks **Confirm result**; only then it counts. If the game server reports, the page says so, with **Confirm the game server result**; how much of it counts without you is set by the organizers.
7. **Dispute.** If a result is wrong, click **Dispute result** and say briefly what is wrong. The match shows as **Dispute open**. The organizers see both reports and decide with a reason, which appears in the match history. If you agree with the opponent after all, **Confirm result** settles it.

**The organizers settle a dispute** on the desk under **Open disputes**: both reports side by side (with the proof image, if one was uploaded). **Resolve dispute** opens the dialog; you enter the result and a **Note** that both sides can read.

## Grand Prix: races with several drivers

For racing and party games such as Mario Kart, go-karting or F1, choose **Grand Prix** as the stage's **Format**. All drivers of a stage run several races in lobbies of n drivers; the finishing places are scored with a points table and added into one standings table. The field shrinks from stage to stage (for example 24 → 12 → 4) until the final decides the winner.

**Setting up a stage.** The first stage is set in the **First stage** card at the top of the competition, and saved with the page. Further stages come from **Add another stage** under **Stages**: it opens a small form that adds a stage after the last one and leaves the stages above unchanged; **Add stage** saves it. On the first stage of a new competition, or in that form, choose the format **Grand Prix** and set:

- **Drivers per race** (2 to 16) and **Races per stage**, or the number of **Grand Prix cups per stage** when results are points per Grand Prix. If the field does not divide evenly, the lobbies hold at most n drivers and differ in size by at most one.
- **A result is reported as**: **Placement per race** (the finishing order; the points come from the table) or **Points per Grand Prix** (each driver's total of a cup, as on the Mario Kart result screen).
- **Lobbies**: **Fixed groups** (formed at the draw, every race of the stage in the same lobby) or **Reshuffled for every race**. **Who races together**: **By seeding (snake)** or **Random**, and for reshuffled stages also **By current standings**, so equally strong drivers race together. The lobbies of a reshuffled race are formed as soon as the previous race is fully reported.
- **Points table**: **Linear**, **Mario Kart 8** (15, 12, 10 … 1), **Formula 1** (25, 18, 15 …) or **Custom**. Places beyond the list, and drivers who did not finish, score 0.
- **Advancing from each lobby** and **Fill-ups from the best of the rest**: the best k of every lobby advance, topped up with the best of the rest, so the next stage has full lobbies. With reshuffled lobbies the overall table decides.

Once the lobbies are drawn, drivers per race, races, result unit and lobby mode are frozen; you can still change the points table and who advances, and the table is recomputed.

**On the day.** The desk shows every race as **Lobby A, B …**. A driver of the lobby, or you, reports the finishing place of every driver (1 to n without gaps or repeats; an empty place means "did not finish") or the points of every driver. The others in the lobby agree with **Confirm result** or report something else, and the desk decides as with any dispute. Whoever withdraws or is disqualified leaves the lobby; if only one driver is left, they win the race.

**The standings** rank by points, then wins, then the places (more second places, then third places …), then the result of the last race. If that does not decide it, both stand on the same place, and the table marks **Tie at the cut** as soon as the cut to the next stage runs through the level drivers. Konventix never decides this by an ID: under the table you put the drivers in the order you decide with **Move up** and **Move down**, and save it with **Decide this order**. Until then the next stage cannot be drawn.

**Publicly** everyone sees the races with their finishing order and points, the overall table, the table per lobby, and the marks **Advances** and **Advances (fill-up)**. If a competition has several stages, the page shows the running one (the latest started) with a bar on top to switch to earlier and later stages; this holds for every format.

## Good to know

- As long as someone is entered in a team, their ticket is locked and cannot be reassigned. If the person loses the ticket, they drop out of the team.
- There is no waiting list: when the field is full, it is full. After the signup deadline only the tournament desk adds people. A person can stand in only one team per competition.
- Under **Check-in** you choose **No check-in**, **Self-service** or **At the desk**. Optionally everyone on the team must have been through the entrance first.
- **Who reports** is set per competition (**The desk only** or **The participants**); the desk can always enter. Correcting needs its own permission and pulls follow-up matches along.
- Prizes are display only: Konventix does not record who received a prize.
- **Swiss** can be chosen but generates only the first round; the interface does not pair later rounds yet. Do not plan a real tournament day on it.
- **Cancel competition** leaves the page online, marked as called off, and cannot be undone.

## Planning by script or with Claude

The token API (`/v1`) and the Claude connection can plan competitions: list, create and change disciplines; list, read, create and change competitions (settings and first stage); publish, take back to a draft and cancel; read and replace the prizes; add and remove stages, replace a stage's plan and enter, change and delete the board's pauses; close signup, reopen it and start a competition. A token or a person needs the Competition roles, exactly as in the console: `competition.view-competitions` to read, `competition.manage-competitions` for competitions, stages and the moves above, `competition.manage-schedule` for plans and pauses, `competition.manage-disciplines` for disciplines (listing them also works with `competition.manage-competitions`, so a competition can be created without it). The tournament desk (results, brackets, call to play), entrants, check-in and finishing a competition are not offered.

- **Publish** puts the page on the public pages and into the programme; **cancel** is final and also works on a running competition: the page stays, marked as cancelled, the programme strikes it, the chat room closes, players' ticket locks end and announced matches are called off. Entrants stay on record. **Nobody is mailed** by either call.
- **Close signup** and **start** mail nobody and withdraw nobody (incomplete teams wait for you). **Reopen signup** can mail: if the close date is less than 24 hours away and the "signup closes soon" reminder was not sent before, the captains of incomplete teams and interested players without a team get it within a minute. Start is final; reopening is refused over a drawn bracket.
- Saving prizes replaces the whole list: prizes that are not sent are removed. The same goes for a stage's plan: what is not sent is cleared.
- Only the last stage can be removed, and only while it is not drawn; entrants and drawn brackets are never touched by a stage or plan change. A pause that comes from the programme cannot be changed here. Plans and pauses move the end time the public programme shows.
- Every write is in the audit log; with `dryRun` it is tried and rolled back, and nothing is saved, announced or recorded.
- A read shows how many entrants a competition has, never who they are.

## Try it on the demo brand

- **Demo-LAN Vorverkauf**: pre-signup for the **CS2 5on5 Cup** is open (with a ticket only) and **David Demo** is already in. **Rocket League 2on2** is collecting interest (only someone with a ticket can register interest), the **Zeitrennen** is still a **Draft**. There are prizes, one is provided by Hexatech.
- **Demo-LAN Live**: the **CS2 5on5 Cup** is half played: a quarter-final is running on **Demo-CS2 Server 1**, the semi-final is set for tomorrow, and one match waits for the result report of David, captain of **Team David**, because the other side has reported already. **Rocket League 2on2** runs as a group stage with a dispute and a call to play, and there is the leaderboard **Zeitrennen** (seven confirmed times, two waiting for the tournament desk, one entry without a time) and the **Mario Kart Grand-Prix-Meisterschaft** (a Grand Prix of 24 drivers in six lobbies, cup four half played, a tie in lobby A that the tournament desk has to rule on). **Bens Clan** is on the team lists too. In the **Competition board** look at two night pauses and the **Call to play**, and on the desk at the dispute.
- **Demo-LAN Rückblick** shows finished competitions with standings next to the prize list (the prizes are display only), **Demo-LAN Archiv** a finished tournament, **Demo-Turniertag (abgesagt)** a called-off competition.
- **Demo-LAN Ankündigung** has the **CS2 5on5 Cup**, whose signup opens eight weeks before the event; nobody can register interest there yet, because that takes a ticket.

## Further reading

- [Game Ops (game-ops)](game-ops.md): game catalogue, servers and sessions
- [Agenda (agenda)](agenda.md): tournaments in the programme and pauses
- [Sponsoring (sponsoring)](sponsoring.md): sponsors on a competition and its prizes
- [Community (community)](community.md): chat for a competition and a match
- For developers: [`app-modules/competition/SPEC.md`](../../../../app-modules/competition/SPEC.md)
- Why it is like this: [ADR-0024](../../../decisions/0024-competition-disciplines.md) (disciplines), [ADR-0085](../../../decisions/0085-ticket-lock-and-ticket-holding.md) (ticket lock)
