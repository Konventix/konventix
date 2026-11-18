declare namespace Konventix {
    namespace Identity {
        namespace Data {
            export type AccountMergeConflictData = {
                readonly module: string;
                readonly what: string;
                readonly resolution: string;
                readonly detail: string | null;
            };
            export type AccountMergeMoveData = {
                readonly module: string;
                readonly what: string;
                readonly count: number;
            };
            export type AccountMergeReportData = {
                readonly email: string;
                readonly dryRun: boolean;
                readonly moved: Konventix.Identity.Data.AccountMergeMoveData[];
                readonly conflicts: Konventix.Identity.Data.AccountMergeConflictData[];
            };
            export type AccountMergedClosedMailData = {
                readonly survivorEmail: string;
            };
            export type AccountMergedSurvivorMailData = {
                readonly otherEmail: string;
            };
            export type AccountPreferencesData = {
                readonly emailNotifications: boolean;
                readonly consoleShortcuts: boolean;
            };
            export type AdminUpdateUserData = {
                name: string;
                email: string;
                locale: string | null;
                timezone: string | null;
                markVerified: boolean;
            };
            export type AdminUpdateUserProfileData = {
                readonly tagline: string | null;
                readonly statusEmoji: string | null;
                readonly socialLinks: Record<string, string> | null;
                readonly visibility: string;
                readonly listedInAttendees: boolean;
                readonly showSeatPublicly: boolean;
                readonly emailNotifications: boolean;
                readonly consoleShortcuts: boolean;
            };
            export type BotGuardData = {
                readonly stamp: string;
                readonly honeypot: string;
                readonly stampField: string;
            };
            export type BrandSocialProviderCardData = {
                readonly provider: string;
                readonly label: string;
                readonly available: boolean;
                readonly switches: Konventix.Identity.Data.SocialSwitchData[];
                readonly providerOnlyAccounts: number;
            };
            export type CompleteSocialSignupData = {
                readonly name: string;
                readonly username: string;
                readonly email: string;
                readonly consents: Record<string, any>;
            };
            export type ConsoleOidcConnectionTestData = {
                readonly ok: boolean;
                readonly issuer: string | null;
                readonly authorizationEndpoint: string | null;
                readonly tokenEndpoint: string | null;
                readonly userinfoEndpoint: string | null;
                readonly keyCount: number;
                readonly error: string | null;
            };
            export type ConsoleOidcIdentityData = {
                readonly subject: string;
                readonly linkedAt: string;
            };
            export type ConsoleOidcRoleMappingData = {
                readonly group: string;
                readonly roleId: string;
            };
            export type ConsoleOidcRoleMappingsData = {
                readonly mappings: Konventix.Identity.Data.ConsoleOidcRoleMappingData[];
            };
            export type ConsoleOidcRoleOptionData = {
                readonly id: string;
                readonly name: string;
                readonly brandId: string | null;
                readonly brandName: string | null;
            };
            export type ConsoleOidcSettingsData = {
                readonly enabled: boolean | null;
                readonly enforce: boolean | null;
                readonly issuer: string | null;
                readonly clientId: string | null;
                readonly clientSecret: string | null;
                readonly removeClientSecret: boolean;
                readonly scopes: string | null;
                readonly buttonLabel: string | null;
                readonly groupsClaim: string | null;
            };
            export type ConsoleOidcStatusData = {
                readonly enabled: boolean;
                readonly enforce: boolean;
                readonly configEnabled: boolean;
                readonly configEnforce: boolean;
                readonly issuer: string | null;
                readonly clientId: string | null;
                readonly scopes: string;
                readonly buttonLabel: string;
                readonly groupsClaim: string;
                readonly hasClientSecret: boolean;
                readonly configured: boolean;
                readonly sources: Record<string, string>;
                readonly callbackUrl: string;
                readonly breakGlassEmails: string[];
            };
            export type ConsoleShortcutsData = {
                readonly enabled: boolean;
            };
            export type ConsoleSsoLoginData = {
                readonly buttonLabel: string;
                readonly ssoOnly: boolean;
                readonly available: boolean;
            };
            export type CredentialFieldData = {
                readonly field: string;
                readonly secret: boolean;
                readonly source: Konventix.Identity.Enums.ValueSource;
            };
            export type EmailChangedMailData = {
                readonly brandName: string;
                readonly email: string;
                readonly settingsUrl: string | null;
            };
            export type EmailChangedOldAddressMailData = {
                readonly brandName: string;
                readonly newEmailMasked: string;
            };
            export type LinkedAccountData = {
                readonly provider: string;
                readonly label: string;
                readonly linked: boolean;
                readonly nickname: string | null;
                readonly avatarUrl: string | null;
                readonly linkedAt: string | null;
                readonly canUnlink: boolean;
                readonly providerUserId: string | null;
                readonly profileUrl: string | null;
                readonly canLink: boolean;
            };
            export type MergeUserAccountData = {
                readonly email: string;
            };
            export type PasskeyData = {
                readonly id: string;
                readonly name: string;
                readonly authenticator: string | null;
                readonly lastUsedAt: string | null;
                readonly createdAt: string;
            };
            export type PasswordResetMailData = {
                readonly resetUrl: string;
                readonly validMinutes: number;
            };
            export type PasswordUpdateData = {
                readonly current_password: string | null;
                readonly password: string;
            };
            export type ProfileUpdateData = {
                readonly name: string;
                readonly email: string;
                readonly username: string;
                readonly tagline: string | null;
                readonly statusEmoji: string | null;
                readonly socialLinks: Record<string, string> | null;
                readonly visibility: string;
                readonly timezone: string | null;
                readonly listedInAttendees: boolean;
                readonly showSeatPublicly: boolean;
                readonly locale: string | null;
            };
            export type ProviderOfferData = {
                readonly provider: string;
                readonly label: string;
                readonly signup: boolean;
                readonly login: boolean;
                readonly link: boolean;
            };
            export type RegisterData = {
                readonly name: string;
                readonly username: string;
                readonly email: string;
                readonly password: string;
                readonly consents: Record<string, any>;
            };
            export type RegistrationAttemptMailData = {
                readonly resetUrl: string;
            };
            export type SaveBrandSocialProviderOverridesData = {
                readonly overrides: Array<{
                    provider: string;
                    signup: boolean | null;
                    login: boolean | null;
                    link: boolean | null;
                }>;
            };
            export type SaveSocialProviderSettingsData = {
                readonly signup: boolean | null;
                readonly login: boolean | null;
                readonly link: boolean | null;
                readonly clientId: string | null;
                readonly clientSecret: string | null;
                readonly apiKey: string | null;
                readonly clearClientId: boolean;
                readonly clearClientSecret: boolean;
                readonly clearApiKey: boolean;
            };
            export type SessionData = {
                readonly id: string;
                readonly ipAddress: string | null;
                readonly userAgent: string | null;
                readonly device: string;
                readonly lastActiveAt: string;
                readonly isCurrentDevice: boolean;
            };
            export type SocialProviderSettingsCardData = {
                readonly provider: string;
                readonly label: string;
                readonly available: boolean;
                readonly missingCredentials: string[];
                readonly credentials: Konventix.Identity.Data.CredentialFieldData[];
                readonly switches: Konventix.Identity.Data.SocialSwitchData[];
                readonly providerOnlyAccounts: number;
                readonly callbackUrls: string[];
                readonly callbackUrlLimit: number | null;
            };
            export type SocialSwitchData = {
                readonly action: Konventix.Identity.Enums.SocialAction;
                readonly stored: boolean | null;
                readonly inherited: boolean;
                readonly effective: boolean;
                readonly source: Konventix.Identity.Enums.SwitchSource;
            };
            export type UserAccountAbilitiesData = {
                readonly editProfile: boolean;
                readonly resendVerification: boolean;
                readonly markVerified: boolean;
                readonly sendPasswordReset: boolean;
                readonly resetTwoFactor: boolean;
                readonly removePasskey: boolean;
                readonly unlinkSocialAccount: boolean;
                readonly revokeSessions: boolean;
            };
            export type UserAccountDetailData = {
                readonly profile: Konventix.Identity.Data.UserProfileDetailData;
                readonly settings: Konventix.Identity.Data.UserSettingsDetailData;
                readonly security: Konventix.Identity.Data.UserSecurityDetailData;
                readonly linkedAccounts: Konventix.Identity.Data.UserLinkedAccountLineData[];
                readonly footprint: Konventix.Platform.Data.AccountFootprintLine[];
            };
            export type UserEditData = {
                readonly id: string;
                readonly name: string;
                readonly username: string | null;
                readonly email: string;
                readonly locale: string | null;
                readonly timezone: string | null;
                readonly state: string;
                readonly verified: boolean;
                readonly emailUndeliverableAt: string | null;
                readonly emailUndeliverableReason: string | null;
                readonly twoFactor: boolean;
                readonly createdAt: string | null;
                readonly mergedInto: Konventix.Identity.Data.UserMergedIntoData | null;
            };
            export type UserLinkedAccountLineData = {
                readonly id: string;
                readonly provider: string;
                readonly label: string;
                readonly nickname: string | null;
                readonly providerUserId: string;
                readonly profileUrl: string | null;
                readonly linkedAt: string;
            };
            export type UserMembershipLineData = {
                readonly brand: string;
                readonly firstSeenAt: string;
            };
            export type UserMergedAccountData = {
                readonly id: string;
                readonly email: string;
                readonly mergedAt: string | null;
            };
            export type UserMergedIntoData = {
                readonly id: string;
                readonly email: string;
            };
            export type UserPasskeyLineData = {
                readonly id: string;
                readonly name: string;
                readonly authenticator: string | null;
                readonly lastUsedAt: string | null;
                readonly createdAt: string;
            };
            export type UserProfileDetailData = {
                readonly tagline: string | null;
                readonly statusEmoji: string | null;
                readonly socialLinks: Konventix.Identity.Data.UserSocialLinkData[];
                readonly profileVisibility: string;
                readonly listedInAttendees: boolean;
                readonly showSeatPublicly: boolean;
            };
            export type UserRoleLineData = {
                readonly name: string;
                readonly brand: string;
                readonly id: string;
            };
            export type UserRoleOptionData = {
                readonly id: string;
                readonly name: string;
                readonly brand: string;
            };
            export type UserRowData = {
                readonly id: string;
                readonly name: string;
                readonly username: string | null;
                readonly email: string;
                readonly state: string;
                readonly verified: boolean;
                readonly undeliverable: boolean;
                readonly brandCount: number;
            };
            export type UserSecurityDetailData = {
                readonly passwordSet: boolean;
                readonly twoFactorEnabled: boolean;
                readonly twoFactorPending: boolean;
                readonly passkeys: Konventix.Identity.Data.UserPasskeyLineData[];
                readonly sessionsAvailable: boolean;
                readonly sessions: Konventix.Identity.Data.UserSessionLineData[];
            };
            export type UserSessionLineData = {
                readonly device: string;
                readonly ipAddress: string | null;
                readonly lastActiveAt: string;
            };
            export type UserSettingsDetailData = {
                readonly locale: string | null;
                readonly timezone: string | null;
                readonly emailNotifications: boolean;
                readonly consoleShortcuts: boolean;
            };
            export type UserSocialLinkData = {
                readonly network: string;
                readonly url: string;
            };
            export type VerifyEmailChangeMailData = {
                readonly verifyUrl: string;
                readonly validMinutes: number;
                readonly brandName: string;
            };
            export type VerifyEmailMailData = {
                readonly verifyUrl: string;
                readonly validMinutes: number;
            };
            export type WelcomeMailData = {
                readonly brandName: string;
                readonly homeUrl: string;
                readonly shopUrl: string | null;
            };
        }
        namespace Enums {
            export type AccountState =
                'active' | 'locked' | 'anonymized' | 'merged';
            export type Permission =
                | 'identity.view-users'
                | 'identity.manage-users'
                | 'identity.lock-user'
                | 'identity.unlock-user'
                | 'identity.manage-social-providers'
                | 'identity.manage-console-sso'
                | 'identity.edit-user-profile'
                | 'identity.resend-user-verification'
                | 'identity.verify-user-email'
                | 'identity.send-user-password-reset'
                | 'identity.reset-user-two-factor'
                | 'identity.remove-user-passkey'
                | 'identity.unlink-user-social-account'
                | 'identity.revoke-user-sessions';
            export type ProfileVisibility = 'event' | 'internal' | 'public';
            export type SocialAction = 'signup' | 'login' | 'link';
            export type SwitchSource = 'brand' | 'operator' | 'config';
            export type ValueSource = 'database' | 'environment' | 'none';
        }
    }
}
