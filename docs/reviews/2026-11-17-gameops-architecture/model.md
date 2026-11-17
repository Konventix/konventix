# GameOps review: domain model and extension points (lens MODEL)

Part of the [GameOps architecture review](README.md). Tree: tag `v0.44.2`. Read only; nothing was run except grep/sed/git log, plus a read of issues #772/#773.
Path shorthands: `GO/` = `app-modules/game-ops/src/`, `GOjs/` = `app-modules/game-ops/resources/js/`, `GOdb/` = `app-modules/game-ops/database/migrations/`, `CMP/` = `app-modules/competition/`.
Unless marked **suspected**, every finding below was checked by reading the cited lines.

---

## 1. As built

### What a `Game` defines today (all of it)

| Field                                           | Where                                                                                                                                                                                                                         | Kind                                  |
| ----------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------- |
| name, slug, icon, `is_active`, `client_version` | `game_ops_games` (`GOdb/2026_10_05_100000_…:20-29`, `GO/Models/Game.php`)                                                                                                                                                     | data                                  |
| `engine`                                        | same table, `string(16)`, cast to `GameEngine` (`GO/Models/Game.php:58`)                                                                                                                                                      | enum: `cs2`, `manual`                 |
| modes                                           | own table `game_ops_game_modes` (`GOdb/2026_10_05_100000_…:32-46`): `key` (unique per game, never changes once saved), `name`, `team_size` (a suggestion), `spawnpoint_template`, `ttl_seconds`, `lead_minutes`, `sort_order` | data (a table, not JSON, not an enum) |

That is everything. The **map pool** and the **best-of** are not on the game or the mode. They are on Competition's discipline and stage, on purpose (D-GOP-08, `GO/../SPEC.md` "Does not own"). Competition keeps a JSON copy of the modes in `competition_game_catalogue.modes`, built from `GameCatalogued` by `CMP/src/Listeners/ProjectGameCatalogue.php:27-41`.

### What the engine decides (two things only)

1. **Session or no session.** `GameEngine::controlsServers()` returns `$this !== self::Manual` (`GO/Enums/GameEngine.php:26-29`). `UpsertMatchSession` creates no session when it is false (`GO/Actions/UpsertMatchSession.php:79`).
2. **The handler class.** A map in the service provider: `GameEngine::Cs2->value => Tmt2MatchHandler::class` (`GO/Providers/GameOpsServiceProvider.php:241-243`). `MatchHandlerResolver::for()` reads that map and returns null for `manual` (`GO/Matches/MatchHandlerResolver.php:37-48`).

The engine does not decide anything else (see the table in section 3).

### What is decided elsewhere, and how

```
 Game ──< GameMode(key, team_size, spawnpoint_template, ttl, lead)        StaticServer(kind: cs2|minecraft_java,
  │ engine: cs2|manual                                                       is_fun_server, game_id?)  <- no link to engine
  ├─ controlsServers(): bool ─────────► UpsertMatchSession: session yes/no
  └─ {cs2 => Tmt2MatchHandler} ───────► MatchHandlerResolver ──► handler->configure($connection, …)
                                                                    ▲ the connection is always BrandConnections::tmt2()
                                                                    │ (ConfigureMatch, Reconcile, AbortHandlerMatch, TMT2 say)
 MatchSession(best_of, map_pool, sides[2])  ◄── SessionSnapshot: "exactly 2 sides", "pool >= best-of"  (TMT2 rules, in generic code)
   └──< Deployment(provider: spawnpoint|manual, static_server_id?, host, port, tv_port)   <- no kind, no rcon_port
          spawnpoint ─► ServerProviderResolver(by connection kind) ◄── always BrandConnections::spawnpoint()
          manual     ─► if ($deployment->provider === Manual) branches in 5 files (parallel hierarchy)
```

