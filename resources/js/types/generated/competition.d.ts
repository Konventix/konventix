declare namespace Konventix {
    namespace Competition {
        namespace Data {
            export type BoardBlockData = {
                readonly stageId: string;
                readonly name: string;
                readonly format: string;
                readonly sequence: number;
                readonly isLeaderboard: boolean;
                readonly plannedStartsAt: string;
                readonly plannedEndsAt: string;
                readonly projectedStartsAt: string;
                readonly projectedEndsAt: string;
                readonly driftMinutes: number;
                readonly mapsPlayed: number;
                readonly mapsExpected: number;
                readonly workDone: number;
                readonly dispersion: number;
                readonly dispersionLeft: string | null;
                readonly dispersionRight: string | null;
                readonly blockingShare: number;
                readonly entrantsElsewhere: number;
                readonly status: Konventix.Competition.Enums.BlockStatus;
                readonly calibration: number;
                readonly entrantCount: number;
                readonly plan: Konventix.Competition.Data.BoardPlanData;
                readonly rounds: Konventix.Competition.Data.BoardRoundData[];
                readonly leaderboardVerified: number | null;
                readonly leaderboardExpected: number | null;
            };
            export type BoardData = {
                readonly eventId: string;
                readonly brandId: string;
                readonly eventName: string;
                readonly timezone: string | null;
                readonly startsAt: string;
                readonly endsAt: string;
                readonly now: string;
                readonly version: number;
                readonly boxMinutes: number;
                readonly rows: Konventix.Competition.Data.BoardRowData[];
                readonly pauses: Konventix.Competition.Data.BoardPauseData[];
                readonly lens: Konventix.Competition.Data.BoardPersonData[];
                readonly demand: Konventix.Competition.Data.BoardDemandBoxData[];
            };
            export type BoardDemandBoxData = {
                readonly startsAt: string;
                readonly demand: number;
                readonly collision: number;
                readonly collisionFactor: number;
                readonly pause: Konventix.Competition.Enums.PauseKind | null;
            };
            export type BoardEventOptionData = {
                readonly id: string;
                readonly name: string;
            };
            export type BoardPageData = {
                readonly board: Konventix.Competition.Data.BoardData | null;
                readonly events: Konventix.Competition.Data.BoardEventOptionData[];
                readonly selectedEventId: string | null;
                readonly boxMinutes: number;
                readonly powers: Konventix.Competition.Data.BoardPowersData;
            };
            export type BoardPauseData = {
                readonly id: string;
                readonly label: string;
                readonly kind: Konventix.Competition.Enums.PauseKind;
                readonly slowFactor: number | null;
                readonly startsAt: string;
                readonly endsAt: string;
                readonly agendaItemId: string | null;
            };
            export type BoardPersonData = {
                readonly userId: string;
                readonly name: string;
                readonly load: number;
                readonly blocks: number;
                readonly liveMatch: Konventix.Competition.Data.BoardPersonMatchData | null;
                readonly nextUp: Konventix.Competition.Data.BoardPersonMatchData | null;
                readonly openMatches: Konventix.Competition.Data.BoardPersonMatchData[];
            };
            export type BoardPersonMatchData = {
                readonly matchId: string;
                readonly competitionId: string;
                readonly competitionName: string;
                readonly stageId: string;
                readonly roundKey: string;
                readonly bracket: string | null;
                readonly round: number;
                readonly opponentName: string;
                readonly state: Konventix.Competition.Enums.MatchState;
                readonly scheduledAt: string | null;
                readonly playable: boolean;
            };
            export type BoardPhaseData = {
                readonly kind: string;
                readonly startsAt: string;
                readonly endsAt: string;
            };
            export type BoardPlanData = {
                readonly plannedStartsAt: string | null;
                readonly turnaroundMinutes: number;
                readonly reserveMinutes: number;
                readonly entrantCountOverride: number | null;
                readonly leaderboardMinutes: number | null;
                readonly calibrate: boolean;
                readonly notes: string | null;
                readonly roundOverrides: Record<
                    string,
                    {
                        turnaround?: number;
                        reserve?: number;
                    }
                >;
            };
            export type BoardPlayCallData = {
                readonly roundKey: string | null;
                readonly issuedAt: string;
            };
            export type BoardPowersData = {
                readonly manageSchedule: boolean;
                readonly manageCompetitions: boolean;
                readonly recordResults: boolean;
                readonly correctResults: boolean;
                readonly checkInEntrants: boolean;
            };
            export type BoardRoundData = {
                readonly key: string;
                readonly bracket: string | null;
                readonly brackets: (string | null)[];
                readonly round: number;
                readonly wave: number;
                readonly matches: number;
                readonly openMatches: number;
                readonly callableMatches: number;
                readonly expectedMaps: number;
                readonly playMinutes: number;
                readonly turnaround: number;
                readonly reserve: number;
                readonly overridden: boolean;
                readonly plannedStartsAt: string;
                readonly plannedEndsAt: string;
                readonly projectedStartsAt: string;
                readonly projectedEndsAt: string;
                readonly actualStartsAt: string | null;
                readonly actualEndsAt: string | null;
                readonly finished: boolean;
                readonly current: boolean;
            };
            export type BoardRowData = {
                readonly competitionId: string;
                readonly name: string;
                readonly slug: string;
                readonly disciplineName: string;
                readonly status: Konventix.Competition.Enums.CompetitionStatus;
                readonly signupOpensAt: string | null;
                readonly signupClosesAt: string | null;
                readonly startsAt: string | null;
                readonly mustFinishBy: string | null;
                readonly deadline: string | null;
                readonly plannedEndsAt: string | null;
                readonly projectedEndsAt: string | null;
                readonly slackMinutes: number | null;
                readonly slackState: Konventix.Competition.Enums.SlackState | null;
                readonly stalled: boolean;
                readonly phases: Konventix.Competition.Data.BoardPhaseData[];
                readonly blocks: Konventix.Competition.Data.BoardBlockData[];
            };
            export type BoardStageData = {
                readonly desk: Konventix.Competition.Data.TournamentDeskData;
                readonly people: Konventix.Competition.Data.BoardStagePersonData[];
                readonly calls: Konventix.Competition.Data.BoardPlayCallData[];
            };
            export type BoardStagePersonData = {
                readonly userId: string;
                readonly name: string;
                readonly entrantId: string;
                readonly teamName: string;
                readonly whereabouts: string;
                readonly whereCompetitionName: string | null;
                readonly holdsUp: number;
            };
            export type BracketConnectionData = {
                readonly sourceMatchId: string;
                readonly outcome: string;
                readonly targetMatchId: string;
                readonly targetSlot: number;
            };
            export type BracketData = {
                readonly format: string;
                readonly matches: Konventix.Competition.Data.BracketMatchData[];
                readonly connections: Konventix.Competition.Data.BracketConnectionData[];
            };
            export type BracketMatchData = {
                readonly id: string;
                readonly bracket: string | null;
                readonly round: number;
                readonly position: number;
                readonly state: Konventix.Competition.Enums.MatchState;
                readonly scheduledAt: string | null;
                readonly disputed: boolean;
                readonly sides: Konventix.Competition.Data.BracketSideData[];
            };
            export type BracketSideData = {
                readonly position: number;
                readonly entrantId: string | null;
                readonly teamId: string | null;
                readonly teamName: string | null;
                readonly score: number | null;
                readonly winner: boolean;
                readonly awaiting: boolean;
            };
            export type CheckInDeskMemberData = {
                readonly userId: string;
                readonly displayName: string;
                readonly atTheDoor: boolean;
            };
            export type CheckInDeskRowData = {
                readonly id: string;
                readonly state: Konventix.Competition.Enums.EntrantState;
                readonly teamName: string;
                readonly checkedInAt: string | null;
                readonly ready: boolean;
                readonly members: Konventix.Competition.Data.CheckInDeskMemberData[];
            };
            export type CompetitionChoiceData = {
                readonly id: string;
                readonly name: string;
                readonly eventName: string | null;
                readonly status: string;
            };
            export type CompetitionData = {
                readonly eventId: string;
                readonly disciplineId: string;
                readonly name: string;
                readonly slug: string;
                readonly stageName: string;
                readonly stageFormat: string;
                readonly checkInMode: Konventix.Competition.Enums.CheckInMode;
                readonly checkInOpensMinutesBefore: number;
                readonly requiresEventCheckIn: boolean;
                readonly resultSubmissionMode: Konventix.Competition.Enums.ResultSubmissionMode;
                readonly proofPolicy: Konventix.Competition.Enums.ProofPolicy;
                readonly description: string | null;
                readonly rules: string | null;
                readonly maxEntrants: number | null;
                readonly signupOpensAt: string | null;
                readonly signupClosesAt: string | null;
                readonly startsAt: string | null;
                readonly stageSettings: Record<string, any> | null;
                readonly mustFinishBy: string | null;
                readonly priority: Konventix.Competition.Enums.CompetitionPriority;
                readonly gameServerResults: Konventix.Competition.Enums.GameServerResultMode | null;
                readonly gameServerConfirmMinutes: number;
            };
            export type CompetitionDemandRowData = {
                readonly id: string;
                readonly name: string;
                readonly disciplineName: string;
                readonly status: Konventix.Competition.Enums.CompetitionStatus;
                readonly teamSize: number;
                readonly entriesComplete: number;
                readonly entriesIncomplete: number;
                readonly players: number;
                readonly interested: number;
                readonly maxEntrants: number | null;
                readonly utilisation: number | null;
                readonly signupOpensAt: string | null;
                readonly signupClosesAt: string | null;
            };
            export type CompetitionDetailData = {
                readonly id: string;
                readonly slug: string;
                readonly name: string;
                readonly status: Konventix.Competition.Enums.CompetitionStatus;
                readonly descriptionHtml: string | null;
                readonly rulesHtml: string | null;
                readonly disciplineName: string;
                readonly teamSize: number;
                readonly format: string | null;
                readonly entrants: number;
                readonly maxEntrants: number | null;
                readonly startsAt: string | null;
                readonly signupOpen: boolean;
                readonly resultSubmissionMode: Konventix.Competition.Enums.ResultSubmissionMode;
                readonly proofRequired: boolean;
                readonly unit: string | null;
                readonly heats: number | null;
                readonly requiredLinkedAccount: string | null;
                readonly decimals: number | null;
                readonly proofAccepted: boolean;
                readonly grandPrix: Konventix.Competition.Data.GrandPrixDetailData | null;
            };
            export type CompetitionPageData = {
                readonly event: Konventix.Competition.Data.EventRefData;
                readonly competition: Konventix.Competition.Data.CompetitionDetailData;
                readonly teams: Konventix.Competition.Data.EnteredTeamData[];
                readonly interested: Konventix.Competition.Data.InterestedPersonData[];
                readonly bracket: Konventix.Competition.Data.BracketData | null;
                readonly standings: Konventix.Competition.Data.DeskStandingData[];
                readonly viewer: Konventix.Competition.Data.CompetitionViewerData;
                readonly pollSeconds: number | null;
                readonly prizes: Konventix.Competition.Data.PrizeData[];
                readonly sponsors: Konventix.Platform.Data.SponsorDisplayData[];
                readonly stages: Konventix.Competition.Data.PublicStageData[];
                readonly stageId: string | null;
            };
            export type CompetitionPrizeInput = {
                readonly placement: string;
                readonly prize: string;
                readonly description: string | null;
                readonly imageMediaId: string | null;
                readonly sponsorId: string | null;
            };
            export type CompetitionPrizesInput = {
                readonly prizes: Konventix.Competition.Data.CompetitionPrizeInput[];
            };
            export type CompetitionRowData = {
                readonly id: string;
                readonly name: string;
                readonly slug: string;
                readonly status: Konventix.Competition.Enums.CompetitionStatus;
                readonly eventName: string;
                readonly disciplineName: string;
                readonly stageFormat: string;
                readonly entrants: number;
                readonly maxEntrants: number | null;
                readonly startsAt: string | null;
                readonly nextStatus: Konventix.Competition.Enums.CompetitionStatus | null;
                readonly nextLabel: string | null;
            };
            export type CompetitionSlotData = {
                readonly module: string;
                readonly component: string;
                readonly props: Record<string, any>;
            };
            export type CompetitionViewerData = {
                readonly signedIn: boolean;
                readonly eligible: boolean;
                readonly enteredTeamName: string | null;
                readonly enterableTeams: Konventix.Competition.Data.TeamOptionData[];
                readonly interested: boolean;
                readonly canSubmitScore: boolean;
                readonly missingLinkedAccount: boolean;
                readonly entrantId: string | null;
                readonly unnamedTicketId: string | null;
                readonly teamInviteCode: string | null;
                readonly teamJoinUrl: string | null;
            };
            export type DeskDisputeData = {
                readonly matchId: string;
                readonly bracket: string | null;
                readonly round: number;
                readonly position: number;
                readonly disputedAt: string;
                readonly reason: string | null;
                readonly recorded: boolean;
                readonly reports: Konventix.Competition.Data.DeskReportData[];
                readonly serverReport: Konventix.Competition.Data.DeskServerReportData | null;
            };
            export type DeskEntrantData = {
                readonly id: string;
                readonly teamName: string;
                readonly seed: number | null;
                readonly state: Konventix.Competition.Enums.EntrantState;
            };
            export type DeskInboxData = {
                readonly competitionId: string;
                readonly name: string;
                readonly rooms: Konventix.Competition.Data.DeskInboxRoomData[];
                readonly canRecord: boolean;
                readonly canOpenDesk: boolean;
            };
            export type DeskInboxRoomData = {
                readonly kind: string;
                readonly subjectId: string;
                readonly roomId: string | null;
                readonly bracket: string | null;
                readonly round: number | null;
                readonly position: number | null;
                readonly state: string;
                readonly sideNames: string[];
                readonly lastLineAt: string | null;
                readonly preview: string | null;
                readonly unread: number;
                readonly lastAuthorRole: string | null;
                readonly waitingForDesk: boolean;
                readonly serverResult: Konventix.Competition.Data.DeskServerResultData | null;
            };
            export type DeskMatchData = {
                readonly id: string;
                readonly bracket: string | null;
                readonly round: number;
                readonly position: number;
                readonly state: Konventix.Competition.Enums.MatchState;
                readonly scheduledAt: string | null;
                readonly disputed: boolean;
                readonly sides: Konventix.Competition.Data.DeskSideData[];
                readonly startedAt: string | null;
                readonly sessionState: string | null;
                readonly sessionUrl: string | null;
                readonly serverPassword: string | null;
                readonly runsOnServer: boolean;
                readonly gameOpsUrl: string | null;
            };
            export type DeskPowersData = {
                readonly checkInEntrants: boolean;
                readonly recordResults: boolean;
                readonly correctResults: boolean;
                readonly manageSchedule: boolean;
                readonly chatInbox: boolean;
            };
            export type DeskReportData = {
                readonly entrantId: string;
                readonly teamName: string;
                readonly scores: (number | null)[];
                readonly proofUrl: string | null;
                readonly reportedAt: string;
            };
            export type DeskScoreEntryData = {
                readonly id: string;
                readonly entrantId: string;
                readonly teamName: string;
                readonly heat: number | null;
                readonly value: number;
                readonly note: string | null;
                readonly proofUrl: string | null;
                readonly submittedAt: string;
            };
            export type DeskServerReportData = {
                readonly scores: (number | null)[];
                readonly winnerEntrantId: string | null;
                readonly reportedAt: string;
            };
            export type DeskServerResultData = {
                readonly matchId: string;
                readonly reportId: string;
                readonly bracket: string | null;
                readonly round: number;
                readonly position: number;
                readonly scores: (number | null)[];
                readonly reportedAt: string;
                readonly escalatedAt: string;
                readonly stageName: string | null;
                readonly sides: string[];
                readonly disputed: boolean;
                readonly winnerName: string | null;
            };
            export type DeskSideData = {
                readonly position: number;
                readonly entrantId: string | null;
                readonly teamName: string | null;
                readonly score: number | null;
                readonly winner: boolean;
                readonly awaiting: boolean;
                readonly members: Konventix.Competition.Data.CheckInDeskMemberData[];
            };
            export type DeskStageData = {
                readonly id: string;
                readonly name: string;
                readonly format: string;
                readonly isLeaderboard: boolean;
                readonly generated: boolean;
                readonly hasResult: boolean;
                readonly heats: number | null;
                readonly unit: string | null;
                readonly sequence: number;
                readonly entrySource: string;
                readonly closed: boolean;
                readonly done: boolean;
                readonly grandPrix: Konventix.Competition.Data.GrandPrixDetailData | null;
                readonly swiss: Konventix.Competition.Data.DeskSwissData | null;
            };
            export type DeskStandingData = {
                readonly entrantId: string;
                readonly teamName: string;
                readonly group: string | null;
                readonly placement: number | null;
                readonly wins: number;
                readonly losses: number;
                readonly draws: number;
                readonly points: number;
                readonly tiebreaker: number | null;
                readonly advance: string | null;
                readonly score: number | null;
                readonly joinedRound: number | null;
            };
            export type DeskSwissData = {
                readonly round: number;
                readonly totalRounds: number;
                readonly canPair: boolean;
                readonly reason: string | null;
                readonly openMatches: number;
                readonly lateEntryUntil: number | null;
                readonly lateEntryOpen: boolean;
                readonly lateEntryNextRound: number | null;
                readonly lateEntryReason: string | null;
            };
            export type DisciplineData = {
                readonly kind: Konventix.Competition.Enums.DisciplineKind;
                readonly name: string;
                readonly slug: string;
                readonly teamSize: number;
                readonly avgMatchMinutes: number;
                readonly allowDraws: boolean;
                readonly gameId: string | null;
                readonly requiresLinkedProvider: Konventix.Competition.Enums.LinkedProvider | null;
                readonly gameMode: string | null;
                readonly mapPool: string[] | null;
                readonly gameServerResults: Konventix.Competition.Enums.GameServerResultMode;
            };
            export type DisciplineOptionData = {
                readonly id: string;
                readonly name: string;
                readonly brandId: string;
                readonly teamSize: number;
                readonly reportsResults: boolean;
                readonly gameServerResults: string;
            };
            export type DisciplineRowData = {
                readonly id: string;
                readonly name: string;
                readonly slug: string;
                readonly kind: Konventix.Competition.Enums.DisciplineKind;
                readonly brandName: string;
                readonly teamSize: number;
                readonly avgMatchMinutes: number;
                readonly allowDraws: boolean;
                readonly gameId: string | null;
                readonly competitions: number;
            };
            export type EnteredTeamData = {
                readonly teamId: string;
                readonly name: string;
                readonly state: Konventix.Competition.Enums.EntrantState;
                readonly members: Konventix.Competition.Data.RosterMemberData[];
            };
            export type EntrantInterestedData = {
                readonly userId: string;
                readonly displayName: string;
                readonly note: string | null;
            };
            export type EntrantRosterMemberData = {
                readonly userId: string;
                readonly displayName: string;
            };
            export type EntrantRosterRowData = {
                readonly id: string;
                readonly state: Konventix.Competition.Enums.EntrantState;
                readonly withdrawalReason: Konventix.Competition.Enums.WithdrawalReason | null;
                readonly teamId: string;
                readonly teamName: string;
                readonly inviteCode: string | null;
                readonly missing: number;
                readonly members: Konventix.Competition.Data.EntrantRosterMemberData[];
            };
            export type EventRefData = {
                readonly id: string;
                readonly slug: string;
                readonly name: string;
                readonly timezone: string | null;
            };
            export type EventTournamentsPageData = {
                readonly event: Konventix.Competition.Data.EventRefData;
                readonly competitions: Konventix.Competition.Data.TournamentCardData[];
                readonly pollSeconds: number | null;
            };
            export type GameCatalogueModeData = {
                readonly key: string;
                readonly name: string;
                readonly teamSize: number;
                readonly capabilities: Konventix.Competition.Data.ModeCapabilities;
            };
            export type GameCatalogueOptionData = {
                readonly id: string;
                readonly name: string;
                readonly engine: string;
                readonly retired: boolean;
                readonly modes: Konventix.Competition.Data.GameCatalogueModeData[];
            };
            export type GrandPrixDetailData = {
                readonly lobbySize: number;
                readonly races: number;
                readonly resultUnit: Konventix.Competition.Enums.GrandPrixResultUnit;
                readonly lobbyMode: Konventix.Competition.Enums.GrandPrixLobbyMode;
                readonly pointsTable: number[];
                readonly advancePerLobby: number;
                readonly advanceFill: number;
            };
            export type InterestedPersonData = {
                readonly username: string | null;
                readonly profileUrl: string | null;
                readonly note: string | null;
            };
            export type MatchConnectData = {
                readonly host: string;
                readonly port: number;
                readonly password: string | null;
                readonly steamUrl: string;
            };
            export type MatchHistoryRowData = {
                readonly kind: Konventix.Competition.Enums.MatchHistoryKind;
                readonly at: string | null;
                readonly teamName: string | null;
                readonly scores: (number | null)[] | null;
                readonly note: string | null;
                readonly proofUrl: string | null;
            };
            export type MatchPageData = {
                readonly event: Konventix.Competition.Data.EventRefData;
                readonly competition: Konventix.Competition.Data.CompetitionDetailData;
                readonly match: Konventix.Competition.Data.BracketMatchData;
                readonly history: Konventix.Competition.Data.MatchHistoryRowData[];
                readonly viewer: Konventix.Competition.Data.MatchViewerData;
                readonly pollSeconds: number | null;
                readonly connect: Konventix.Competition.Data.MatchConnectData | null;
                readonly gameChatBridged: boolean;
            };
            export type MatchViewerData = {
                readonly position: number | null;
                readonly ownReport: (number | null)[] | null;
                readonly opposingReport: (number | null)[] | null;
                readonly canReport: boolean;
                readonly canConfirm: boolean;
                readonly canDispute: boolean;
                readonly canStart: boolean;
                readonly entrantId: string | null;
                readonly serverReport: (number | null)[] | null;
                readonly serverReportConfirmedByYou: boolean;
                readonly canConfirmServer: boolean;
                readonly serverReportWithDesk: boolean;
                readonly serverReportWinnerName: string | null;
            };
            export type ModeCapabilities = {
                readonly automated: boolean;
                readonly reportsResults: boolean;
                readonly maps: string;
                readonly sides: number | null;
                readonly requiredAccount: string | null;
                readonly joinScheme: string | null;
            };
            export type MyCompetitionEntryData = {
                readonly competitionName: string;
                readonly status: Konventix.Competition.Enums.CompetitionStatus;
                readonly checkInRequired: boolean;
                readonly checkedIn: boolean;
                readonly competitionUrl: string;
            };
            export type MyCompetitionsCardData = {
                readonly entries: Konventix.Competition.Data.MyCompetitionEntryData[];
                readonly hasMore: boolean;
                readonly myTournamentsUrl: string;
                readonly tournamentsUrl: string;
            };
            export type MyScoreEntryData = {
                readonly competitionName: string;
                readonly teamName: string;
                readonly heat: number | null;
                readonly value: number;
                readonly state: string;
                readonly rejectionNote: string | null;
            };
            export type MyTeamData = {
                readonly id: string;
                readonly name: string;
                readonly eventId: string;
                readonly eventTimezone: string | null;
                readonly isCaptain: boolean;
                readonly inviteCode: string | null;
                readonly joinUrl: string | null;
                readonly joinQrSvg: string | null;
                readonly members: Konventix.Competition.Data.MyTeamMemberData[];
                readonly entries: Konventix.Competition.Data.MyTeamEntryData[];
            };
            export type MyTeamEntryData = {
                readonly id: string;
                readonly state: Konventix.Competition.Enums.EntrantState;
                readonly withdrawalReason: Konventix.Competition.Enums.WithdrawalReason | null;
                readonly withdrawalLabel: string | null;
                readonly competitionName: string;
                readonly competitionStatus: Konventix.Competition.Enums.CompetitionStatus | null;
                readonly checkInMode: Konventix.Competition.Enums.CheckInMode | null;
                readonly checkedInAt: string | null;
                readonly checkInOpensAt: string | null;
                readonly canCheckIn: boolean;
            };
            export type MyTeamMemberData = {
                readonly username: string | null;
                readonly profileUrl: string | null;
                readonly isYou: boolean;
            };
            export type NextGameData = {
                readonly matchId: string;
                readonly competitionName: string;
                readonly bracket: string | null;
                readonly round: number;
                readonly opponentName: string | null;
                readonly awaitingOpponent: boolean;
                readonly scheduledAt: string | null;
                readonly nudge: Konventix.Competition.Enums.NextGameNudge | null;
                readonly matchUrl: string;
                readonly connect: Konventix.Competition.Data.MatchConnectData | null;
                readonly chatUrl: string | null;
                readonly unread: boolean;
            };
            export type NextGamesCardData = {
                readonly games: Konventix.Competition.Data.NextGameData[];
                readonly hasMore: boolean;
                readonly myTournamentsUrl: string;
                readonly nextGamesUrl: string;
                readonly eventTimezone: string | null;
                readonly pollSeconds: number | null;
            };
            export type PauseData = {
                readonly label: string;
                readonly startsAt: string;
                readonly endsAt: string;
                readonly kind: Konventix.Competition.Enums.PauseKind;
                readonly slowFactor: number | null;
            };
            export type PendingConfirmationData = {
                readonly eventSlug: string | null;
                readonly competitionSlug: string;
                readonly competitionName: string;
                readonly matchId: string;
                readonly opponentName: string;
                readonly scores: (number | null)[];
            };
            export type PersonOptionData = {
                readonly userId: string;
                readonly displayName: string;
                readonly username: string;
            };
            export type PrizeData = {
                readonly id: string;
                readonly placement: string;
                readonly prize: string;
                readonly description: string | null;
                readonly imageUrl: string | null;
                readonly sponsor: Konventix.Platform.Data.SponsorDisplayData | null;
            };
            export type PrizeRowData = {
                readonly id: string;
                readonly placement: string;
                readonly prize: string;
                readonly description: string | null;
                readonly imageMediaId: string | null;
                readonly sponsorId: string | null;
            };
            export type PrizesCardCompetitionData = {
                readonly name: string;
                readonly url: string;
                readonly prizes: Konventix.Competition.Data.PrizeData[];
            };
            export type PrizesCardData = {
                readonly competitions: Konventix.Competition.Data.PrizesCardCompetitionData[];
            };
            export type PrizesPanelData = {
                readonly brandId: string;
                readonly prizes: Konventix.Competition.Data.PrizeRowData[];
                readonly sponsors: Konventix.Platform.Data.SponsorChoiceData[];
                readonly media: Konventix.Platform.Data.MediaItemData[];
            };
            export type PublicStageData = {
                readonly id: string;
                readonly name: string;
                readonly format: string;
                readonly sequence: number;
                readonly current: boolean;
                readonly started: boolean;
            };
            export type RosterMemberData = {
                readonly username: string | null;
                readonly profileUrl: string | null;
            };
            export type StageData = {
                readonly name: string;
                readonly format: string;
                readonly entrySource: Konventix.Competition.Enums.StageEntrySource;
                readonly advanceCount: number | null;
                readonly settings: Record<string, any> | null;
            };
            export type StagePlanData = {
                readonly turnaroundMinutes: number;
                readonly reserveMinutes: number;
                readonly calibrate: boolean;
                readonly plannedStartsAt: string | null;
                readonly entrantCountOverride: number | null;
                readonly leaderboardMinutes: number | null;
                readonly notes: string | null;
                readonly roundOverrides: Record<string, any>;
            };
            export type StageRowData = {
                readonly id: string;
                readonly name: string;
                readonly format: string;
                readonly sequence: number;
                readonly entrySource: string;
                readonly advanceCount: number | null;
                readonly generated: boolean;
                readonly started: boolean;
                readonly settings: Record<string, any> | null;
            };
            export type TeamMatchData = {
                readonly competitionSlug: string;
                readonly competitionName: string;
                readonly match: Konventix.Competition.Data.BracketMatchData;
            };
            export type TeamOptionData = {
                readonly id: string;
                readonly name: string;
                readonly members: number;
            };
            export type TeamPageData = {
                readonly event: Konventix.Competition.Data.EventRefData;
                readonly competition: Konventix.Competition.Data.CompetitionDetailData;
                readonly teamName: string;
                readonly members: Konventix.Competition.Data.RosterMemberData[];
                readonly matches: Konventix.Competition.Data.TeamMatchData[];
                readonly pollSeconds: number | null;
            };
            export type TournamentCardData = {
                readonly slug: string;
                readonly name: string;
                readonly disciplineName: string;
                readonly format: string | null;
                readonly teamSize: number;
                readonly status: Konventix.Competition.Enums.CompetitionStatus;
                readonly entrants: number;
                readonly maxEntrants: number | null;
                readonly startsAt: string | null;
                readonly sponsors: Konventix.Platform.Data.SponsorDisplayData[];
                readonly moreSponsors: number;
                readonly hasPrizes: boolean;
            };
            export type TournamentDeskData = {
                readonly competitionId: string;
                readonly name: string;
                readonly status: Konventix.Competition.Enums.CompetitionStatus;
                readonly startsAt: string | null;
                readonly checkInMode: Konventix.Competition.Enums.CheckInMode;
                readonly resultSubmissionMode: Konventix.Competition.Enums.ResultSubmissionMode;
                readonly checkedIn: number;
                readonly stage: Konventix.Competition.Data.DeskStageData | null;
                readonly field: Konventix.Competition.Data.DeskEntrantData[];
                readonly matches: Konventix.Competition.Data.DeskMatchData[];
                readonly disputes: Konventix.Competition.Data.DeskDisputeData[];
                readonly standings: Konventix.Competition.Data.DeskStandingData[];
                readonly queue: Konventix.Competition.Data.DeskScoreEntryData[];
                readonly powers: Konventix.Competition.Data.DeskPowersData;
                readonly stages: Konventix.Competition.Data.DeskStageData[];
                readonly serverResults: Konventix.Competition.Data.DeskServerResultData[];
            };
            export type UnnamedTicketData = {
                readonly admissionId: string;
                readonly eventName: string;
            };
            namespace Blocks {
                export type CompetitionBlockCompetitionOptionData = {
                    readonly id: string;
                    readonly name: string;
                    readonly eventId: string;
                    readonly eventName: string | null;
                    readonly status: Konventix.Competition.Enums.CompetitionStatus;
                    readonly listed: boolean;
                };
                export type CompetitionBlockEventOptionData = {
                    readonly id: string;
                    readonly name: string;
                    readonly listed: boolean;
                    readonly competitions: number;
                };
                export type CompetitionBlockOptionsData = {
                    readonly events: Konventix.Competition.Data.Blocks.CompetitionBlockEventOptionData[];
                    readonly competitions: Konventix.Competition.Data.Blocks.CompetitionBlockCompetitionOptionData[];
                };
                export type CompetitionCardData = {
                    readonly slug: string;
                    readonly name: string;
                    readonly url: string;
                    readonly disciplineName: string;
                    readonly teamSize: number;
                    readonly format: string | null;
                    readonly state: Konventix.Competition.Enums.SignupState;
                    readonly entrants: number;
                    readonly maxEntrants: number | null;
                    readonly signupOpensAt: string | null;
                    readonly signupClosesAt: string | null;
                    readonly startsAt: string | null;
                };
                export type CompetitionCountdownBlockData = {
                    readonly competitionId: string;
                    readonly label: string | null;
                };
                export type CompetitionCountdownBlockResolvedData = {
                    readonly found: boolean;
                    readonly label: string | null;
                    readonly eventName: string | null;
                    readonly timezone: string | null;
                    readonly competition: Konventix.Competition.Data.Blocks.CompetitionCardData | null;
                };
                export type CompetitionListBlockData = {
                    readonly eventId: string;
                    readonly heading: string | null;
                };
                export type CompetitionListBlockResolvedData = {
                    readonly found: boolean;
                    readonly heading: string | null;
                    readonly eventName: string | null;
                    readonly eventUrl: string | null;
                    readonly timezone: string | null;
                    readonly competitions: Konventix.Competition.Data.Blocks.CompetitionCardData[];
                };
                export type CompetitionParticipantsBlockData = {
                    readonly competitionId: string;
                    readonly heading: string | null;
                    readonly showMembers: boolean;
                };
                export type CompetitionParticipantsBlockResolvedData = {
                    readonly found: boolean;
                    readonly heading: string | null;
                    readonly competitionName: string | null;
                    readonly competitionUrl: string | null;
                    readonly teamSize: number;
                    readonly entrants: number;
                    readonly maxEntrants: number | null;
                    readonly showMembers: boolean;
                    readonly teams: Konventix.Competition.Data.Blocks.ParticipantTeamData[];
                    readonly more: number;
                };
                export type CompetitionPrizesBlockData = {
                    readonly competitionId: string;
                    readonly heading: string | null;
                    readonly showSponsors: boolean;
                };
                export type CompetitionPrizesBlockResolvedData = {
                    readonly heading: string | null;
                    readonly competitionName: string | null;
                    readonly competitionUrl: string | null;
                    readonly prizes: Konventix.Competition.Data.PrizeData[];
                    readonly sponsors: Konventix.Platform.Data.SponsorDisplayData[];
                };
                export type CompetitionWidgetBlockData = {
                    readonly competitionId: string;
                    readonly heading: string | null;
                };
                export type CompetitionWidgetBlockResolvedData = {
                    readonly found: boolean;
                    readonly heading: string | null;
                    readonly eventName: string | null;
                    readonly timezone: string | null;
                    readonly competition: Konventix.Competition.Data.Blocks.CompetitionCardData | null;
                };
                export type ParticipantTeamData = {
                    readonly name: string;
                    readonly incomplete: boolean;
                    readonly members: Konventix.Competition.Data.RosterMemberData[];
                };
            }
        }
        namespace Enums {
            export type BlockStatus =
                'not_started' | 'running' | 'stalled' | 'done';
            export type CheckInMode = 'none' | 'self_service' | 'desk';
            export type CompetitionPriority = 'high' | 'normal' | 'low';
            export type CompetitionStatus =
                | 'draft'
                | 'published'
                | 'signup_closed'
                | 'running'
                | 'finished'
                | 'cancelled';
            export type DisciplineKind =
                'video_game' | 'tabletop' | 'quiz' | 'judged';
            export type EntrantState =
                | 'incomplete'
                | 'registered'
                | 'checked_in'
                | 'withdrawn'
                | 'disqualified';
            export type GameServerResultMode =
                'automatic' | 'sides_confirm' | 'desk_confirm' | 'off';
            export type GrandPrixLobbyDraw = 'seeded' | 'random' | 'standings';
            export type GrandPrixLobbyMode = 'fixed' | 'reshuffled';
            export type GrandPrixResultUnit = 'placement' | 'cup_points';
            export type LeaderboardAggregate = 'best' | 'sum' | 'average';
            export type LeaderboardDirection = 'higher' | 'lower';
            export type LinkedProvider = 'steam' | 'discord';
            export type MatchCancellationReason =
                'redrawn' | 'side_removed' | 'voided' | 'cancelled';
            export type MatchHistoryKind =
                | 'scheduled'
                | 'rescheduled'
                | 'started'
                | 'checked_in'
                | 'reported'
                | 'confirmed'
                | 'disputed'
                | 'resolved'
                | 'recorded'
                | 'corrected'
                | 'voided_by_correction'
                | 'cancelled'
                | 'session_live'
                | 'session_failed'
                | 'server_result_pending'
                | 'server_result_confirmed'
                | 'server_result_escalated'
                | 'server_result_rejected'
                | 'session_result';
            export type MatchState =
                'pending' | 'scheduled' | 'live' | 'finished' | 'cancelled';
            export type NextGameNudge =
                | 'disputed'
                | 'confirm'
                | 'awaiting_confirmation'
                | 'report'
                | 'due';
            export type PauseKind = 'stop' | 'slow';
            export type Permission =
                | 'competition.view-competitions'
                | 'competition.manage-disciplines'
                | 'competition.manage-competitions'
                | 'competition.manage-entrants'
                | 'competition.check-in-entrants'
                | 'competition.manage-schedule'
                | 'competition.record-results'
                | 'competition.correct-results'
                | 'competition.view-entrant-contacts';
            export type ProofPolicy = 'none' | 'optional' | 'required';
            export type ReportSource = 'participant' | 'game_server';
            export type ResultSubmissionMode = 'desk_only' | 'participants';
            export type SignupState =
                | 'upcoming'
                | 'open'
                | 'full'
                | 'closed'
                | 'running'
                | 'finished'
                | 'cancelled';
            export type SlackState =
                'ahead' | 'on_track' | 'behind' | 'critical';
            export type StageEntrySource = 'signup' | 'previous_stage';
            export type StageFormat =
                | 'single_elimination'
                | 'double_elimination'
                | 'round_robin'
                | 'group_stage'
                | 'swiss'
                | 'grand_prix'
                | 'leaderboard';
            export type TeamRole = 'captain' | 'member';
            export type WithdrawalReason =
                | 'incomplete_roster'
                | 'captain_withdrew'
                | 'organizer_withdrew'
                | 'disqualified'
                | 'ticket_lost';
        }
    }
}
