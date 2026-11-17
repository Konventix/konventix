declare namespace Konventix {
    namespace Compliance {
        namespace Data {
            export type AuditLogRowData = {
                readonly id: string;
                readonly action: string;
                readonly actorUserId: string | null;
                readonly actorName: string | null;
                readonly actorUsername: string | null;
                readonly onBehalfOfName: string | null;
                readonly subjectName: string | null;
                readonly actorType: string;
                readonly actorId: string | null;
                readonly onBehalfOfUserId: string | null;
                readonly subjectId: string | null;
                readonly brandName: string | null;
                readonly context: Record<string, any>;
                readonly occurredAt: string;
            };
            export type CheckoutLegalTextGapData = {
                readonly brandId: string;
                readonly brandName: string;
                readonly missingSlugs: string[];
            };
            export type CheckoutLegalTextRoleData = {
                readonly slug: string;
                readonly name: string;
                readonly description: string;
                readonly requiresConsent: boolean;
            };
            export type MyConsentData = {
                readonly id: string;
                readonly policyName: string;
                readonly policySlug: string;
                readonly version: string;
                readonly grantedAt: string;
                readonly withdrawnAt: string | null;
                readonly captureContext: string;
                readonly required: boolean;
                readonly selfServiceWithdrawal: boolean;
                readonly withdrawalPending: boolean;
            };
            export type MyOutstandingPolicyData = {
                readonly id: string;
                readonly name: string;
                readonly slug: string;
                readonly version: string;
            };
            export type MySubjectRequestData = {
                readonly id: string;
                readonly type: Konventix.Compliance.Enums.DataSubjectRequestType;
                readonly state: Konventix.Compliance.Enums.DataSubjectRequestState;
                readonly openedAt: string | null;
                readonly deadlineAt: string;
                readonly downloadable: boolean;
                readonly archiveExpiresAt: string | null;
            };
            export type PolicyBindingKindData = {
                readonly value: string;
                readonly label: string;
                readonly plural: string;
            };
            export type PolicyData = {
                readonly name: string;
                readonly slug: string;
            };
            export type PolicyEditData = {
                readonly id: string;
                readonly scope: string;
                readonly inherited: boolean;
                readonly brandName: string;
                readonly slugFrozen: boolean;
                readonly name: string;
                readonly slug: string;
            };
            export type PolicyPublicData = {
                readonly name: string;
                readonly slug: string;
                readonly scope: string;
                readonly version: string;
                readonly effectiveAt: string | null;
                readonly requiresConsent: boolean;
                readonly html: string;
            };
            export type PolicyRowData = {
                readonly id: string;
                readonly name: string;
                readonly slug: string;
                readonly scope: string;
                readonly inherited: boolean;
                readonly brandName: string;
                readonly shadowedByBrands: number;
                readonly shadowsOperator: boolean;
                readonly bound: boolean;
                readonly versions: number;
                readonly publishedVersion: string | null;
                readonly requiresConsent: boolean;
                readonly effectiveAt: string | null;
            };
            export type PolicyVersionData = {
                readonly version: string;
                readonly content: string;
                readonly requiresConsent: boolean;
                readonly lawfulBasis: string;
                readonly effectiveAt: string | null;
            };
            export type PolicyVersionEditData = {
                readonly id: string;
                readonly state: Konventix.Compliance.Enums.PolicyVersionState;
                readonly editable: boolean;
                readonly preview: string;
                readonly version: string;
                readonly content: string;
                readonly requiresConsent: boolean;
                readonly lawfulBasis: string;
                readonly effectiveAt: string | null;
            };
            export type PolicyVersionLineData = {
                readonly id: string;
                readonly version: string;
                readonly state: Konventix.Compliance.Enums.PolicyVersionState;
                readonly requiresConsent: boolean;
                readonly effectiveAt: string | null;
                readonly publishedAt: string | null;
                readonly consents: number;
                readonly editable: boolean;
            };
            export type PublicRequestOpenedData = {
                readonly deadline: string;
            };
            export type RequiredPolicyVersionData = {
                readonly id: string;
                readonly name: string;
                readonly slug: string;
                readonly version: string;
                readonly effectiveAt: string | null;
                readonly html: string;
            };
            export type RetentionCategoryOptionData = {
                readonly value: string;
                readonly clockStart: Konventix.Compliance.Enums.RetentionClockStart;
            };
            export type RetentionRuleRowData = {
                readonly id: string;
                readonly dataCategory: string;
                readonly retentionMonths: number;
                readonly clockStart: Konventix.Compliance.Enums.RetentionClockStart;
                readonly description: string | null;
                readonly active: boolean;
                readonly brandName: string | null;
                readonly brandId: string | null;
                readonly currentCutoff: string | null;
            };
            export type SubjectRequestDetailData = {
                readonly id: string;
                readonly subjectId: string | null;
                readonly subjectName: string | null;
                readonly subjectEmail: string | null;
                readonly subjectUsername: string | null;
                readonly brandName: string;
                readonly type: Konventix.Compliance.Enums.DataSubjectRequestType;
                readonly state: Konventix.Compliance.Enums.DataSubjectRequestState;
                readonly mode: Konventix.Compliance.Enums.DeletionMode | null;
                readonly deadlineAt: string;
                readonly openedAt: string | null;
                readonly closedAt: string | null;
                readonly reasonCode: string | null;
                readonly archiveExpiresAt: string | null;
                readonly archiveAvailable: boolean;
            };
            export type SubjectRequestResponseRowData = {
                readonly module: string;
                readonly state: Konventix.Compliance.Enums.ModuleResponseState;
                readonly respondedAt: string | null;
            };
            export type SubjectRequestRowData = {
                readonly id: string;
                readonly subjectId: string | null;
                readonly subjectName: string | null;
                readonly subjectEmail: string | null;
                readonly subjectUsername: string | null;
                readonly brandName: string;
                readonly type: Konventix.Compliance.Enums.DataSubjectRequestType;
                readonly state: Konventix.Compliance.Enums.DataSubjectRequestState;
                readonly deadlineAt: string;
                readonly daysLeft: number;
                readonly openModules: number;
            };
            export type SubjectRequestsCardData = {
                readonly open: number;
                readonly overdue: number;
                readonly nearestDeadline: string | null;
                readonly url: string;
            };
        }
        namespace Enums {
            export type DataSubjectRequestState =
                'received' | 'in_progress' | 'fulfilled' | 'refused';
            export type DataSubjectRequestType =
                'export' | 'deletion' | 'rectification' | 'consent_withdrawal';
            export type DeletionMode = 'anonymize' | 'erase';
            export type LawfulBasis =
                'consent' | 'contract' | 'legitimate_interest';
            export type ModuleResponseState =
                'pending' | 'completed' | 'failed';
            export type Permission =
                | 'compliance.view-policies'
                | 'compliance.manage-policies'
                | 'compliance.publish-policy'
                | 'compliance.manage-policy-bindings'
                | 'compliance.view-consents'
                | 'compliance.view-subject-requests'
                | 'compliance.handle-subject-requests'
                | 'compliance.download-subject-export'
                | 'compliance.view-audit-log'
                | 'compliance.manage-retention-rules';
            export type PolicyBindingKind =
                | 'event'
                | 'registration_type'
                | 'settlement_provider'
                | 'entry_condition';
            export type PolicyVersionState =
                'draft' | 'published' | 'superseded';
            export type RetentionClockStart = 'record_age' | 'event_concluded';
        }
    }
}
