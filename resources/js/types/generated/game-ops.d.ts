declare namespace Konventix {
    namespace GameOps {
        namespace Data {
            export type ConnectionBrandData = {
                readonly id: string;
                readonly name: string;
                readonly cards: Konventix.GameOps.Data.ConnectionCardData[];
            };
            export type ConnectionCardData = {
                readonly brandId: string;
                readonly brandName: string;
                readonly kind: Konventix.GameOps.Enums.ConnectionKind;
                readonly configured: boolean;
                readonly baseUrl: string | null;
                readonly tokenUrl: string | null;
                readonly clientId: string | null;
                readonly username: string | null;
                readonly webhookBaseUrl: string | null;
                readonly passwordSet: boolean;
                readonly webhookHmacSet: boolean;
                readonly tokenSet: boolean;
                readonly lastTestedAt: string | null;
                readonly lastTestOutcome: string | null;
            };
            export type ConnectionInput = {
                readonly baseUrl: string;
                readonly tokenUrl: string | null;
                readonly clientId: string | null;
                readonly username: string | null;
                readonly password: string | null;
                readonly webhookHmac: string | null;
                readonly token: string | null;
                readonly webhookBaseUrl: string | null;
                readonly clearWebhookHmac: boolean;
            };
            export type ConnectionTestData = {
                readonly ok: boolean;
                readonly outcome: string;
                readonly message: string;
                readonly testedAt: string | null;
            };
            export type DeploymentRowData = {
                readonly id: string;
                readonly attempt: number;
                readonly provider: string;
                readonly state: string;
                readonly leaseId: string | null;
                readonly endpoint: string | null;
                readonly allocatedAt: string | null;
                readonly expiresAt: string | null;
                readonly releasedAt: string | null;
                readonly failureDetail: string | null;
                readonly status: Konventix.GameOps.Data.ServerStatusData | null;
            };
            export type EventServersPageData = {
                readonly eventName: string;
                readonly eventSlug: string;
                readonly signedIn: boolean;
                readonly hasTicket: boolean;
                readonly servers: Konventix.GameOps.Data.PlayerServerData[];
                readonly matchServers: Konventix.GameOps.Data.PlayerMatchServerData[];
                readonly feedUrl: string;
                readonly pollSeconds: number | null;
            };
            export type GameEditData = {
                readonly id: string;
                readonly brandId: string;
                readonly brandName: string;
                readonly name: string;
                readonly slug: string;
                readonly engine: Konventix.GameOps.Enums.GameEngine;
                readonly iconMediaId: string | null;
                readonly isActive: boolean;
                readonly clientVersion: string | null;
                readonly modes: Konventix.GameOps.Data.GameModeInput[];
            };
            export type GameEngineOptionData = {
                readonly value: Konventix.GameOps.Enums.GameEngine;
                readonly label: string;
            };
            export type GameInput = {
                readonly name: string;
                readonly slug: string;
                readonly engine: Konventix.GameOps.Enums.GameEngine;
                readonly modes: Konventix.GameOps.Data.GameModeInput[];
                readonly iconMediaId: string | null;
                readonly isActive: boolean;
                readonly clientVersion: string | null;
            };
            export type GameModeInput = {
                readonly key: string;
                readonly name: string;
                readonly teamSize: number;
                readonly provisioning: Konventix.GameOps.Enums.Provisioning | null;
                readonly spawnpointTemplate: string | null;
                readonly ttlSeconds: number | null;
                readonly leadMinutes: number | null;
                readonly serverCommands: string[] | null;
                readonly id: string | null;
            };
            export type GameOptionData = {
                readonly id: string;
                readonly brandId: string;
                readonly name: string;
                readonly clientVersion: string | null;
            };
            export type GameRowData = {
                readonly id: string;
                readonly brandName: string;
                readonly name: string;
                readonly slug: string;
                readonly engine: Konventix.GameOps.Enums.GameEngine;
                readonly isActive: boolean;
                readonly clientVersion: string | null;
                readonly modeCount: number;
            };
            export type ManualServerInput = {
                readonly host: string;
                readonly port: number;
                readonly rconPassword: string;
                readonly serverPassword: string | null;
            };
            export type PlayerMatchServerData = {
                readonly id: string;
                readonly label: string;
                readonly tvUrl: string;
                readonly address: string;
                readonly status: Konventix.GameOps.Data.ServerStatusData | null;
                readonly clientVersion: string | null;
            };
            export type PlayerServerData = {
                readonly id: string;
                readonly name: string;
                readonly kind: Konventix.GameOps.Enums.ServerKind;
                readonly join: Konventix.GameOps.Data.ServerJoinData;
                readonly status: Konventix.GameOps.Data.ServerStatusData | null;
                readonly clientVersion: string | null;
            };
            export type ProvisioningOptionData = {
                readonly value: Konventix.GameOps.Enums.Provisioning;
                readonly label: string;
            };
            export type ServerChatLineData = {
                readonly id: string;
                readonly direction: string;
                readonly saidAt: string;
                readonly playerName: string;
                readonly text: string | null;
                readonly isHidden: boolean;
                readonly source: string;
                readonly isTeam: boolean;
            };
            export type ServerChatServerData = {
                readonly id: string;
                readonly name: string;
                readonly brandName: string;
                readonly kind: Konventix.GameOps.Enums.ServerKind;
                readonly webhookUrl: string | null;
                readonly tokenSet: boolean;
                readonly tokenRotatedAt: string | null;
                readonly lastLineAt: string | null;
                readonly canReply: boolean;
                readonly isEnabled: boolean;
                readonly competitionId: string | null;
                readonly isFunServer: boolean;
                readonly logRegisteredAt: string | null;
            };
            export type ServerEventOptionData = {
                readonly id: string;
                readonly brandId: string;
                readonly name: string;
            };
            export type ServerHistoryData = {
                readonly from: string;
                readonly to: string;
                readonly samples: number;
                readonly uptimePercent: number | null;
                readonly peakPlayers: number | null;
                readonly points: Konventix.GameOps.Data.ServerHistoryPointData[];
                readonly outages: Konventix.GameOps.Data.ServerOutageData[];
            };
            export type ServerHistoryPointData = {
                readonly at: string;
                readonly online: boolean;
                readonly players: number | null;
                readonly maxPlayers: number | null;
                readonly latencyMs: number | null;
            };
            export type ServerJoinData = {
                readonly address: string;
                readonly connectUrl: string | null;
                readonly tvUrl: string | null;
                readonly password: string | null;
            };
            export type ServerOutageData = {
                readonly from: string;
                readonly to: string;
                readonly minutes: number;
                readonly ongoing: boolean;
            };
            export type ServerStatusData = {
                readonly online: boolean;
                readonly players: number | null;
                readonly maxPlayers: number | null;
                readonly map: string | null;
                readonly version: string | null;
                readonly name: string | null;
                readonly latencyMs: number | null;
                readonly checkedAt: string;
            };
            export type SessionDetailData = {
                readonly id: string;
                readonly brandId: string;
                readonly label: string;
                readonly gameLabel: string;
                readonly eventName: string | null;
                readonly scheduledAt: string | null;
                readonly state: string;
                readonly failureReason: string | null;
                readonly failureDetail: string | null;
                readonly attempt: number;
                readonly bestOf: number;
                readonly mapPool: string[];
                readonly sides: Konventix.GameOps.Data.SessionSideData[];
                readonly unhealthySince: string | null;
                readonly lastHandlerSeenAt: string | null;
                readonly liveAt: string | null;
                readonly endedAt: string | null;
                readonly scores: Record<string, number>;
                readonly maps: {
                    name: string;
                    scores: Record<string, number>;
                }[];
                readonly lateReports: number;
                readonly lateResults: {
                    scores: Record<string, number>;
                    winnerEntrantId: string | null;
                    occurredAt: string;
                }[];
                readonly deployments: Konventix.GameOps.Data.DeploymentRowData[];
                readonly serverEndsAt: string | null;
                readonly serverTimeCapped: boolean;
                readonly tooLateForAutomaticStart: boolean;
                readonly deskUrl: string | null;
            };
            export type SessionRowData = {
                readonly id: string;
                readonly label: string;
                readonly gameLabel: string;
                readonly brandName: string;
                readonly eventName: string | null;
                readonly scheduledAt: string | null;
                readonly state: string;
                readonly unhealthy: boolean;
                readonly failureReason: string | null;
                readonly provider: string | null;
                readonly endpoint: string | null;
                readonly expiresAt: string | null;
                readonly deskUrl: string | null;
            };
            export type SessionSideData = {
                readonly entrantId: string;
                readonly name: string;
                readonly members: number;
                readonly linked: number;
            };
            export type StaticServerInput = {
                readonly name: string;
                readonly host: string;
                readonly port: number;
                readonly gameId: string | null;
                readonly tvPort: number | null;
                readonly rconPassword: string | null;
                readonly serverPassword: string | null;
                readonly clearRconPassword: boolean;
                readonly clearServerPassword: boolean;
                readonly notes: string | null;
                readonly kind: Konventix.GameOps.Enums.ServerKind | null;
                readonly rconPort: number | null;
                readonly isVisible: boolean | null;
                readonly competitionId: string | null;
                readonly eventIds: string[] | null;
                readonly clientVersionMode: Konventix.GameOps.Enums.ClientVersionMode | null;
                readonly clientVersion: string | null;
                readonly isFunServer: boolean | null;
            };
            export type StaticServerOptionData = {
                readonly id: string;
                readonly name: string;
                readonly address: string;
                readonly gameName: string | null;
                readonly inUse: boolean;
                readonly inUseBy: string | null;
                readonly hasRconPassword: boolean;
            };
            export type StaticServerPick = {
                readonly staticServerId: string;
            };
            export type StaticServerRowData = {
                readonly id: string;
                readonly brandId: string;
                readonly brandName: string;
                readonly name: string;
                readonly gameId: string | null;
                readonly gameName: string | null;
                readonly host: string;
                readonly port: number;
                readonly tvPort: number | null;
                readonly isEnabled: boolean;
                readonly notes: string | null;
                readonly rconPasswordSet: boolean;
                readonly serverPasswordSet: boolean;
                readonly inUseSessionId: string | null;
                readonly inUseBy: string | null;
                readonly kind: Konventix.GameOps.Enums.ServerKind;
                readonly rconPort: number | null;
                readonly isVisible: boolean;
                readonly competitionId: string | null;
                readonly eventIds: string[];
                readonly status: Konventix.GameOps.Data.ServerStatusData | null;
                readonly chatTokenSet: boolean;
                readonly chatLastLineAt: string | null;
                readonly clientVersionMode: Konventix.GameOps.Enums.ClientVersionMode;
                readonly clientVersion: string | null;
                readonly effectiveClientVersion: string | null;
                readonly versionMismatch: boolean;
                readonly isFunServer: boolean;
                readonly chatLogRegisteredAt: string | null;
            };
            export type TemplateOptionData = {
                readonly name: string;
                readonly readyServers: number;
                readonly activeBuild: string | null;
                readonly buildPolicy: string;
                readonly defaultTtlSeconds: number;
                readonly maxTtlSeconds: number;
            };
        }
        namespace Enums {
            export type ClientVersionMode = 'game' | 'latest' | 'specific';
            export type ConnectionKind = 'spawnpoint' | 'tmt2';
            export type DeploymentProvider =
                'spawnpoint' | 'manual' | 'catalogue';
            export type DeploymentState =
                | 'requested'
                | 'allocating'
                | 'ready'
                | 'in_use'
                | 'releasing'
                | 'released'
                | 'failed'
                | 'expired';
            export type FailureReason =
                | 'provisioning_failed'
                | 'configure_failed'
                | 'missing_game_accounts'
                | 'lease_expired'
                | 'handler_lost'
                | 'server_lost';
            export type GameEngine = 'cs2' | 'manual';
            export type MapRule = 'none' | 'pool_at_least_best_of';
            export type MatchSessionState =
                | 'waiting'
                | 'provisioning'
                | 'configuring'
                | 'live'
                | 'ended'
                | 'cancelled'
                | 'failed';
            export type Permission =
                | 'game-ops.manage-catalogue'
                | 'game-ops.manage-connections'
                | 'game-ops.manage-servers'
                | 'game-ops.view-sessions'
                | 'game-ops.operate-sessions';
            export type Provisioning = 'none' | 'spawnpoint' | 'catalogue';
            export type ServerKind = 'cs2' | 'minecraft_java';
        }
    }
}
