declare namespace Konventix {
    namespace Community {
        namespace Data {
            export type BlockProfileData = {
                readonly username: string;
                readonly reason: string;
            };
            export type BlockableBrandData = {
                readonly id: string;
                readonly name: string;
            };
            export type HiddenProfileData = {
                readonly id: string;
                readonly brandId: string;
                readonly brandName: string;
                readonly username: string;
                readonly displayName: string;
                readonly hiddenAt: string;
                readonly hiddenReason: string | null;
            };
            export type ModerationLineData = {
                readonly id: string;
                readonly authorUserId: string | null;
                readonly authorDisplayName: string | null;
                readonly username: string | null;
                readonly body: string;
                readonly postedAt: string;
                readonly removedAt: string | null;
                readonly removedReason: string | null;
            };
            export type ModerationMuteData = {
                readonly userId: string;
                readonly displayName: string | null;
                readonly username: string | null;
                readonly reason: string;
                readonly expiresAt: string | null;
                readonly mutedAt: string;
            };
            export type ModerationRoomData = {
                readonly id: string;
                readonly lockedAt: string | null;
                readonly lockedReason: string | null;
                readonly closedAt: string | null;
            };
            export type MuteData = {
                readonly reason: string;
                readonly minutes: number | null;
            };
            export type PostMessageData = {
                readonly body: string;
            };
            export type RoomHeartbeatData = {
                readonly leave: boolean;
                readonly presence: Konventix.Community.Data.ShoutboxPresenceData[];
                readonly hub: Konventix.Community.Data.ShoutboxPresenceData[];
                readonly state: Konventix.Community.Data.RoomLiveStateData | null;
            };
            export type RoomLinesData = {
                readonly roomId: string;
                readonly lockedAt: string | null;
                readonly lockedReason: string | null;
                readonly closedAt: string | null;
                readonly lines: Array<
                    | Konventix.Community.Data.ShoutboxLineData
                    | Konventix.Community.Data.ShoutboxTombstoneData
                >;
                readonly hasMore: boolean;
                readonly removed: Konventix.Community.Data.ShoutboxTombstoneData[];
                readonly syncedAt: string;
            };
            export type RoomLiveStateData = {
                readonly notice: string | null;
                readonly mute: string | null;
                readonly retryAfterSeconds: number | null;
            };
            export type RoomSnapshotData = {
                readonly roomId: string;
                readonly channel: string;
                readonly kind: Konventix.Platform.Rooms.RoomSubjectKind;
                readonly lines: Array<
                    | Konventix.Community.Data.ShoutboxLineData
                    | Konventix.Community.Data.ShoutboxTombstoneData
                >;
                readonly hasOlder: boolean;
                readonly notice: string | null;
                readonly mute: string | null;
                readonly retryAfterSeconds: number | null;
                readonly maxLength: number;
                readonly syncedAt: string;
                readonly canWrite: boolean;
                readonly canModerate: boolean;
                readonly readOnlyReason: Konventix.Community.Enums.RoomReadOnlyReason | null;
                readonly presence: Konventix.Community.Data.ShoutboxPresenceData[];
                readonly viewerRole: string | null;
                readonly lastReadMessageId: string | null;
            };
            export type ShoutboxCardData = {
                readonly wall: Konventix.Community.Data.ShoutboxWallData;
                readonly roomUrl: string;
                readonly messagesUrl: string;
                readonly postUrl: string;
                readonly presenceUrl: string;
            };
            export type ShoutboxFeedData = {
                readonly lines: Array<
                    | Konventix.Community.Data.ShoutboxLineData
                    | Konventix.Community.Data.ShoutboxTombstoneData
                >;
                readonly hasMore: boolean;
                readonly removed: Konventix.Community.Data.ShoutboxTombstoneData[];
                readonly syncedAt: string;
            };
            export type ShoutboxLineData = {
                readonly id: string;
                readonly roomId: string;
                readonly authorUserId: string | null;
                readonly authorUsername: string | null;
                readonly body: string | null;
                readonly postedAt: string;
                readonly source:
                    Konventix.Community.Enums.MessageSource | undefined;
                readonly authorRole: undefined | string | null;
                readonly authorLabel: undefined | string | null;
                readonly systemKind: undefined | string | null;
                readonly params: Record<string, unknown> | null;
                readonly authorDisplayName: undefined | string | null;
            };
            export type ShoutboxModerationData = {
                readonly eventId: string;
                readonly room: Konventix.Community.Data.ModerationRoomData | null;
                readonly mutes: Konventix.Community.Data.ModerationMuteData[];
                readonly lines: Konventix.Community.Data.ModerationLineData[];
                readonly moderationUrl: string;
                readonly muteReasonMaxLength: number;
            };
            export type ShoutboxPresenceData = {
                readonly username: string | null;
                readonly status: Konventix.Community.Enums.ConnectionStatus;
                readonly checkedIn: boolean;
                readonly ref: string;
                readonly displayName: undefined | string | null;
            };
            export type ShoutboxRoomData = {
                readonly eventName: string | null;
                readonly wall: Konventix.Community.Data.ShoutboxWallData;
                readonly presence: Konventix.Community.Data.ShoutboxPresenceData[];
            };
            export type ShoutboxTombstoneData = {
                readonly id: string;
                readonly roomId: string;
                readonly removedAt: string;
            };
            export type ShoutboxWallData = {
                readonly roomId: string;
                readonly lines: Array<
                    | Konventix.Community.Data.ShoutboxLineData
                    | Konventix.Community.Data.ShoutboxTombstoneData
                >;
                readonly hasOlder: boolean;
                readonly notice: string | null;
                readonly mute: string | null;
                readonly retryAfterSeconds: number | null;
                readonly maxLength: number;
                readonly syncedAt: string;
            };
        }
        namespace Enums {
            export type ConnectStatus =
                'pending' | 'accepted' | 'declined' | 'withdrawn' | 'blocked';
            export type ConnectionStatus = 'online' | 'away' | 'offline';
            export type MessageSource = 'web' | 'game' | 'system';
            export type Permission = 'community.moderate-community';
            export type PresenceScope = 'room' | 'hub';
            export type RoomReadOnlyReason = 'closed' | 'locked' | 'read_only';
            export type RoomTransition =
                'locked' | 'unlocked' | 'closed' | 'reopened';
            export type ShoutboxRefusal =
                | 'room_locked'
                | 'room_closed'
                | 'muted'
                | 'message_empty'
                | 'message_too_long'
                | 'too_many_messages'
                | 'read_only';
        }
    }
}