| Concern                                                | Decided by                                                                                                                                                                                                                                                                           | Form                                             |
| ------------------------------------------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ | ------------------------------------------------ |
| Which server provider                                  | nobody per game: always Spawnpoint (`GO/Actions/AcquireServer.php:77`, `GO/Actions/RecordAllocationFailed.php:81`), the desk can attach a hand-run server (`GO/Actions/AttachManualServer.php:89`)                                                                                   | hard-coded                                       |
| Provider driver                                        | `ServerProviderResolver` keyed on `ConnectionKind`, map `{spawnpoint => SpawnpointDriver}` (`GO/Providers/GameOpsServiceProvider.php:237-239`); each caller passes `BrandConnections::spawnpoint()`                                                                                  | resolver with one entry; the input is hard-coded |
| Handler connection                                     | `BrandConnections::tmt2()` in `GO/Jobs/ConfigureMatch.php:139`, `GO/Console/ReconcileCommand.php:106`, `GO/Jobs/AbortHandlerMatch.php:52`, `GO/Matches/Tmt2/Tmt2MatchHandler.php:333`                                                                                                | hard-coded                                       |
| Handler preconditions (two sides, pool >= best-of)     | `GO/Sessions/SessionSnapshot.php:68-118`, used in `UpsertMatchSession.php:96` and `ConfigureMatch.php:147-160`                                                                                                                                                                       | hard-coded TMT2 rules in generic code            |
| Player identity (Steam)                                | `'steam'` in `ConfigureMatch.php:251`, `GO/Actions/RecordHandlerReport.php:174`, `GO/Listeners/ProjectPlayerAccount.php:46`, `GO/Models/PlayerGameAccount.php:50`; `MatchSide::$steamIds`                                                                                            | string literal                                   |
| Handler webhook                                        | route `tmt2/{session}` (`app-modules/game-ops/routes/api/game-ops.php:29`), URL `…/webhooks/tmt2/` (`GO/Sessions/HandlerWebhookUrl.php:21`), controller checks TMT2's `matchPassthrough` before it asks the handler (`GO/Http/Controllers/Webhooks/Tmt2WebhookController.php:70-74`) | hard-coded                                       |
| Server kind (CS2 / Minecraft)                          | `ServerKind` on catalogue servers only (`GO/Enums/ServerKind.php`); `if kind === …` in about 20 PHP files and 5 Vue files; deployments are assumed to be CS2                                                                                                                         | enum + scattered switches                        |
| Status protocol                                        | `GO/Status/ProbeRound.php:92-93` (exhaustive `match` on kind); deployments always probed as CS2 (`GO/Servers/ServerTargets.php:97`)                                                                                                                                                  | enum `match` (the right shape) + hard-coded      |
| Join links                                             | `GO/Servers/JoinLinks.php:33` (by kind); deployments always get Steam (`GO/Servers/EventServersPage.php:107`); Competition builds `steam://` for every match server (`CMP/src/Data/MatchConnectData.php:44`)                                                                         | switch + hard-coded                              |
| "Needs a map pool" / "reports results from the server" | Competition: `engine !== 'manual'` in Vue (`CMP/resources/js/components/admin/DisciplineIdentityCard.vue:28-33`); map pool required for every mode (`CMP/src/Actions/Concerns/GuardsDisciplineGame.php:65-69`, #773)                                                                 | string compare across the module boundary        |

### What is done well (keep it)

- Modes are a real table with a key that never changes (`GO/Actions/SaveGame.php:227` keeps the stored key), and the save refuses to drop a mode a session still uses (`SaveGame.php:208`).
- One place turns a game into its contract event (`GO/Catalogue/CatalogueAnnouncement.php`), used by the save, the retirement and the backfill.
- The handler is chosen from a typed engine rather than from a metadata guess, which was the LanCore defect (`GO/Enums/GameEngine.php:7-11`). `manual` returns null on purpose, never TMT2 as a fallback (`MatchHandlerResolver.php:34-41`).
- Errors and credentials are typed (`ServerCredentials`, `Provider*`/`Handler*` exceptions), and fakes exist for both contracts.
- `ProbeRound` uses an exhaustive `match` over `ServerKind`. That is the shape the other kind switches should take.

---

## 2. Findings

### MODEL-01 — "The engine picks the handler" is true only for the class; the handler's wiring is hard-coded to TMT2 and Steam in generic code

- **Severity:** high · **Category:** misleading generality / missing abstraction
- **Evidence (verified):**
    - The map holds one entry: `GameEngine::Cs2->value => Tmt2MatchHandler::class` (`GO/Providers/GameOpsServiceProvider.php:241-243`).
    - Every caller then hard-codes TMT2's connection. `ConfigureMatch.php:139`: `$tmt2 = BrandConnections::tmt2($session->brand_id);` with "No TMT2 connection is configured" (`:142`). The same in `ReconcileCommand.php:106` and `AbortHandlerMatch.php:52`. The driver also fetches it for itself in `say()` (`Tmt2MatchHandler.php:333`).
    - The webhook is TMT2's alone: route `tmt2/{session}` (`routes/api/game-ops.php:29`); `HandlerWebhookUrl::for(GameOpsConnection $tmt2, …)` builds `'/api/game-ops/webhooks/tmt2/'` (`GO/Sessions/HandlerWebhookUrl.php:17-21`); `Tmt2WebhookController.php:70` checks `$payload['matchPassthrough']` before it calls `forSession()` (`:74`).
    - The roster's accounts are Steam: `->where('provider', 'steam')` (`ConfigureMatch.php:251`), "players have no linked Steam account" (`:284`), `MatchSide::$steamIds` (`GO/Matches/MatchSide.php:15-20`).
    - The connection test bypasses the resolver: `app(Tmt2MatchHandler::class)->probe($connection)` (`GO/Actions/TestConnection.php:109`). `probe()` is not on the interface (`Tmt2MatchHandler.php:397`).
- **Impact:** A new engine is "a new enum case and a new driver" in the spec (design §4.1) and in the docblock of `GameEngine.php:9-11`. In practice it is about 25 files (section 2b). There is no place where a handler can say which connection, which account provider, which webhook route or which preconditions it needs. So a second handler means rewriting `ConfigureMatch` and the webhook path, not plugging in.
- **Recommendation (after SX31):** Let the handler own its wiring. Add to `MatchHandler`, or to a small `EngineDefinition` the engine returns: `connectionKind()`, `accountProvider(): ?string`, `problemsWith(SessionSnapshot): ?string` (see MODEL-07), `probe(connection)`. Let `say()` take the connection like the other methods do. Replace `webhooks/tmt2/{session}` with `webhooks/handler/{session}`, where the session's handler authenticates and parses (the route name can stay as an alias for TMT2's stored URLs). `ConfigureMatch` then asks the handler instead of `BrandConnections::tmt2()`.

### MODEL-02 — The server provider is not a property of the game; `ServerProviderResolver` is decoration, and "manual" deployments are a parallel hierarchy

