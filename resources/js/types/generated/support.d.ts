declare namespace Konventix {
    namespace Support {
        namespace Data {
            export type EscalationGroupData = {
                readonly id: string;
                readonly name: string;
                readonly members: Konventix.Support.Data.EscalationMemberData[];
            };
            export type EscalationGroupInputData = {
                readonly name: string;
                readonly userIds: string[];
            };
            export type EscalationMemberData = {
                readonly id: string;
                readonly name: string | null;
                readonly email: string | null;
                readonly lacksAccess: string[];
            };
            export type EscalationRoleData = {
                readonly key: string;
                readonly label: string;
                readonly presentOn: string[];
                readonly missingOn: string[];
                readonly lacksAccess: string[];
                readonly holderCount: number;
            };
            export type EscalationStageData = {
                readonly position: number;
                readonly delayMinutes: number;
                readonly pauseAtNight: boolean;
                readonly members: Konventix.Support.Data.EscalationMemberData[];
                readonly groupIds: string[];
                readonly roleKeys: string[];
            };
            export type EscalationStageInputData = {
                readonly delayMinutes: number;
                readonly pauseAtNight: boolean;
                readonly userIds: string[];
                readonly groupIds: string[] | null;
                readonly roleKeys: string[] | null;
            };
            export type EscalationStagesInputData = {
                readonly stages: Konventix.Support.Data.EscalationStageInputData[];
            };
            export type KnownIssueData = {
                readonly id: string;
                readonly notice: string;
            };
            export type SupportAssigneeInputData = {
                readonly assignedToUserId: string | null;
            };
            export type SupportAssigneeOptionData = {
                readonly id: string;
                readonly name: string | null;
                readonly email: string | null;
            };
            export type SupportClientContextData = {
                readonly pageCorrelationId: string | null;
                readonly url: string | null;
                readonly previousUrl: string | null;
                readonly previousCorrelationId: string | null;
                readonly recentVisits: Konventix.Support.Data.SupportVisitData[];
                readonly viewport: Konventix.Support.Data.SupportViewportData | null;
                readonly clientSentAt: string | null;
                readonly lastClientError: string | null;
            };
            export type SupportContextData = {
                readonly pageCorrelationId: string | null;
                readonly submitCorrelationId: string | null;
                readonly url: string | null;
                readonly route: string | null;
                readonly previousUrl: string | null;
                readonly previousCorrelationId: string | null;
                readonly recentVisits: Konventix.Support.Data.SupportVisitData[];
                readonly release: string | null;
                readonly commit: string | null;
                readonly brand: string | null;
                readonly event: string | null;
                readonly userId: string | null;
                readonly locale: string | null;
                readonly timezone: string | null;
                readonly userAgent: string | null;
                readonly viewport: Konventix.Support.Data.SupportViewportData | null;
                readonly clientSentAt: string | null;
                readonly receivedAt: string | null;
                readonly lastClientError: string | null;
            };
            export type SupportEscalationPersonData = {
                readonly id: string;
                readonly name: string | null;
            };
            export type SupportEscalationRowData = {
                readonly stagePosition: number;
                readonly escalatedAt: string;
                readonly notified: Konventix.Support.Data.SupportEscalationPersonData[];
                readonly skipped: Konventix.Support.Data.SupportEscalationPersonData[];
            };
            export type SupportExternalReferenceInputData = {
                readonly externalReference: string | null;
            };
            export type SupportInboxRowData = {
                readonly id: string;
                readonly reference: string;
                readonly categories: Konventix.Support.Enums.SupportCategory[];
                readonly state: Konventix.Support.Enums.SupportRequestState;
                readonly brandLabel: string;
                readonly release: string | null;
                readonly reporterLabel: string;
                readonly assignedToUserId: string | null;
                readonly assignedToName: string | null;
                readonly isKnownIssue: boolean;
                readonly createdAt: string | null;
            };
            export type SupportKnownIssueInputData = {
                readonly isKnownIssue: boolean;
                readonly knownIssueNotice: string | null;
            };
            export type SupportLinkReissueInputData = {
                readonly reference: string;
            };
            export type SupportMessageInputData = {
                readonly visibility: Konventix.Support.Enums.MessageVisibility;
                readonly body: string;
            };
            export type SupportMyRequestRowData = {
                readonly id: string;
                readonly reference: string;
                readonly categories: Konventix.Support.Enums.SupportCategory[];
                readonly state: Konventix.Support.Enums.SupportRequestState;
                readonly createdAt: string | null;
                readonly lastUpdateAt: string | null;
            };
            export type SupportReplyInputData = {
                readonly body: string;
            };
            export type SupportReporterRequestData = {
                readonly id: string;
                readonly reference: string;
                readonly categories: Konventix.Support.Enums.SupportCategory[];
                readonly message: string;
                readonly state: Konventix.Support.Enums.SupportRequestState;
                readonly context: Konventix.Support.Data.SupportContextData;
                readonly messages: Konventix.Support.Data.SupportRequestMessageData[];
                readonly canReply: boolean;
                readonly createdAt: string | null;
                readonly closedAt: string | null;
            };
            export type SupportRequestData = {
                readonly id: string;
                readonly reference: string;
                readonly filedOnBrandId: string | null;
                readonly categories: Konventix.Support.Enums.SupportCategory[];
                readonly message: string;
                readonly state: Konventix.Support.Enums.SupportRequestState;
                readonly isKnownIssue: boolean;
                readonly knownIssueNotice: string | null;
                readonly externalReference: string | null;
                readonly assignedToUserId: string | null;
                readonly reporterLabel: string;
                readonly contactConsent: boolean;
                readonly context: Konventix.Support.Data.SupportContextData;
                readonly messages: Konventix.Support.Data.SupportRequestMessageData[];
                readonly seenAt: string | null;
                readonly closedAt: string | null;
                readonly createdAt: string | null;
            };
            export type SupportRequestDetailData = {
                readonly request: Konventix.Support.Data.SupportRequestData;
                readonly brandLabel: string;
                readonly reporterContact: string | null;
                readonly allowedNext: Konventix.Support.Enums.SupportRequestState[];
                readonly pageLogsUrl: string | null;
                readonly submitLogsUrl: string | null;
                readonly escalations: Konventix.Support.Data.SupportEscalationRowData[];
                readonly nextEscalationAt: string | null;
                readonly assignedToName: string | null;
                readonly escalationTimezone: string;
            };
            export type SupportRequestInputData = {
                readonly categories: string[];
                readonly message: string;
                readonly email: string | null;
                readonly contactConsent: boolean;
                readonly context: Konventix.Support.Data.SupportClientContextData;
                readonly honeypot: string | null;
            };
            export type SupportRequestMessageData = {
                readonly id: string;
                readonly authorUserId: string | null;
                readonly isFromReporter: boolean;
                readonly visibility: Konventix.Support.Enums.MessageVisibility;
                readonly body: string;
                readonly createdAt: string | null;
            };
            export type SupportStateInputData = {
                readonly state: Konventix.Support.Enums.SupportRequestState;
            };
            export type SupportViewportData = {
                readonly width: number;
                readonly height: number;
                readonly dpr: number;
            };
            export type SupportVisitData = {
                readonly url: string;
                readonly correlationId: string | null;
                readonly at: string | null;
            };
        }
        namespace Enums {
            export type MessageVisibility = 'external' | 'internal';
            export type Permission =
                | 'support.view-requests'
                | 'support.triage-requests'
                | 'support.view-reporter-contact'
                | 'support.manage-escalation';
            export type SupportCategory =
                | 'purchase_affected'
                | 'visibility'
                | 'function'
                | 'display'
                | 'suggestion';
            export type SupportRequestState =
                'received' | 'seen' | 'in_progress' | 'resolved' | 'wont_fix';
        }
    }
}
