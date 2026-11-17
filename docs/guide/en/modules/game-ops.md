# Game Ops (game-ops)

Game Ops looks after the technology behind a match. For Counter-Strike 2 it can lease a server shortly before the scheduled game (from **Spawnpoint**), create the match in the tournament tool **TMT2** with both teams, report the final score to the competition and return the server. If something goes wrong, the match lands with the tournament desk. The module is deliberately game-specific and depends entirely on [Competition](competition.md).

**Switchable per brand** (module switch, see [Setting up a brand](../03-setting-up-a-brand.md#modules)). With it off, tournaments carry on as usual; nothing is leased or set up.

## Who works with it

- **GameOps Operator** maintains the game catalogue and the game servers and looks after the sessions. **Brand Admin** may do the same, except for the connections.
- Only operator users maintain the **connections** to Spawnpoint and TMT2: they hold credentials that are not handed to brands ([Roles and users](../06-roles-and-users.md)).
- Players see the address and password of their server on the match page (**Game server**) and in the **Next games** hub card.

## Where to find it

- Console: **Game Ops › Game catalogue**, **Game Ops › GameOps connections** (operators only), **Game Ops › Game sessions** and **Game Ops › Game servers**.
- You choose a discipline's game under **Competition › Disciplines** (fields **Game** and **Game mode**).

## Key terms

- **Game** and **mode**: an entry in the game catalogue with variants (e.g. 5v5), each with **Team size** and **Servers** (where its servers come from: a Spawnpoint lease, a free server from the catalogue, or none). A lease mode also has a **Spawnpoint template** and **Server lifetime (seconds)**; a lease or catalogue mode has a **Lead time (minutes)**.
- **Connection**: where the brand leases servers (Spawnpoint) and sets up matches (TMT2).
- **Session**: the server run for exactly one match. Stages: **Waiting**, **Getting a server**, **Setting up**, **Live**, **Ended**; plus **Cancelled** and **Needs the desk**.
- **Game server**: a server of your own that you keep ready with address and passwords; the desk attaches it to a match when needed.
- **Lead time**: this many minutes before the game the module fetches the server.

## Everyday tasks

1. **Add a game:** In the **Game catalogue** click **New game** (name, slug, **Engine**) and add the variants on the game with **Add mode**. After that you pick game and mode in the discipline.
2. **Keep your own server ready:** Under **Game servers** click **New server** (name, **Game**, **Address**, **Port**, **Spectator (TV) port**, passwords). **Disable** takes it out of the picker without deleting it.
3. **Look after a session:** Open the match under **Game sessions**. Depending on the situation the page offers **Start server now**, **Retry**, **Attach manual server** (from the catalogue or typed in), **Set up anyway**, **Release server** and **Abandon session**. Releasing or abandoning a live match asks first.
4. **Rehearse the flow without a rented server:** On staging or the demo brand, create a competition with a CS2 game and schedule a match. Open it under **Game sessions** and click **Attach manual server**; pick a server from the catalogue (on the demo brand **Demo-CS2 Server 1**) or type the details. The server needs an RCON password. The module sets the match up on it, and once the session is **Live** the players see the **Game server** section with the join link ([Competition](competition.md#playing-a-match)). This works only if the brand has a **TMT2 connection**. Without one the session fails with "No TMT2 connection is configured for this brand" and sits on **Needs the desk**. The demo brand deliberately has none; whoever maintains the operator connections knows whether staging has one. Without TMT2 you can still rehearse everything but the server part: pick a game on the **No server control** engine for the competition, then there is no session, and reporting, confirming, dispute and chat run as on tournament day.

## Good to know

- A mode with **Spawnpoint lease** needs both connections and a **Spawnpoint template**. A mode with **Free server from the catalogue** takes a free enabled CS2 server of the brand's catalogue (one assigned to the match's event first) and needs only the TMT2 connection; when all are taken the match keeps waiting and is retried every minute. A mode with **No server, played by hand** gets no session. Otherwise you attach servers by hand (**Attach manual server**).
- **Retry** keeps a server you attached by hand or the catalogue gave and sets the match up on it again; only a Spawnpoint lease is given back and asked for again.
- There are two **Engines**: `cs2` with automatic servers and **No server control**. Games of the second kind have no session and no server per match; results are reported or entered by hand.
- Everyone on the team needs a linked Steam account. If one is missing, the session waits for the tournament desk with "Players without Steam linked"; **Set up anyway** moves it on.
- A match whose time is more than an hour in the past no longer starts by itself ("Too late for automatic start"); the desk can still start it.
- What the server reports does not decide alone: on the competition or the discipline you set under **Results from the game server** whether it is taken over (**Take it over automatically**), **Both teams confirm it**, **The desk confirms it** or only noted.
- If TMT2 goes quiet during a live match, nothing is torn down; the session is only marked as having no sign of life.
- The match chat ([Community](community.md)) and the general chat in the game are mirrored; team chat and commands stay out.

## Try it on the demo brand

- The **Game catalogue** of the demo brand holds Counter-Strike 2 with the mode competitive-5on5; under **Game servers** there are **Demo-CS2 Server 1**, **Demo-CS2 Server 2** and **Demo-CS2 Server 3 (Reserve)** (switched off). Rocket League and the time trial run as tournaments without automatic servers and are not in the game catalogue.
- On **Demo-LAN Live** there are three sessions under **Game sessions**, tied to real matches: one is live on **Demo-CS2 Server 1**, one waits for its match tomorrow, one has failed and **Needs the desk**. Try **Retry** and **Attach manual server** there.
- The demo brand deliberately has no Spawnpoint or TMT2 connection, so nothing tries to lease real servers. That is why on the test instance the running session is flagged as without a sign of life after about ten minutes (it stays live) and the waiting one fails as soon as its time comes. You see the **GameOps connections** page only as an operator admin.

## Further reading

- [Competition (competition)](competition.md): disciplines, schedule, results
- [Community (community)](community.md): the match chat
- [`docs/operations.md`](../../../operations.md): connecting Spawnpoint and TMT2, for operations
- For developers: [`app-modules/game-ops/SPEC.md`](../../../../app-modules/game-ops/SPEC.md)
- Why it is like this: [ADR-0012](../../../decisions/0012-gameops-orchestration.md) (GameOps orchestration)