- **Severity:** high (cost of the next provider) · **Category:** dead generality / anti-pattern (parallel hierarchy)
- **Evidence (verified):**
    - The resolver dispatches on `$connection->kind->value` (`GO/Servers/ServerProviderResolver.php:38`). Every caller hands it the Spawnpoint row: `RequestLease.php:76`, `ConfigureMatch.php:308`, `ReleaseLease.php:64`, `HandleLeaseChanged.php:74`, `ReconcileCommand.php:140,159`, `ResyncCommand.php:67`, `TemplateCatalog.php:48`.
    - Which provider a deployment uses is decided by literals: `'provider' => DeploymentProvider::Spawnpoint` (`AcquireServer.php:77`, `RecordAllocationFailed.php:81`) and `DeploymentProvider::Manual` (`AttachManualServer.php:89`).
    - Hand-run servers are not a second `ServerProvider`. They are `if` branches: `ConfigureMatch.php:295-305` (an inline "provider" that reads `manual_secrets`), `ApplyLeasePhase.php:67`, `ReleaseDeployment.php:42`, `HandleLeaseChanged.php:58`, `ServerTimeLimit.php:31`. Catalogue versus typed is only `static_server_id`, which the gauge rebuilds in SQL (`GO/Metrics/GameOpsGauges.php:115`).
    - `ConnectionKind` puts provider kinds and handler kinds in one enum (`GO/Enums/ConnectionKind.php:12-13`), so a `tmt2` row is a well-typed argument to `ServerProviderResolver::for()` and fails only at runtime.
    - This follows the design: D-GOP-05 says "Spawnpoint is the server provider, plus a desk action that attaches a hand-run server" (design §3). So it is not a defect against the docs. The generality the resolver suggests is misleading, though.
- **Impact:** None of these is possible without editing the provisioning pipeline: a Minecraft server leased elsewhere, a "catalogue first, Spawnpoint as overflow" policy, or a game whose matches always run on the LAN's own catalogue servers. A brand without a Spawnpoint connection gets every session failed at lead time, by design: `RequestLease.php:78-80` records "No Spawnpoint connection is configured for this brand." and `RecordAllocationFailed` fails the session. Catalogue servers are only reached through that failure.
- **Recommendation (after SX31):** Pick one of two, and say which in an ADR amendment:
    - (a) **Be honest.** Drop the resolver and call `SpawnpointDriver` directly. Today it hides nothing.
    - (b) **Make provisioning a mode setting.** For example `provisioning: spawnpoint | catalogue | none` on `game_ops_game_modes`. Add a `CatalogueServerProvider implements ServerProvider`: `acquire` claims a free enabled catalogue server under the lock that already exists in `StaticServerUsage`, `credentials` returns its secrets, `release` frees it. Then `ConfigureMatch::server()` and the five `Manual` branches go away.

    Either way, split `ConnectionKind` into provider and handler kinds.

### MODEL-03 — `controlsServers()` is one boolean that bundles two capabilities. Only two of the four combinations exist, and #773 is about to reuse it as a third meaning

- **Severity:** high (blocks case (c) and Valorant-like games) · **Category:** anti-pattern (a boolean growing into a matrix)
- **Evidence (verified):**
    - `controlsServers()` means "session or nothing" (`GameEngine.php:22-29`, `UpsertMatchSession.php:79`). A true session needs a handler match id to go live: `MarkSessionLive::handle(…, string $handlerMatchId, …)` (`GO/Actions/MarkSessionLive.php:39,54`). Liveness comes only from handler probes and signs (`ReconcileCommand.php:104-125`). A session with a server and no handler is failed on purpose (`ConfigureMatch.php:130-136`).
    - A handler always needs a leased server: `MatchHandler::configure(…, ServerEndpoint $server, ServerCredentials $credentials, …)` (`GO/Matches/MatchHandler.php:21`), and `AcquireServer` always leases (`:77`).
    - Competition cannot call the method. It receives a string (`GO/Events/GameCatalogued.php:26`) and decodes it: `?.engine !== 'manual'` (`DisciplineIdentityCard.vue:31-32`). #773 (0.45.0) asks for a third meaning: "map pool only where the engine controls servers". That will be another string compare in `GuardsDisciplineGame.php` and `DisciplineGameFields.vue`.
    - The operator already uses `manual` for games that are not video games: #773 quotes a mode "Tischtennis 1v1".
- **Impact:** The supported cells are (no lease, no handler) through `manual`, and (Spawnpoint or a hand-run server, TMT2) through `cs2`. These are not supported:
    - (c) a leased server with results entered by hand, e.g. a Spawnpoint Minecraft or aim server per match;
    - a handler without a leased server (Valorant has no self-hosted servers; **suspected** external fact);
    - "no servers, but the mode needs a map list".

    Each new "does this engine …?" question becomes another `!== 'manual'` on both sides of the boundary.

- **Recommendation:**
    - **For #773 (0.45.0):** do not add a third string compare. Have `GameCatalogued` carry explicit capability flags, e.g. `usesMapPool` and `reportsResults` (computed by the engine), and have Competition project them. The contract reviewer owns the event shape.
    - **After SX31:** replace the boolean with an engine definition that holds `provisioning` (none / lease / catalogue), `handler` (nullable class), and `requires` (map pool, two sides, account provider). Add a "no handler" path to the session: Ready leads to Live without `handler_match_id`, with liveness from the status probe that already exists (`GO/Status/*`), and the end coming from Competition's `MatchFinished`.

### MODEL-04 — Two unrelated "which game is this" taxonomies: `GameEngine` on the game and `ServerKind` on the server

