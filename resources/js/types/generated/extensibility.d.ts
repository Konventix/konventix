declare namespace Konventix {
    namespace Extensibility {
        namespace Data {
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
            };
            export type IssueApiTokenData = {
                readonly name: string;
                readonly roleIds: string[];
                readonly expiresAt: string | null;
                readonly neverExpires: boolean;
                readonly moneyLimit: string;
            };
        }
        namespace Enums {
            export type Permission =
                | 'extensibility.manage-api-tokens'
                | 'extensibility.manage-mcp-clients';
        }
    }
}
