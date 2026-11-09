import { dashboard, row, stat, timeseries, stateTimeline, prom, namespacePicker, textbox, thresholds } from './lib.mjs';

const J = 'job="$release", namespace="$namespace"';
const K = 'namespace="$namespace", pod=~"$release-.*"';

const healthMappings = [
    { type: 'value', options: { 0: { text: 'ok', color: 'green' }, 1: { text: 'warning', color: 'orange' }, 2: { text: 'failed', color: 'red' }, 3: { text: 'crashed', color: 'red' }, 4: { text: 'skipped', color: 'blue' } } },
];

export default dashboard({
    uid: 'konventix-platform',
    title: 'Konventix Platform',
    description: 'HTTP, queues, health, runtime and database for one release. Source: konventix-poc contrib/observability (ADR-0059).',
    tags: ['konventix', 'platform'],
    variables: [namespacePicker(), textbox('release', 'konventix', 'Helm release')],
    rows: [
        row('Right now', [
            stat('Version', [prom(`konventix_build_info{${J}}`, '{{version}}')], { textMode: 'name', description: 'The deployed image tag, from the series label.', w: 4 }),
            stat('Requests per second', [prom(`sum(rate(konventix_http_requests_total{${J}}[5m]))`)], { decimals: 1 }),
            stat('5xx ratio', [prom(`sum(rate(konventix_http_requests_total{${J}, status=~"5.."}[5m])) / sum(rate(konventix_http_requests_total{${J}}[5m]))`)], { unit: 'percentunit', thresholds: thresholds('green', [0.01, 'orange'], [0.05, 'red']) }),
            stat('Checkout p95', [prom(`histogram_quantile(0.95, sum by (le) (rate(konventix_http_request_duration_seconds_bucket{${J}, route="commerce.cart.checkout"}[10m])))`)], { unit: 's', thresholds: thresholds('green', [1, 'orange'], [3, 'red']) }),
            stat('Oldest pending job', [prom(`max(konventix_queue_oldest_pending_job_age{${J}})`)], { unit: 's', thresholds: thresholds('green', [30, 'orange'], [60, 'red']) }),
            stat('Errors logged (range)', [prom(`sum(increase(konventix_log_records_total{${J}, level=~"error|critical|alert|emergency"}[$__range]))`)], { thresholds: thresholds('green', [1, 'red']) }),
            stat('Hub views', [prom(`sum(increase(konventix_platform_hub_views_total{${J}}[$__range]))`)], { description: 'Live-hub page views (D-HUB-04).' }),
            stat('Hub cards dropped', [prom(`sum by (module) (increase(konventix_platform_hub_card_failures_total{${J}}[$__range]))`, '{{module}}')], { thresholds: thresholds('green', [1, 'red']), description: 'Live-hub contributions whose payload threw and were dropped, by module (D-HUB-05). Above zero means a card is missing from the event-day page.' }),
            stat('Programme items published', [prom(`sum(increase(konventix_agenda_items_published_total{${J}}[$__range]))`)], { description: 'Agenda items that became publicly visible (D-AGD-08). No alert: an empty programme is a planning state, not an incident.' }),
        ]),
        row('HTTP', [
            timeseries('Requests per second by status class', [prom(`sum by (class) (label_replace(rate(konventix_http_requests_total{${J}}[5m]), "class", "\${1}xx", "status", "(.).."))`, '{{class}}')], { stack: true }),
            timeseries('Latency percentiles by route', [
                prom(`histogram_quantile(0.5, sum by (le, route) (rate(konventix_http_request_duration_seconds_bucket{${J}}[5m])))`, 'p50 {{route}}'),
                prom(`histogram_quantile(0.95, sum by (le, route) (rate(konventix_http_request_duration_seconds_bucket{${J}}[5m])))`, 'p95 {{route}}'),
            ], { unit: 's' }),
            timeseries('5xx per minute by route', [prom(`sum by (route) (rate(konventix_http_requests_total{${J}, status=~"5.."}[5m])) * 60`, '{{route}}')]),
        ]),
        row('Queues', [
            timeseries('Workload per queue', [prom(`konventix_horizon_current_workload{${J}}`, '{{queue}}')]),
            timeseries('Oldest pending job age', [prom(`konventix_queue_oldest_pending_job_age{${J}}`, '{{queue}}')], { unit: 's' }),
            timeseries('Jobs per minute: processed and failed', [
                prom(`sum by (queue) (rate(konventix_queue_jobs_processed_total{${J}}[5m])) * 60`, '{{queue}} processed'),
                prom(`sum by (queue) (rate(konventix_queue_jobs_failed_total{${J}}[5m])) * 60`, '{{queue}} failed'),
            ]),
            timeseries('Horizon processes per queue', [prom(`konventix_horizon_current_processes{${J}}`, '{{queue}}')]),
            stat('Horizon', [prom(`konventix_horizon_status{${J}}`)], { w: 4, thresholds: thresholds('red', [1, 'green']), description: '1 running, 0 stopped (Spatie collector).' }),
            stat('Master supervisors', [prom(`konventix_horizon_master_supervisors{${J}}`)], { w: 4, thresholds: thresholds('red', [1, 'green']) }),
            stat('Jobs per minute', [prom(`konventix_horizon_jobs_per_minute{${J}}`)], { w: 4 }),
            stat('Recent jobs', [prom(`konventix_horizon_recent_jobs{${J}}`)], { w: 4, description: 'Horizon\'s trailing window.' }),
            stat('Recent failed jobs', [prom(`konventix_horizon_failed_recent_jobs{${J}}`)], { w: 4, thresholds: thresholds('green', [1, 'red']) }),
            stat('Failed jobs per hour', [prom(`konventix_horizon_failed_jobs_per_hour{${J}}`)], { w: 4, thresholds: thresholds('green', [1, 'red']) }),
            timeseries('Queue sizes', [
                prom(`konventix_queue_size{${J}}`, '{{queue}} size'),
                prom(`konventix_queue_pending_jobs{${J}}`, '{{queue}} pending'),
                prom(`konventix_queue_reserved_jobs{${J}}`, '{{queue}} reserved'),
                prom(`konventix_queue_delayed_jobs{${J}}`, '{{queue}} delayed'),
            ], { w: 24 }),
        ]),
        row('Health', [
            stateTimeline('Health checks', [prom(`konventix_health_check_status{${J}}`, '{{check}}')], { mappings: healthMappings }),
            timeseries('Schedule heartbeat age', [prom(`time() - konventix_schedule_last_heartbeat_timestamp_seconds{${J}}`)], { unit: 's', w: 12, description: 'KonventixScheduleStale fires at 300 s.' }),
            timeseries('Log records per minute by level', [prom(`sum by (level) (rate(konventix_log_records_total{${J}}[5m])) * 60`, '{{level}}')], { w: 12 }),
        ]),
        row('Consent and conditions', [
            stat('Prompts', [prom(`sum(increase(konventix_consent_prompts_total{${J}}[$__range]))`)], { description: 'Times somebody was asked to agree to something, in the selected range (ADR-0066).' }),
            stat('Grants', [prom(`sum(increase(konventix_consent_grants_total{${J}}[$__range]))`)], { description: 'Agreements recorded. Prompts and grants share one surface set so the two are comparable.' }),
            stat('Not agreed', [prom(`1 - sum(increase(konventix_consent_grants_total{${J}}[$__range])) / sum(increase(konventix_consent_prompts_total{${J}}[$__range]))`)], { unit: 'percentunit', thresholds: thresholds('green', [0.5, 'orange'], [0.9, 'red']), description: 'Derived from prompts against grants (D-CPL-17); the interstitial\'s "Not now" has no counter of its own. KonventixConsentGateBlocking fires when prompts run with no grant at all.' }),
            stat('Outstanding contract subjects', [prom(`sum(konventix_outstanding_contract_subjects{${J}})`)], { description: 'People who still owe agreement to a published contract text.' }),
            stat('Withdrawals', [prom(`sum(increase(konventix_consent_withdrawals_total{${J}}[$__range]))`)]),
            stat('Door refusals', [prom(`sum(increase(konventix_entry_condition_decisions_total{${J}, state="refused", source="door"}[$__range]))`)], { thresholds: thresholds('green', [1, 'orange']), description: 'KonventixEntryConditionRefusalsAtDoor fires above three in ten minutes.' }),
            timeseries('Prompts per hour by surface and reason', [prom(`sum by (surface, reason) (increase(konventix_consent_prompts_total{${J}}[1h]))`, '{{surface}} {{reason}}')], { w: 12 }),
            timeseries('Grants against prompts per hour', [
                prom(`sum by (surface) (increase(konventix_consent_prompts_total{${J}}[1h]))`, '{{surface}} prompted'),
                prom(`sum by (surface) (increase(konventix_consent_grants_total{${J}}[1h]))`, '{{surface}} granted'),
            ], { w: 12, description: 'The refusal rate is the gap between the two — it is derived, never counted (D-CPL-17).' }),
            timeseries('Bound-policy matches per hour by kind', [prom(`sum by (brand, kind) (increase(konventix_policy_binding_matches_total{${J}}[1h]))`, '{{brand}} {{kind}}')], { w: 8, description: 'Whether a bound text is actually being asked for. The kind is a label; the target never is.' }),
            timeseries('Outstanding contract subjects', [prom(`konventix_outstanding_contract_subjects{${J}}`, '{{brand}}')], { w: 8 }),
            timeseries('Entry conditions per hour', [
                prom(`sum by (verification) (increase(konventix_entry_condition_assertions_total{${J}}[1h]))`, 'asserted {{verification}}'),
                prom(`sum by (state, source) (increase(konventix_entry_condition_decisions_total{${J}}[1h]))`, '{{state}} at the {{source}}'),
            ], { w: 8 }),
        ]),
        row('Support', [
            stat('Reports (range)', [prom(`sum(increase(konventix_support_requests_total{${J}}[$__range]))`)], { description: 'Counted once per selected category, so a report that ticks two boxes counts twice here (design §10.6).' }),
            stat('Purchase affected (range)', [prom(`sum(increase(konventix_support_requests_total{${J}, category="purchase_affected"}[$__range]))`)], { thresholds: thresholds('green', [1, 'orange']), description: 'KonventixSupportPurchaseAffected fires on the first one in ten minutes (D-SUP-06).' }),
            stat('Open reports', [prom(`sum(konventix_support_requests_open{${J}})`)], { description: 'Received, seen or in progress.' }),
            stat('Oldest unopened', [prom(`konventix_support_requests_unseen_oldest_age_seconds{${J}}`)], { unit: 's', thresholds: thresholds('green', [3600, 'orange']), description: 'KonventixSupportUnseen fires at an hour. 0 when nothing is waiting.' }),
            timeseries('Reports per hour by category', [prom(`sum by (category) (increase(konventix_support_requests_total{${J}}[1h]))`, '{{category}}')], { w: 8 }),
            timeseries('Open reports by brand', [prom(`konventix_support_requests_open{${J}}`, '{{brand}}')], { w: 8, description: 'The brand host the report came in on; `console` is a report filed on the operator console, which has no brand (ADR-0063).' }),
            timeseries('State changes per hour', [prom(`sum by (state) (increase(konventix_support_request_transitions_total{${J}}[1h]))`, 'into {{state}}')], { w: 8 }),
            timeseries('Escalations per hour by stage', [prom(`sum by (stage) (increase(konventix_support_escalations_total{${J}}[1h]))`, 'stage {{stage}}')], { w: 8, description: 'Stage notices of the support escalation. Stage 1 is every new report; higher stages mean nobody reacted in time.' }),
        ]),
        row('Moderation', [
            stat('Reports filed', [prom(`sum(increase(konventix_platform_interaction_reports_total{${J}}[$__range]))`)], { description: 'Reports on comments and subjects, all modules (ADR-0076). The moderation queue is /admin/moderation.' }),
            timeseries('Reports by module and decision', [
                prom(`sum by (module) (increase(konventix_platform_interaction_reports_total{${J}}[1h]))`, 'filed {{module}}'),
                prom(`sum by (module, state) (increase(konventix_platform_interaction_reports_resolved_total{${J}}[1h]))`, '{{state}} {{module}}'),
            ], { w: 8 }),
        ]),
        row('Shoutbox', [
            stat('Lines posted (range)', [prom(`sum(increase(konventix_community_messages_posted_total{${J}}[$__range]))`)], { description: 'Shoutbox lines accepted (design §7). On event day it should move; flat while the hub is being viewed means nobody can post.' }),
            stat('Broadcasts failed (range)', [prom(`sum(increase(konventix_community_shoutbox_broadcasts_total{${J}, outcome="failed"}[$__range]))`)], { thresholds: thresholds('green', [1, 'orange']), description: 'Lines and removals that were saved but never reached the room live. The failure is swallowed so the post still succeeds, so this is the only place it shows. KonventixShoutboxBroadcastFailing fires on a failure rate over 20% for five minutes.' }),
            timeseries('Lines posted per hour by brand', [prom(`sum by (brand) (increase(konventix_community_messages_posted_total{${J}}[1h]))`, '{{brand}}')], { w: 8 }),
            timeseries('Broadcasts per minute by kind and outcome', [prom(`sum by (brand, kind, outcome) (rate(konventix_community_shoutbox_broadcasts_total{${J}}[5m])) * 60`, '{{brand}} {{kind}} {{outcome}}')], { w: 8, description: 'sent against failed, per room kind (event, competition, match). A failed broadcast leaves the line on the wall for the next reload or reconnect; only the live push is lost.' }),
            timeseries('Room lines per hour by kind and source', [prom(`sum by (kind, source) (increase(konventix_community_room_lines_total{${J}}[1h]))`, '{{kind}} {{source}}')], { w: 8, description: 'Every line a room stores: web (typed), system (the match timeline) and, from the game bridge, game (in-game chat). A source that goes flat while its room kind is busy means the timeline or the bridge stopped writing.' }),
        ]),
        row('Gallery', [
            stat('Gallery images failed', [prom(`sum(increase(konventix_gallery_images_processed_total{${J}, outcome="failed"}[$__range]))`)], { thresholds: thresholds('green', [1, 'orange']), description: 'Uploads GD could not decode (D-GAL-05). The console shows them as failed; the organiser re-exports and uploads again.' }),
            timeseries('Gallery images processed by outcome', [prom(`sum by (brand, outcome) (increase(konventix_gallery_images_processed_total{${J}}[1h]))`, '{{brand}} {{outcome}}')], { w: 8, description: 'ready against failed, per hour.' }),
        ]),
        row('Console sign-in', [
            stat('OIDC sign-ins refused (range)', [prom(`sum(increase(konventix_identity_console_oidc_sign_ins_total{${J}, outcome!="signed_in"}[$__range]))`)], { thresholds: thresholds('green', [1, 'orange']), description: 'Console sign-ins through the identity provider that ended without a session (#534). no_role / no_console_access: the group mapping grants nothing that opens the console; unavailable: discovery, key set or token endpoint unreachable; invalid_response: a callback or token that failed a check (the log line identity.console_oidc.refused names which). No alert: staff notice a broken provider at once.' }),
            timeseries('OIDC sign-ins per hour by outcome', [prom(`sum by (outcome) (increase(konventix_identity_console_oidc_sign_ins_total{${J}}[1h]))`, '{{outcome}}')], { w: 8 }),
        ]),
        row('MCP server', [
            stat('MCP requests refused (range)', [prom(`sum(increase(konventix_extensibility_mcp_requests_total{${J}, outcome="refused"}[$__range]))`)], { description: 'MCP endpoint requests without a valid access token (ADR-0096): a client with an expired or revoked grant, or someone guessing. A client that cannot connect tells its user at once, so there is no alert.' }),
            stat('MCP tool calls failed (range)', [prom(`sum(increase(konventix_extensibility_mcp_tool_calls_total{${J}, outcome=~"internal_error|other"}[$__range]))`)], { thresholds: thresholds('green', [1, 'orange']), description: 'Tool calls that ended in an internal error (a bug, the log line names it) or an unclassified refusal. forbidden, validation_failed and not_found are the caller\'s doing and are on the chart below.' }),
            timeseries('MCP tool calls per hour by outcome', [prom(`sum by (outcome) (increase(konventix_extensibility_mcp_tool_calls_total{${J}}[1h]))`, '{{outcome}}')], { w: 8 }),
            timeseries('MCP OAuth events per hour', [prom(`sum by (event) (increase(konventix_extensibility_mcp_oauth_total{${J}}[1h]))`, '{{event}}')], { w: 8, description: 'Clients registered, codes issued, tokens issued, refreshed or refused, grants revoked.' }),
        ]),
        row('Tournaments', [
            stat('Open disputes', [prom(`sum(konventix_competition_disputes_open{${J}})`)], { thresholds: thresholds('green', [1, 'orange']), description: 'Disputed matches the desk has not decided, in running competitions (competition design §8.4). KonventixCompetitionDisputeWaiting fires when a brand has had one open for 30 minutes.' }),
            stat('Scores to verify', [prom(`sum(konventix_competition_score_entries_unverified{${J}})`)], { description: 'Leaderboard entries nobody has verified or rejected yet (§8.3). They do not count until the desk verifies them.' }),
            stat('Matches finished (range)', [prom(`sum(increase(konventix_competition_matches_total{${J}, state="finished"}[$__range]))`)], { description: 'Counted once per match: a correction never finishes a match twice (D-CMP-12).' }),
            stat('Calls to play (range)', [prom(`sum(increase(konventix_competition_calls_to_play_total{${J}}[$__range]))`)], { description: 'Calls to play the desk sent from the competition board (board design §7.4, §8.5). One per call, not per message.' }),
            timeseries('Open disputes by brand', [prom(`konventix_competition_disputes_open{${J}}`, '{{brand}}')], { w: 8 }),
            timeseries('Entrants per hour by state', [prom(`sum by (state) (increase(konventix_competition_entrants_total{${J}}[1h]))`, '{{state}}')], { w: 8, description: 'Entries (registered, or incomplete while a roster is short), check-ins, withdrawals and disqualifications.' }),
            timeseries('Lost tickets per hour by outcome', [prom(`sum by (outcome) (increase(konventix_competition_ticket_losses_total{${J}}[1h]))`, '{{outcome}}')], { w: 8, description: 'Players whose locked ticket stopped holding: refunded, cancelled, reduced away or a crew badge released (D-CMP-39, ADR-0085). relocked: another valid ticket of theirs now holds the entry; member_removed: taken off a team, which keeps its slot; entry_withdrawn: the only player, so the entry was withdrawn. Each sends the system-withdrawn mail. A burst of entry_withdrawn after a mass refund is expected.' }),
            timeseries('Matches per hour by state', [prom(`sum by (state) (increase(konventix_competition_matches_total{${J}}[1h]))`, '{{state}}')], { w: 8, description: 'scheduled counts every announcement, a reschedule included; finished counts each match once.' }),
            timeseries('Scores to verify by brand', [prom(`konventix_competition_score_entries_unverified{${J}}`, '{{brand}}')], { w: 8 }),
            timeseries('Calls to play per hour by brand', [prom(`sum by (brand) (increase(konventix_competition_calls_to_play_total{${J}}[1h]))`, '{{brand}}')], { w: 8 }),
            stat('Stalled stages', [prom(`sum(konventix_competition_stages_stalled{${J}})`)], { thresholds: thresholds('green', [1, 'orange']), description: 'Board blocks with open matches and no result for 1.5 turnarounds outside pauses (competition board §5.3). KonventixCompetitionStagesStalled fires after 45 minutes.' }),
            timeseries('Slack per running competition', [prom(`konventix_competition_slack_minutes{${J}}`, '{{brand}} {{competition}}')], { w: 8, description: 'Minutes to the deadline (must finish by, else the event end) after the projected end. Below zero the competition will run late (competition board §5.3).' }),
        ]),
        row('GameOps', [
            stat('Sessions live', [prom(`sum(konventix_game_ops_sessions{${J}, state="live"})`)], { description: 'Matches running on a server GameOps leased or the desk attached (spec §4.4).' }),
            stat('Sessions on the desk', [prom(`sum(konventix_game_ops_sessions{${J}, state="failed"})`)], { thresholds: thresholds('green', [1, 'orange']), description: 'Sessions handed to the desk with a reason: no server, setup failed, Steam missing, time ran out, server lost, TMT2 lost or stopped the match. Console: Game sessions, filter "Needs the desk".' }),
            stat('Unhealthy', [prom(`sum(konventix_game_ops_sessions_unhealthy{${J}})`)], { thresholds: thresholds('green', [1, 'orange']), description: 'Live sessions TMT2 has not been heard from for 10 minutes (D-GOP-03). Never torn down automatically. KonventixGameOpsSessionsUnhealthy fires after 10 more minutes.' }),
            stat('Spawnpoint webhook age', [prom(`time() - max(konventix_game_ops_webhook_last_received_timestamp_seconds{${J}, source="spawnpoint"})`)], { unit: 's', description: 'Seconds since the last Spawnpoint webhook. Empty on an instance that runs on reconcile alone (spec §8.4). Webhooks only come on lease phase changes, so a quiet hour is normal outside matches.' }),
            timeseries('Sessions by state', [prom(`sum by (state) (konventix_game_ops_sessions{${J}})`, '{{state}}')], { w: 8 }),
            timeseries('Servers per hour by outcome', [prom(`sum by (outcome) (increase(konventix_game_ops_leases_total{${J}}[1h]))`, '{{outcome}}')], { w: 8, description: 'live: a match went live on it; failed: provisioning gave up; expired: ran out mid-match; lost: Spawnpoint lost it mid-match; destroyed: a deployment ended, whatever the reason (overlaps expired and lost).' }),
            timeseries('Desk hand-offs per hour by reason', [prom(`sum by (reason) (increase(konventix_game_ops_sessions_failed_total{${J}}[1h]))`, '{{reason}}')], { w: 8 }),
            timeseries('Results reported per hour', [prom(`sum by (brand) (increase(konventix_game_ops_results_reported_total{${J}}[1h]))`, '{{brand}}')], { w: 8, description: 'MATCH_END reports passed to Competition (D-CMP-11).' }),
            timeseries('Chat lines per minute', [prom(`sum by (direction, outcome) (rate(konventix_game_ops_chat_lines_total{${J}}[5m])) * 60`, '{{direction}} {{outcome}}')], { w: 8, description: 'in: game all-chat into the match room (team chat, console, commands and empty lines are dropped by design). out: match-room lines said in the server; throttled is the 1-per-2s / 20-per-minute relay limit, failed means TMT2 refused twice.' }),
            timeseries('Chat relay p95', [prom(`histogram_quantile(0.95, sum by (le) (rate(konventix_game_ops_chat_relay_seconds_bucket{${J}}[5m])))`, 'p95')], { unit: 's', w: 8, description: 'Time for one match-room line to reach the CS2 server through TMT2 rcon. KonventixGameOpsChatRelayFailing fires when most relays fail.' }),
            timeseries('Provider calls per minute', [prom(`sum by (provider, outcome) (rate(konventix_game_ops_provider_calls_total{${J}}[5m])) * 60`, '{{provider}} {{outcome}}')], { w: 8, description: 'Spawnpoint, Authentik (tokens) and TMT2. unreachable means no answer at all.' }),
            timeseries('Webhooks per minute', [prom(`sum by (source, outcome) (rate(konventix_game_ops_webhooks_total{${J}}[5m])) * 60`, '{{source}} {{outcome}}')], { w: 8, description: 'rejected is a bad signature or token; gone is TMT2 talking about an ended session (harmless).' }),
            timeseries('Status probes per minute', [prom(`sum by (kind, outcome) (rate(konventix_game_ops_probes_total{${J}}[5m])) * 60`, '{{kind}} {{outcome}}')], { w: 8, description: 'Status probes of CS2 and Minecraft servers (#760). timeout: no answer in time; refused: nothing listens; invalid: not the protocol; blocked: the host does not resolve or is outside GAME_OPS_STATUS_ALLOW_CIDRS. A server that is down shows here without anyone opening its page.' }),
            timeseries('Status poll round p95', [prom(`histogram_quantile(0.95, sum by (le) (rate(konventix_game_ops_probe_round_seconds_bucket{${J}}[5m])))`, 'p95')], { unit: 's', w: 8, description: 'How long one poll round took, all probes together. It should stay near the probe timeout (2 s) however many servers are dead; the round budget is 6 s.' }),
        ]),
        row('Runtime', [
            timeseries('CPU per role', [prom(`sum by (container) (rate(container_cpu_usage_seconds_total{${K}, container!="", container!="POD"}[5m]))`, '{{container}}')], { unit: 'short' }),
            timeseries('Memory per role', [prom(`sum by (container) (container_memory_working_set_bytes{${K}, container!="", container!="POD"})`, '{{container}}')], { unit: 'bytes' }),
            timeseries('Container restarts (30m)', [prom(`sum by (pod) (increase(kube_pod_container_status_restarts_total{${K}}[30m]))`, '{{pod}}')]),
            timeseries('Unavailable replicas', [prom(`kube_deployment_status_replicas_unavailable{namespace="$namespace", deployment=~"$release-.*"}`, '{{deployment}}')]),
        ]),
        row('Database', [
            stat('Hours since last backup', [prom(`(time() - max(barman_cloud_cloudnative_pg_io_last_available_backup_timestamp{namespace="$namespace", pod=~"$release-db-.*"})) / 3600`)], { unit: 'h', decimals: 1, thresholds: thresholds('green', [24, 'orange'], [26, 'red']), w: 6 }),
            stat('WAL archiving', [prom(`max(cnpg_pg_stat_archiver_last_failed_time{namespace="$namespace", pod=~"$release-db-.*"} > bool cnpg_pg_stat_archiver_last_archived_time{namespace="$namespace", pod=~"$release-db-.*"})`)], { w: 6, thresholds: thresholds('green', [1, 'red']), description: '1 when the last archive attempt failed after the last success.' }),
            timeseries('Replication lag', [prom(`cnpg_pg_replication_lag{namespace="$namespace", pod=~"$release-db-.*"}`, '{{pod}}')], { unit: 's', w: 12 }),
        ]),
    ],
});