- **Severity:** medium · **Category:** anti-pattern (parallel hierarchy) / correctness risk (latent)
- **Evidence (verified):**
    - `GameEngine { Cs2='cs2'; Manual='manual' }` (`GameEngine.php:19-20`) against `ServerKind { Cs2='cs2'; MinecraftJava='minecraft_java' }` (`ServerKind.php:15-16`). Minecraft is `manual` in one enum and `minecraft_java` in the other.
    - `StaticServer.game_id` is optional and only checked for brand (`SaveStaticServer.php:375-388`). A `minecraft_java` server may point at a `cs2` game, and nothing compares kind with engine.
    - Deployments (match servers) have no kind and are taken to be CS2: `new ProbeTarget(ServerKind::Cs2, …)` (`ServerTargets.php:97`), `tvUrl: JoinLinks::steam(…)` (`EventServersPage.php:107`), `'steam://connect/'.$server->connect_host` (`CMP/src/Data/MatchConnectData.php:44`).
    - Desk servers must be CS2 whatever the session's game: `->where('game_ops_static_servers.kind', ServerKind::Cs2->value)` (`GO/Queries/StaticServerOptionsQuery.php:43`) and `$server->kind !== ServerKind::Cs2` (`AttachManualServer.php:155`).
- **Impact:** A Minecraft engine would be a third value for the same title. A non-CS2 leased server would be probed with A2S and shown a Steam link. The kind a session needs cannot be derived from its game.
- **Recommendation (after SX31):** One "platform" vocabulary. Either the engine names its server kind (`engine->serverKind()`), or `ServerKind` becomes the enum the game also references. Give `Deployment` a kind, copied from the mode or template at acquire time. The desk query becomes `kind = $session->game->serverKind()` instead of `Cs2`. Validate `kind` against `game_id` on save.

### MODEL-05 — `ServerKind` is an enum that should be a strategy; its only capability method is dead

- **Severity:** medium · **Category:** anti-pattern (enum switches instead of a strategy)
- **Evidence (verified):**
    - `hasTvAndPassword()` (`ServerKind.php:23-26`) has no callers in the repo (grep). Every site recomputes `$minecraft = $server->kind === ServerKind::MinecraftJava`, for example `SaveStaticServer.php:105`, `ReplyInServerChat.php:50`, `ServerChatServerData.php:45`, `JoinLinks.php:33`, `RotateServerChatToken.php:54,58`, `ClientVersion.php:71`, `MinecraftRcon.php:28`, `Cs2Rcon.php:90`, `SayInCs2.php:37`, `MinecraftChatWebhookController.php:51`, `Cs2LogWebhookController.php:58`, `RecordServerChatLines.php:110`.
    - The relay dispatch is a ternary: `$server->kind === ServerKind::Cs2 ? SayInCs2::class : SayInMinecraft::class` (`GO/Jobs/RelayServerChatLine.php:76`).
    - The Vue side has the same switches: `GOjs/components/admin/StaticServerDialog.vue:122,193,197,200`, `serverColumns.ts:66`, `pages/admin/game-ops/servers/Index.vue:147`, `servers/Chat.vue:86`, `pages/game-ops/EventServers.vue:147`.
- **Impact:** A third kind (a Trackmania server, Minecraft Bedrock, a second Minecraft flavour) touches about 20 PHP and 5 Vue files. Each ternary like `RelayServerChatLine:76` silently sends the new kind down the Minecraft path.
- **Recommendation (after SX31):** Introduce a `ServerKindProfile` resolved from the enum through an exhaustive `match`, like `ProbeRound`. It covers default and RCON ports, the TV port and password, the join link builder, the probe session, the outgoing chat formatter (`say` or `tellraw`), the incoming chat transport, and whether the kind can host a match. Send the capability booleans to Vue in the Data objects rather than the raw kind.

### MODEL-06 — `is_fun_server` is a role disguised as a flag; with `kind` it forms a hidden matrix. "Minecraft" became the generic name for catalogue chat

- **Severity:** low–medium · **Category:** anti-pattern (booleans growing into a matrix) / misleading naming
- **Evidence (verified):**
    - The roles are encoded as combinations. Match-eligible means `kind = cs2 AND NOT is_fun_server` (`StaticServerOptionsQuery.php:43-44`, `AttachManualServer.php:155-156`). Free play with log chat means `cs2 AND fun` (`Cs2LogWebhookController.php:58`, `RotateServerChatToken.php:54`). Free play with plugin chat means `minecraft_java` (`RelayCompetitionRoomMessageToMinecraft.php:65-69`). `SaveStaticServer.php:114-119` refuses `fun` for anything but CS2.
    - The names say Minecraft but cover CS2 as well: `RelayCompetitionRoomMessageToMinecraft` also sends to CS2 fun servers (`:78-79`, `MinecraftChatText::say` for CS2), `MinecraftRelayBudget` is used for CS2 replies (`ReplyInServerChat.php`), and the table `game_ops_minecraft_chat_lines` holds CS2 lines (SPEC "historical name").
- **Impact:** These cannot be expressed without another flag: a Minecraft server used for matches, a CS2 server that is both a match server and has free-play chat, or a third kind with free-play chat.
- **Recommendation (after SX31):** Add a `usage` enum (`match_pool | free_play`). Derive the chat transport from the kind profile (MODEL-05). Rename the "Minecraft" chat classes to "ServerChat…" once the wiring has settled.

### MODEL-07 — TMT2's preconditions live in generic session code

