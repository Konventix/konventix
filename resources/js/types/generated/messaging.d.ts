declare namespace Konventix {
    namespace Messaging {
        namespace Data {
            export type BounceMailboxFormData = {
                address: string | null;
                verp: boolean | null;
                imapHost: string | null;
                imapPort: number | null;
                imapEncryption: string | null;
                imapUsername: string | null;
                imapPassword: string | null;
                imapFolder: string | null;
            };
            export type BounceMailboxTestData = {
                readonly ok: boolean;
                readonly message: string;
            };
            export type BrandMailIdentityData = {
                readonly brandId: string;
                readonly brandName: string;
                readonly logoUrl: string | null;
                readonly logoAlt: string | null;
                readonly accentColor: string;
                readonly accentTextColor: string;
                readonly sellerLine: string;
                readonly imprintUrl: string | null;
                readonly privacyUrl: string | null;
            };
            export type ChainMemberData = {
                readonly id: string;
                readonly name: string | null;
                readonly email: string | null;
                readonly username: string | null;
                readonly lacksAccess: string[];
            };
            export type ChainRoleData = {
                readonly key: string;
                readonly label: string;
                readonly presentOn: string[];
                readonly missingOn: string[];
                readonly lacksAccess: string[];
                readonly holderCount: number;
            };
            export type ChainStageData = {
                readonly position: number;
                readonly delayMinutes: number;
                readonly pauseAtNight: boolean;
                readonly members: Konventix.Messaging.Data.ChainMemberData[];
                readonly groupIds: string[];
                readonly roleKeys: string[];
                readonly brandIds: string[] | null;
                readonly includesOnCall: boolean;
            };
            export type ChainStageInputData = {
                readonly delayMinutes: number;
                readonly pauseAtNight: boolean;
                readonly userIds: string[];
                readonly groupIds: string[] | null;
                readonly roleKeys: string[] | null;
                readonly brandIds: string[] | null;
                readonly includesOnCall: boolean;
            };
            export type DefaultChainStageData = {
                readonly position: number;
                readonly delayMinutes: number;
                readonly pauseAtNight: boolean;
                readonly targets: string[];
                readonly brandOnly: boolean;
            };
            export type MailBounceRowData = {
                readonly id: string;
                readonly messageId: string;
                readonly address: string;
                readonly kind: string;
                readonly statusCode: string | null;
                readonly diagnostic: string | null;
                readonly receivedAt: string;
                readonly suppression: string | null;
            };
            export type MailQuotaBudgetData = {
                readonly key: string;
                readonly label: string;
                readonly shared: boolean;
                readonly brandNames: string[];
                readonly hourUsed: number;
                readonly hourLimit: number;
                readonly dayUsed: number;
                readonly dayLimit: number;
                readonly timezone: string;
            };
            export type MailQuotaCardData = {
                readonly budgets: Konventix.Messaging.Data.MailQuotaBudgetData[];
            };
            export type MailSettingsBrandRowData = {
                readonly id: string;
                readonly name: string;
                readonly fromName: string | null;
                readonly fromAddress: string | null;
                readonly timezone: string | null;
                readonly customTransport: boolean;
                readonly mailQuotaPerHour: number | null;
                readonly mailQuotaPerDay: number | null;
            };
            export type MailSettingsData = {
                fromName: string;
                fromAddress: string;
                replyTo: string | null;
                timezone: string | null;
                useCustomTransport: boolean;
                smtpHost: string | null;
                smtpPort: number | null;
                smtpUsername: string | null;
                smtpPassword: string | null;
                smtpScheme: string | null;
                mailQuotaPerHour: number | null;
                mailQuotaPerDay: number | null;
                useBounceMailbox: boolean;
                bounce: Konventix.Messaging.Data.BounceMailboxFormData | null;
            };
            export type MailWaveSummaryData = {
                readonly sent: number;
                readonly queued: number;
                readonly held: number;
                readonly failed: number;
                readonly suppressed: number;
                readonly skipped: number;
                readonly withheld: number;
                readonly total: number;
                readonly expectedDoneAt: string | null;
            };
            export type MailsSentBrandData = {
                readonly brandId: string;
                readonly brandName: string;
                readonly sent: number;
            };
            export type MailsSentCardData = {
                readonly timezone: string;
                readonly bucket: string;
                readonly buckets: string[];
                readonly total: number;
                readonly series: Konventix.Messaging.Data.MailsSentSeriesData[];
                readonly breakdown: Konventix.Messaging.Data.MailsSentBrandData[];
                readonly budgets: Konventix.Messaging.Data.MailQuotaBudgetData[];
            };
            export type MailsSentSeriesData = {
                readonly brandId: string;
                readonly brandName: string;
                readonly values: number[];
            };
            export type MessageLogDetailData = {
                readonly id: string;
                readonly brandName: string;
                readonly recipientEmail: string;
                readonly recipientId: string | null;
                readonly templateKey: string;
                readonly channel: Konventix.Messaging.Enums.Channel;
                readonly status: Konventix.Messaging.Enums.MessageStatus;
                readonly queuedAt: string;
                readonly sentAt: string | null;
                readonly failedAt: string | null;
                readonly lastError: string | null;
                readonly resentFromId: string | null;
                readonly payload: Record<string, any> | null;
                readonly renderedSubject: string | null;
                readonly renderedBody: string | null;
                readonly bodyRedacted: boolean;
                readonly attachments: string[];
                readonly attempts: number;
                readonly topicKey: string | null;
                readonly urgent: boolean;
                readonly providerMessageId: string | null;
                readonly resends: Konventix.Messaging.Data.MessageResendRowData[];
                readonly correlationKey: string | null;
                readonly statusReason: string | null;
                readonly recipientName: string | null;
                readonly recipientUsername: string | null;
                readonly recipientUrl: string | null;
                readonly bounces: Konventix.Messaging.Data.MailBounceRowData[];
                readonly canOpenSuppressionList: boolean;
            };
            export type MessageLogRowData = {
                readonly id: string;
                readonly brandName: string;
                readonly recipientEmail: string;
                readonly recipientId: string | null;
                readonly templateKey: string;
                readonly channel: Konventix.Messaging.Enums.Channel;
                readonly status: Konventix.Messaging.Enums.MessageStatus;
                readonly queuedAt: string;
                readonly sentAt: string | null;
                readonly failedAt: string | null;
                readonly lastError: string | null;
                readonly resentFromId: string | null;
                readonly correlationKey: string | null;
                readonly statusReason: string | null;
                readonly recipientUsername: string | null;
            };
            export type MessageResendRowData = {
                readonly id: string;
                readonly queuedAt: string;
                readonly status: Konventix.Messaging.Enums.MessageStatus;
            };
            export type NoticeChainInputData = {
                readonly delivery: Konventix.Messaging.Notices.NoticeDelivery;
                readonly stages: Konventix.Messaging.Data.ChainStageInputData[];
            };
            export type NoticeGroupData = {
                readonly id: string;
                readonly name: string;
                readonly members: Konventix.Messaging.Data.ChainMemberData[];
            };
            export type NoticeGroupInputData = {
                readonly name: string;
                readonly userIds: string[];
            };
            export type NoticeStageRunData = {
                readonly position: number;
                readonly reachedAt: string;
                readonly notified: string[];
                readonly skipped: string[];
                readonly onCallGap: boolean;
            };
            export type NoticeStateData = {
                readonly id: string;
                readonly acknowledgedAt: string | null;
                readonly acknowledgedBy: string | null;
                readonly canAcknowledge: boolean;
            };
            export type NoticeTimelineData = {
                readonly id: string;
                readonly type: string;
                readonly typeLabel: string;
                readonly delivery: Konventix.Messaging.Notices.NoticeDelivery;
                readonly raisedAt: string;
                readonly stages: Konventix.Messaging.Data.NoticeStageRunData[];
                readonly nextStageAt: string | null;
                readonly state: Konventix.Messaging.Data.NoticeStateData;
            };
            export type NoticeTypeOptionData = {
                readonly key: string;
                readonly label: string;
                readonly delivery: Konventix.Messaging.Notices.NoticeDelivery;
                readonly configured: boolean;
            };
            export type NotificationChannelData = {
                readonly channel: string;
                readonly enabled: boolean;
            };
            export type NotificationData = {
                readonly id: string;
                readonly topicKey: string | null;
                readonly title: string;
                readonly body: string;
                readonly url: string | null;
                readonly readAt: string | null;
                readonly archivedAt: string | null;
                readonly createdAt: string;
                readonly notice: Konventix.Messaging.Data.NoticeStateData | null;
            };
            export type NotificationTopicData = {
                readonly key: string;
                readonly label: string;
                readonly suppressible: boolean;
                readonly channels: Konventix.Messaging.Data.NotificationChannelData[];
            };
            export type OnCallGapData = {
                readonly startsAt: string;
                readonly endsAt: string;
            };
            export type OnCallLimitsData = {
                readonly maxSlots: number;
                readonly maxPeople: number;
            };
            export type OnCallOverrideData = {
                readonly id: string;
                readonly startsAt: string;
                readonly endsAt: string;
                readonly member: Konventix.Messaging.Data.ChainMemberData | null;
                readonly note: string | null;
                readonly active: boolean;
            };
            export type OnCallOverrideInputData = {
                readonly startsAt: string;
                readonly endsAt: string;
                readonly userIds: string[];
                readonly note: string | null;
            };
            export type OnCallPatternInputData = {
                readonly slots: Konventix.Messaging.Data.OnCallSlotInputData[];
            };
            export type OnCallSlotData = {
                readonly weekday: number;
                readonly startsAt: string;
                readonly endsAt: string;
                readonly members: Konventix.Messaging.Data.ChainMemberData[];
            };
            export type OnCallSlotInputData = {
                readonly weekday: number;
                readonly startsAt: string;
                readonly endsAt: string;
                readonly userIds: string[];
            };
            export type OnCallStatusData = {
                readonly members: Konventix.Messaging.Data.ChainMemberData[];
                readonly overridden: boolean;
                readonly asOf: string;
            };
            export type OperatorBounceMailboxData = {
                readonly address: string | null;
                readonly verp: boolean | null;
                readonly imapHost: string | null;
                readonly imapPort: number | null;
                readonly imapEncryption: string | null;
                readonly imapUsername: string | null;
                readonly imapFolder: string | null;
                readonly hasDatabasePassword: boolean;
                readonly sources: Record<string, string>;
                readonly defaults: Record<
                    string,
                    string | number | boolean | null
                >;
                readonly configured: boolean;
            };
            export type SaveTemplateOverrideData = {
                readonly locale: string;
                readonly subject: string;
                readonly body: string;
            };
            export type SuppressionRowData = {
                readonly id: string;
                readonly email: string;
                readonly brandName: string;
                readonly reasonCode: string;
                readonly bounceMessageId: string | null;
                readonly suppressedAt: string;
                readonly liftedAt: string | null;
            };
            export type TemplateEditData = {
                readonly key: string;
                readonly module: string;
                readonly locales: string[];
                readonly defaultLocale: string;
                readonly defaults: Record<
                    string,
                    {
                        subject: string;
                        body: string;
                    }
                >;
                readonly overrides: Record<
                    string,
                    {
                        subject: string;
                        body: string;
                    } | null
                >;
                readonly sample: Record<string, any>;
                readonly brandId: string;
                readonly brandName: string;
            };
            export type TemplatePreviewData = {
                readonly subject: string;
                readonly body: string;
                readonly locale: string;
            };
            export type TemplateSummaryData = {
                readonly key: string;
                readonly module: string;
                readonly locales: string[];
                readonly defaultLocale: string;
                readonly overriddenLocales: string[];
            };
        }
        namespace Enums {
            export type Channel = 'mail' | 'in_app' | 'push';
            export type MessageStatus =
                | 'queued'
                | 'held'
                | 'sent'
                | 'failed'
                | 'suppressed'
                | 'skipped'
                | 'withheld'
                | 'bounced';
            export type Permission =
                | 'messaging.view-message-log'
                | 'messaging.view-message-content'
                | 'messaging.resend-message'
                | 'messaging.manage-message-templates'
                | 'messaging.manage-sender-identity'
                | 'messaging.manage-suppression-list'
                | 'messaging.manage-notice-chains';
            export type SettingSource = 'database' | 'environment' | 'none';
            export type TopicAudience = 'participant' | 'operator';
        }
        namespace Notices {
            export type NoticeDelivery =
                'chain' | 'daily_summary' | 'in_app_only' | 'off';
        }
    }
}
