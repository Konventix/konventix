declare namespace Konventix {
    namespace Content {
        namespace Data {
            export type AnnouncementItemData = {
                readonly title: string;
                readonly teaser: string | null;
                readonly url: string;
                readonly publishedAt: string;
            };
            export type AnnouncementsCardData = {
                readonly entries: Konventix.Content.Data.AnnouncementItemData[];
                readonly newsUrl: string;
            };
            export type ContentEntryData = {
                readonly type: Konventix.Content.Enums.ContentType;
                readonly title: string;
                readonly slug: string;
                readonly audience: Konventix.Content.Enums.Audience;
                readonly commentsEnabled: boolean;
                readonly teaser: string | null;
                readonly body: string | null;
                readonly urgency: Konventix.Content.Enums.Urgency | null;
                readonly eventId: string | null;
                readonly mailFullText: boolean;
                readonly notificationAudience: Konventix.Content.Enums.NotificationAudience;
            };
            export type ContentEntryRowData = {
                readonly id: string;
                readonly brandName: string;
                readonly title: string;
                readonly slug: string;
                readonly authorName: string | null;
                readonly authorUsername: string | null;
                readonly type: Konventix.Content.Enums.ContentType;
                readonly state: Konventix.Content.Enums.PublicationState;
                readonly publishedAt: string | null;
                readonly updatedAt: string | null;
                readonly publicUrl: string | null;
            };
            export type LatestNewsBlockData = {
                readonly heading: string | null;
                readonly limit: number;
            };
            export type LatestNewsEntryData = {
                readonly id: string;
                readonly slug: string;
                readonly title: string;
                readonly teaser: string | null;
                readonly published_at: string | null;
            };
            export type PublicEntryData = {
                readonly id: string;
                readonly slug: string;
                readonly type: Konventix.Content.Enums.ContentType;
                readonly title: string;
                readonly teaser: string | null;
                readonly body: string | null;
                readonly urgency: Konventix.Content.Enums.Urgency | null;
                readonly authorUsername: string | null;
                readonly authorProfileUrl: string | null;
                readonly publishedAt: string | null;
                readonly commentsEnabled: boolean;
            };
        }
        namespace Enums {
            export type Audience = 'everyone' | 'logged-in';
            export type ContentType = 'news' | 'page' | 'announcement';
            export type NotificationAudience =
                'members' | 'registered' | 'admitted';
            export type Permission =
                | 'content.view-entries'
                | 'content.manage-entries'
                | 'content.publish-entries';
            export type PublicationState =
                | 'draft'
                | 'scheduled'
                | 'published'
                | 'unpublished'
                | 'archived';
            export type Urgency = 'normal' | 'urgent';
        }
    }
}