- **Severity:** medium · **Category:** boundary leak (CS2/TMT2 concepts in generic places)
- **Evidence (verified):**
    - `SessionSnapshot::mapPoolProblemFor()` checks "The discipline has no map pool." and "fewer than best of %d needs" (`GO/Sessions/SessionSnapshot.php:84-95`). `sidesProblemFor()` checks "A match needs exactly two sides" (`:113-118`).
    - Both are enforced at announce time (`UpsertMatchSession.php:96`, `:120-122` fails the session) and again in `ConfigureMatch.php:147-160`.
    - The same rules exist inside the driver: `count($spec->sides) !== 2` (`Tmt2MatchHandler.php:88-89`) and `ElectionSteps::for()` refuses `$poolSize < $bestOf` (`GO/Matches/Tmt2/ElectionSteps.php`).
    - The early check is deliberate and useful: "Checked at announce time so the desk sees it hours ahead" (`SessionSnapshot.php:68-70`).
- **Impact:** An engine with free-for-all matches (Trackmania rounds, Minecraft events with more than two teams) or without maps has every session failed at announce time with a TMT2 message.
- **Recommendation (after SX31):** Keep the early check, but ask the handler: `MatchHandler::problemsWith(int $bestOf, array $mapPool, int $sides): ?string`, called from `UpsertMatchSession` and `ConfigureMatch`. The TMT2 implementation wraps today's two methods.

### MODEL-08 — Steam is baked into the "normalised" handler contract

- **Severity:** medium · **Category:** boundary leak
- **Evidence (verified):**
    - `HandlerReport::$chat` has the shape `{steam_id64, player_name, message, team_chat}` (`GO/Matches/HandlerReport.php:20`).
    - `ChatLineFilter` treats `steam_id64 === ''` as "console" (`GO/Chat/ChatLineFilter.php:34`). `RecordHandlerReport` resolves the author with `->where('provider', 'steam')` (`GO/Actions/RecordHandlerReport.php:173-176`).
    - `MatchSide::$steamIds` (`MatchSide.php:15-20`). `ProjectPlayerAccount::PROVIDERS = ['steam']` (`GO/Listeners/ProjectPlayerAccount.php:46`), `PlayerGameAccount::linkedUserIds(…, string $provider = 'steam')` (`GO/Models/PlayerGameAccount.php:50`).
    - The failure reason has a generic name, `MissingGameAccounts`, but the message is Steam's (`ConfigureMatch.php:284`).
    - The scores are CS2's shape: "Scores are maps won per entrant ULID" (`HandlerReport.php:10`).
- **Impact:** Minecraft (UUID or name), Trackmania (Ubisoft account) and Riot ids need changes to Identity, the projection, `MatchSide`, `HandlerReport`, the filter and the author lookup. A points- or time-based result does not fit "maps won".
- **Recommendation (after SX31):** Use `MatchSide::$accountIds` together with `handler->accountProvider()`. Chat author becomes `{accountId, isConsole, isTeam}`. Keep the `maps` structure, and add an optional generic `points` per entrant only when the first non-map engine arrives.

### MODEL-09 — `ServerEndpoint` has no RCON port; deployments cannot carry one

- **Severity:** medium (blocks a Minecraft handler) · **Category:** missing abstraction
- **Evidence (verified):**
    - `ServerEndpoint(host, port, ?tvPort)` is documented as "the game/RCON port and the optional CSTV port" (`GO/Servers/ServerEndpoint.php:8-17`).
    - `game_ops_deployments` has `host, port, tv_port` and no `rcon_port` (`GOdb/2026_10_05_130000_…:79-81`). `AttachManualServer` copies host, port and TV port only (`:182-184`).
    - Minecraft's RCON runs on its own port (`ServerKind::MINECRAFT_DEFAULT_RCON_PORT = 25575`, `ServerKind.php:20`; `SaveStaticServer.php:108`, "A Minecraft server's RCON runs on its own port").
- **Impact:** A Minecraft or other non-Source match handler cannot reach RCON on a session's server, whether leased or attached from the catalogue.
- **Recommendation (after SX31, together with MODEL-04):** Add `rconPort` (nullable, defaults to `port`) to `ServerEndpoint` and to `Deployment`, and copy it in `AttachManualServer` and in the lease parsing.

### MODEL-10 — The handler is not pinned on the session; engine changes are guarded one way only and not audited

- **Severity:** medium · **Category:** correctness risk / ops risk
- **Evidence (verified):**
    - The handler is resolved from the game's current engine on every call: `Game::withoutBrandScope()->findOrFail($session->game_id)` then `$this->for($game->engine)` (`MatchHandlerResolver.php:58-63`). The session has no engine or handler column (`GOdb/2026_10_05_130000_…:38-68`).
    - `SaveGame::guardEngine()` returns early when `$engine->controlsServers()` (`GO/Actions/SaveGame.php:129-131`). So switching **`manual` to `cs2`** is allowed at any time, and so is switching from `cs2` to any future controlling engine while sessions are live. Only `cs2` to `manual` is guarded.
    - The audit entry for an update records name, slug and client version, but not the engine (`SaveGame.php:98-103`).
    - Once a session is terminal and the game has moved to `manual`, a queued `AbortHandlerMatch` gets a null handler and returns without a word (`AbortHandlerMatch.php:52-58`).
