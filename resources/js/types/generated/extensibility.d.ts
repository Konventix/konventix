declare namespace Konventix {
    namespace Extensibility {
        namespace Data {
            export type ApiTokenMoneyMovementData = {
                readonly id: string;
                readonly action: string;
                readonly subjectKind: string;
                readonly subjectRef: string;
                readonly amount: string;
                readonly currency: string;
                readonly createdAt: string;
            };
            export type ApiTokenRoleOptionData = {
                readonly id: string;
                readonly name: string;
            };
            export type ApiTokenRowData = {
                readonly id: string;
                readonly name: string;
                readonly roles: string[];
                readonly roleIds: string[];
                readonly issuedBy: string | null;
                readonly createdAt: string;
                readonly expiresAt: string | null;
                readonly lastUsedAt: string | null;
                readonly moneyLimit: string;
                readonly moneyUsed: string;
                readonly moneyWindowHours: number;
                readonly status: 'active' | 'expired' | 'revoked';
                readonly unclearMovements: Konventix.Extensibility.Data.ApiTokenMoneyMovementData[];
            };
            export type ConnectedAppData = {
                readonly id: string;
                readonly name: string;
                readonly redirectHost: string;
                readonly connectedAt: string | null;
                readonly lastUsedAt: string | null;
            };
            export type IssueApiTokenData = {
                readonly name: string;
                readonly roleIds: string[];
                readonly expiresAt: string | null;
                readonly neverExpires: boolean;
                readonly moneyLimit: string;
            };
            export type McpClientRowData = {
                readonly id: string;
                readonly name: string;
                readonly redirectHost: string;
                readonly people: number;
                readonly blocked: boolean;
                readonly lastUsedAt: string | null;
            };
        }
        namespace Enums {
            export type Permission =
                | 'extensibility.manage-api-tokens'
                | 'extensibility.manage-mcp-clients';
        }
    }
}
