declare namespace Konventix {
    namespace Compliance {
        namespace Data {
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
            export type PolicyData = {
                readonly name: string;
                readonly slug: string;
            };
            export type PolicyVersionData = {
                readonly version: string;
                readonly content: string;
                readonly requiresConsent: boolean;
                readonly lawfulBasis: string;
                readonly effectiveAt: string | null;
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