- **Impact:**
    - Switching a Minecraft or table-tennis game from `manual` to `cs2` turns every later `MatchScheduled` of it into a Spawnpoint CS2 lease and a TMT2 match. Competition requires a map pool for every mode today (`GuardsDisciplineGame.php:65-69`), so the pool check passes. The players have no Steam link, so the session fails `missing_game_accounts` while holding a real server.
    - With two controlling engines, a TMT2 webhook could be parsed by the wrong driver.
    - Nobody can tell from the audit who changed an engine.
- **Recommendation:**
    - **Before SX31 (ops rule only):** do not change the engine of a game that has disciplines in use.
    - **After SX31:** store the engine (or handler key) on the session at creation and resolve from that. Refuse any engine change while non-terminal sessions exist, in both directions. Add `engine` and `engine_before` to the audit payload.

### MODEL-11 — The mode's provisioning fields are named after Spawnpoint and required for every engine

- **Severity:** low–medium · **Category:** stringly-typed / misleading data
- **Evidence (verified):**
    - The column is `spawnpoint_template` `string(63)`, not nullable (`GOdb/2026_10_05_100000_…:38`). `GameModeInput` marks `spawnpointTemplate`, `ttlSeconds` and `leadMinutes` all `#[Required]` (`GO/Data/GameModeInput.php:36-41`), whatever the engine.
    - The mode editor always prefills `spawnpointTemplate: 'cs2-competitive'` (`GOjs/components/admin/ModeEditor.vue:39`) and shows "Spawnpoint template" (`:105`). It does not know the game's engine (`GOjs/pages/admin/game-ops/games/Edit.vue:210-214`).
    - So a `manual` "Tischtennis 1v1" or Minecraft Varo mode stores a CS2 template, and `create_game` over the token API or MCP must invent one.
    - Spawnpoint's own `game` field is read (`GO/Servers/Spawnpoint/SpawnpointDriver.php:158`, `TemplateInfo::$game` `:15`) but dropped from `TemplateOptionData` (`GO/Data/TemplateOptionData.php:19-26`). A CS2 mode can pick a Minecraft template without any check.
- **Impact:** The data does not describe the game, which is confusing for agents and the API. It also makes MODEL-10's flip worse, because the CS2 template is already there.
- **Recommendation:** Make template, TTL and lead nullable, and require them only when the engine leases servers. Hide them in `ModeEditor` for engines that do not, and filter the template picker by `template.game`. If MODEL-02(b) happens, rename the column to `server_template`. The nullable/hide part is small and could ride along with #773.

### MODEL-12 — The `MatchHandler` interface leaks TMT2 and is inconsistent

- **Severity:** low · **Category:** dead generality (an interface whose single implementation leaks its specifics)
- **Evidence (verified):**
    - `configure`, `state` and `abort` take the caller's `GameOpsConnection`. `say(MatchSession $session, …)` takes none and looks up TMT2 itself (`MatchHandler.php:21-46`, `Tmt2MatchHandler.php:325-333`).
    - `parseWebhook()` documents "TMT2 reports per-side numbers as team A and team B only" (`MatchHandler.php:31-36`).
    - `probe()` exists only on the TMT2 class (`Tmt2MatchHandler.php:397`). `TestConnection` uses an exhaustive `match ($connection->kind)` with a TMT2 branch (`TestConnection.php:60-68`).
- **Impact:** Every new handler has to copy TMT2's peculiarities, or the callers have to learn which handler wants what.
- **Recommendation:** Covered by MODEL-01. One connection convention (the handler resolves its own connection from the brand, or every method takes it), `probe()` on the interface, and the docs written in neutral terms.

### MODEL-13 — Fallbacks and test seams that hide a missing driver

- **Severity:** low · **Category:** fallbacks that hide errors
- **Evidence (verified):**
    - `MatchHandlerResolver::using()` answers its fake for every controlling engine (`MatchHandlerResolver.php:28-31,43-45`). `ContractsTest.php:121-134` checks only `Cs2`, so no test asserts that the production map covers every `GameEngine` case that controls servers.
    - A case without a driver throws `HandlerRejected` at `ConfigureMatch.php:128`, before the `try`. The job then retries three times while holding the lease, and `failed()` replaces the message with "Configuring the match failed (HandlerRejected)." (`ConfigureMatch.php:225-237`).
    - Vue: `providerLabel()` returns `'Spawnpoint'` for anything that is not `'manual'` (`GOjs/lib/labels.ts:73`). The engine label prints the raw value for every engine except `manual` (`games/Edit.vue:169-171`, `GameCreateDialog.vue:121-123`). Competition's `reportsFromServer` is true for a game it cannot find (`DisciplineIdentityCard.vue:30-32`).
- **Impact:** A half-wired engine reaches production and costs a server before it fails. New providers or engines are mislabelled in the console.
- **Recommendation (after SX31):** Add an architecture test that every case with `controlsServers()` has an entry in the bound resolver's map. Better still, move the map into an exhaustive `match` on the enum, which PHPStan checks. Send labels from the server (`GameEngine::label()`).

### MODEL-14 — "manual" means three different things

- **Severity:** low · **Category:** misleading naming
- **Evidence (verified):**
    - `GameEngine::Manual` means "no server control" (`GameEngine.php:13-16`).
    - `DeploymentProvider::Manual` means "a hand-run server the desk attached", typed or from the catalogue (`GO/Enums/DeploymentProvider.php:9-14`).
    - The UI shows "Manual server" (`labels.ts:73`), and the gauge invents a fourth provisioner, `'static'`, beside `'manual'` (`GameOpsGauges.php:40,115`).
- **Impact:** A "manual engine" game has no servers, while a "manual" deployment is a server. Operators and agents reading the API, MCP or metrics will mix them up.
- **Recommendation (after SX31):** Rename the engine's label and case to "none" or "unmanaged" (the stored value can stay). Split `DeploymentProvider` into `spawnpoint | catalogue | typed`, which also removes the `static_server_id` inference.

---

## 2b. What it takes, file by file

### (a) A second game with server control and its own match handler (e.g. a Trackmania controller)

Expected by the docs: "a new enum case and a new driver" (design §4.1). Actual:

1. `GO/Enums/GameEngine.php`: a new case. Regenerate the TS types (`resources/js/types/generated/game-ops.d.ts`) and the OpenAPI.
2. `GO/Providers/GameOpsServiceProvider.php:241-243`: a map entry.
3. A new driver under `GO/Matches/<X>/` implementing all five methods, plus a fake if the TMT2 fake does not fit.
4. Connection: a new `ConnectionKind` case with `secretKeys()`/`writeOnlyKeys()` (`ConnectionKind.php`); `BrandConnections` (a new accessor); `TestConnection.php:60-68` (exhaustive `match`); `SaveConnection`, `ConnectionInput`, `ConnectionBrandData`, `ConnectionAdminController.php:48-57`; `GOjs/components/admin/ConnectionCard.vue`.
5. Replace `BrandConnections::tmt2()` in `ConfigureMatch.php:139`, `ReconcileCommand.php:106` and `AbortHandlerMatch.php:52` (MODEL-01).
6. Webhook: a route (`routes/api/game-ops.php:29`), `HandlerWebhookUrl.php:21`, and a controller copied from `Tmt2WebhookController` (the `matchPassthrough` check at `:70`).
7. Preconditions: `SessionSnapshot.php:68-118` and their callers `UpsertMatchSession.php:96` and `ConfigureMatch.php:147-160` (MODEL-07).
8. Accounts: `ConfigureMatch.php:249-285`, `MatchSide`, `HandlerReport.$chat`, `ChatLineFilter.php:34`, `RecordHandlerReport.php:173-176`, `ProjectPlayerAccount.php:46`, and Identity's social providers (`'steam' | 'discord'` only) (MODEL-08).
9. Servers: a `ServerKind` case with its probe (`ProbeRound.php:92-93`); desk eligibility (`StaticServerOptionsQuery.php:43`, `AttachManualServer.php:155`); deployment probes and links (`ServerTargets.php:97`, `EventServersPage.php:107`); Competition's `MatchConnectData.php:44` (MODEL-04/05).
10. `SaveGame::guardEngine` (`:129-131`): block switching between controlling engines (MODEL-10).
11. Console labels: `games/Edit.vue:169`, `GameCreateDialog.vue:121`; the desk pages hard-code "TMT2" and "Steam" (`GOjs/pages/admin/game-ops/sessions/Show.vue:114,190,214,234`, `Index.vue:160`).
12. Competition: `DisciplineIdentityCard.vue:31`, `GuardsDisciplineGame.php:65-69`, `DisciplineGameFields.vue:139`.

That is about 25–30 files in two modules. Only items 1–3 are the advertised extension point.

### (b) Minecraft as a real engine, with sessions, a plugin or log agent, and chat

Today Minecraft is a registered catalogue server (`ServerKind::MinecraftJava`), with chat through our plugin (D-GOP-21, decided 2026-11-09: a plugin, not a log agent), RCON `tellraw` back into the game, and SLP status. Its competitions use engine `manual`. To make it an engine:

- Everything in (a). Plus `GameEngine::Minecraft` overlaps `ServerKind::MinecraftJava`, so settle MODEL-04 first.
- RCON port on `ServerEndpoint` and `Deployment`, and the copy in `AttachManualServer` (MODEL-09).
- A handler whose `configure` sets up teams or the whitelist over RCON or the plugin; `parseWebhook` reads the plugin's match events; `say` uses `tellraw` (today `SayInMinecraft` works on a `StaticServer`, not on a session: `GO/Actions/SayInMinecraft.php`).
- Two chat pipelines to reconcile:
    - catalogue chat: `webhooks/minecraft/{server}` → `ServerChatLine` → `MinecraftChatReceived` → competition room;
    - match chat: handler report `ChatLine` → `GameChatReceived` → match room.

    A Minecraft session would need both, or one of them chosen deliberately.

- Account provider: there is no Minecraft or Microsoft identity in Identity, and `PROVIDERS = ['steam']`.
- Preconditions: Varo-like events have more than two teams and no map pool (MODEL-07). Results are not "maps won" (MODEL-08).
- Desk: the picker only offers CS2 servers (`StaticServerOptionsQuery.php:43`). Fun-server and usage rules (MODEL-06).
- Provisioning: most likely catalogue servers, not Spawnpoint, which needs MODEL-02(b). Otherwise every session fails provisioning first.

### (c) A game with server leasing but no match handler

This is not expressible today (MODEL-03). It would need:

- the engine definition split into provisioning and handler (`GameEngine.php`, `UpsertMatchSession.php:79`, `MatchHandlerResolver.php:39`);
- a no-handler path in `ConfigureMatch` (`:128-136` fails today) that goes straight to `MarkSessionLive` with a nullable `handler_match_id` (`MarkSessionLive.php:39,54`);
- the webhook token issue skipped;
- liveness in `ReconcileCommand.php:104-125` taken from the status probe instead of the handler, otherwise every such session is flagged unhealthy after `unhealthy_after_minutes`;
- the end of the session from Competition's `MatchFinished` only (`EndSessionOnMatchFinished`);
- the precondition and Steam checks skipped (`UpsertMatchSession.php:96`, `ConfigureMatch.php:147-160,249-285`);
- `ServerTargets.php:97` and `EventServersPage.php:107` reading the deployment's kind;
- Competition's "results from server" and map pool deciding from capabilities rather than `!== 'manual'`.

---

## 3. Where the operator's mental model holds

Operator: "a **Game** defines which **game modes**, **engine**, **game server handler/leaser** and **match handler/leaser** it offers."

| The operator expects the Game to define                               | As built                                                                                                                           | Holds?                                                                                                                                                          |
| --------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Game modes                                                            | `game_ops_game_modes`, a table per game, keys immutable; Competition stores the key                                                | **Yes**                                                                                                                                                         |
| Engine                                                                | `GameEngine` enum (`cs2`, `manual`) on the game                                                                                    | **Partly.** It is a label with two consequences (session yes/no, handler class), not a definition of the game's behaviour                                       |
| Match handler                                                         | the engine maps to a handler class in the service provider                                                                         | **Partly.** The class, yes. Its connection, webhook route, account provider and preconditions are hard-wired to TMT2 and Steam in generic code (MODEL-01/07/08) |
| Game server handler / leaser                                          | not on the game. Spawnpoint for everyone (D-GOP-05), the desk attaches hand-run servers; the mode only names a Spawnpoint template | **No** (deliberate per D-GOP-05, but the resolver suggests otherwise, MODEL-02)                                                                                 |
| "No server, no handler"                                               | `manual` engine (D-GOP-28)                                                                                                         | **Yes**, as a boolean special case (MODEL-03)                                                                                                                   |
| "Server but no handler" / "handler but no server"                     | impossible                                                                                                                         | **No** (MODEL-03)                                                                                                                                               |
| Server type (CS2, Minecraft), join link, status probe, chat transport | `ServerKind` on catalogue servers, no link to the game; deployments assumed CS2                                                    | **No** (MODEL-04/05/06)                                                                                                                                         |
| Map pool, best-of                                                     | Competition's discipline and stage                                                                                                 | **No, deliberately** (D-GOP-08). But "needs a map pool" is not stated anywhere (#773, MODEL-03)                                                                 |
| Player accounts (Steam)                                               | the `'steam'` literal; the discipline's `requires_linked_provider` set by hand                                                     | **No** (MODEL-08)                                                                                                                                               |
| Result shape                                                          | "maps won per entrant"                                                                                                             | **No**, it is CS2's (MODEL-08)                                                                                                                                  |

In short, the model holds for the **catalogue** (game plus modes) and for **handler class selection**. It does not hold for **server provisioning**, **server kind** or **handler wiring**. Those are decided by literals spread over about 30 files.

---

## 4. Open questions (not settled from the code)

1. **Production catalogue:** which games and engines exist on prod, and how many `manual` modes carry the `cs2-competitive` template? #773 shows a "Tischtennis" game with mode "Tischtennis 1v1", so `manual` is already used for games that are not video games. Answering this needs a DB read, which was not done.
2. **SX31 provisioning:** does the SX31 brand have a Spawnpoint connection? If not, every CS2 session fails at `scheduled_at − lead_minutes` with "No Spawnpoint connection is configured for this brand." (`RequestLease.php:78-80`), and the desk must attach catalogue servers. That is by design, but it is noisy and the desk should know beforehand. The runtime reviewer may have the details.
3. **Is D-GOP-05 still the intent** now that catalogue servers are first-class (#760)? If yes, simplify `ServerProviderResolver` (MODEL-02a). If no, make provisioning a mode setting (MODEL-02b).
4. **What is the GameOps catalogue for?** Is it "games with servers" or "everything one can compete in"? Table tennis registered as a `manual` game suggests the second. ADR-0062 says a discipline without a game is the common case. If the second is intended, the Spawnpoint fields on modes (MODEL-11) and the engine semantics (MODEL-03) matter more.
5. **Minecraft matches:** is there a plan for match results through the `konventix/minecraft-chat` plugin (a Minecraft handler), or does Minecraft stay `manual` for good? The memory note "plugin-or-log-agent open" and D-GOP-21 (plugin, decided 2026-11-09) disagree. D-GOP-21 is the recorded decision.
6. **Games without self-hosting** (Valorant and similar): in scope or not? This decides whether `MatchHandler::configure` may stop requiring a `ServerEndpoint`.

---

## Before SX31 vs after

- **Before SX31 (2026-11-20):** nothing in this lens needs a code change. Real risks are operational only:
    - do not change the engine of a game in use (MODEL-10);
    - keep Minecraft and other hand-played games on `manual`;
    - for #773's support case, use "no mode" or a dummy map pool on `manual` disciplines (harmless while the engine stays `manual`);
    - check open question 2.
- **0.45.0 (#773):** carry capability flags in `GameCatalogued` instead of a third `!== 'manual'` (MODEL-03). Make the mode's provisioning fields optional for `manual` (MODEL-11).
- **After SX31:**
    1. an engine definition with handler wiring and preconditions (MODEL-01/07/12/13);
    2. provisioning as a mode setting or an honest single provider (MODEL-02);
    3. one platform vocabulary and a kind profile (MODEL-04/05/06/09);
    4. pin the engine on the session and audit it (MODEL-10);
    5. accounts generalised when the first non-Steam engine arrives (MODEL-08).
