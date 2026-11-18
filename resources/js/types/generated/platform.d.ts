declare namespace Konventix {
    namespace Platform {
        namespace Data {
            export type AccountFootprintLine = {
                readonly key: string;
                readonly label: string;
                readonly count: number;
            };
            export type ActiveEventData = {
                readonly eventId: string;
                readonly eventSlug: string | null;
                readonly eventName: string | null;
                readonly admissionId: string;
                readonly dayLabel: string | null;
                readonly admittedAt: string;
                readonly windowEndsAt: string | null;
                readonly onSite: boolean;
                readonly hubReplacesHome: boolean;
            };
            export type AdminFavoriteData = {
                label: string;
                url: string;
            };
            export type AdminFavoriteOrderData = {
                ids: string[];
            };
            export type AnalyticsGoalData = {
                readonly name: string;
                readonly props: Record<string, string> | null;
                readonly revenue: Konventix.Platform.Data.AnalyticsRevenueData | null;
            };
            export type AnalyticsPageData = {
                readonly path: string;
                readonly goals: Konventix.Platform.Data.AnalyticsGoalData[];
                readonly events: Konventix.Platform.Data.AnalyticsGoalData[];
            };
            export type AnalyticsRevenueData = {
                readonly amount: string;
                readonly currency: string;
            };
            export type AttentionItemData = {
                readonly key: string;
                readonly label: string;
                readonly count: number;
                readonly oldestAt: string | null;
                readonly url: string;
                readonly severity: string;
            };
            export type BrandData = {
                name: string;
                slug: string;
                hosts: string[];
            };
            export type BrandEditData = {
                readonly id: string;
                readonly name: string;
                readonly slug: string;
                readonly currency: string;
                readonly hosts: string[];
                readonly logoMediaId: string | null;
                readonly logoDarkMediaId: string | null;
                readonly faviconMediaId: string | null;
                readonly locale: string | null;
            };
            export type BrandFeatureData = {
                name: string;
                label: string;
                description: string;
                active: boolean;
                settingsComponent: string | null;
                settingsProps: Record<string, any> | null;
            };
            export type BrandIdentityData = {
                name: string;
                logoUrl: string | null;
                logoDarkUrl: string | null;
                logoAlt: string | null;
                faviconUrl: string | null;
            };
            export type BrandMenuData = {
                brandId: string;
                items: Konventix.Platform.Data.BrandMenuItemData[];
            };
            export type BrandMenuEntryData = {
                readonly label: string;
                readonly url: string | null;
                readonly external: boolean;
                readonly newTab: boolean;
                readonly children: Konventix.Platform.Data.BrandMenuEntryData[];
            };
            export type BrandMenuItemData = {
                key: string;
                kind: Konventix.Platform.Enums.BrandMenuItemKind;
                label: string | null;
                pageId: string | null;
                url: string | null;
                parentKey: string | null;
                opensInNewTab: boolean;
            };
            export type BrandMenuPageOptionData = {
                readonly id: string;
                readonly title: string;
                readonly slug: string;
                readonly published: boolean;
                readonly visibility: Konventix.Platform.Enums.PageVisibility;
            };
            export type BrandModuleData = {
                readonly module: string;
                readonly active: boolean;
            };
            export type BrandOptionData = {
                readonly id: string;
                readonly name: string;
            };
            export type BrandRowData = {
                readonly id: string;
                readonly name: string;
                readonly slug: string;
                readonly hosts: string[];
            };
            export type BrandSettingsCardData = {
                readonly component: string;
                readonly props: Record<string, any>;
            };
            export type BrandStorageSettingsData = {
                useOwnStorage: boolean;
                bucket: string | null;
                region: string | null;
                endpoint: string | null;
                prefix: string | null;
                usePathStyleEndpoint: boolean;
                publicDirect: boolean;
                url: string | null;
                accessKeyId: string | null;
                secretAccessKey: string | null;
            };
            export type BrandSummaryData = {
                id: string;
                name: string;
                slug: string;
            };
            export type BrandThemeData = {
                tokens: Record<string, string>;
                darkTokens: Record<string, string>;
                shape: Konventix.Platform.Data.ThemeShapeData | null;
                fonts: Konventix.Platform.Data.ThemeFontsData | null;
            };
            export type BrandThemeExportData = {
                format: string;
                tokens: Record<string, string>;
                darkTokens: Record<string, string>;
                overrides: string[];
                darkOverrides: string[];
                shape: Konventix.Platform.Data.ThemeShapeData;
                fonts: Konventix.Platform.Data.ThemeFontsData;
                authoringGuide: Konventix.Platform.Data.ThemeAuthoringGuideData;
                exportedAt: string | null;
                brand: string | null;
                name: string | null;
            };
            export type BrandThemeSettingsData = {
                defaultThemeId: string | null;
                offeredThemeIds: string[];
            };
            export type BrandThemeSettingsViewData = {
                brandThemeId: string | null;
                defaultThemeId: string | null;
                offeredThemeIds: string[];
                generation: number;
                choiceCount: number;
                catalogue: Konventix.Platform.Data.ThemeSummaryData[];
            };
            export type CatalogueThemeData = {
                name: string;
                tokens: Record<string, string>;
                darkTokens: Record<string, string>;
                shape: Konventix.Platform.Data.ThemeShapeData | null;
                fonts: Konventix.Platform.Data.ThemeFontsData | null;
            };
            export type CatalogueThemeRowData = {
                id: string;
                name: string;
                offeredBy: number;
                defaultFor: number;
            };
            export type ConsoleSearchData = {
                readonly term: string;
                readonly scope: string;
                readonly tooShort: boolean;
                readonly incomplete: boolean;
                readonly total: number;
                readonly groups: Konventix.Platform.Data.SearchGroupData[];
            };
            export type ConsoleSelectionData = {
                readonly brandId: string | null;
                readonly eventId: string | null;
            };
            export type CookieDeclarationData = {
                name: string;
                purpose: string;
                category: Konventix.Platform.Enums.CookieCategory;
                lifetime: string;
                module: string;
            };
            export type CookiePreferencesData = {
                readonly functional: boolean;
            };
            export type CreateStaticPageData = {
                readonly title: string;
                readonly slug: string;
                readonly brandId: string | null;
            };
            export type DashboardCardData = {
                readonly key: string;
                readonly module: string;
                readonly zone: string;
                readonly component: string;
                readonly url: string;
                readonly live: boolean;
            };
            export type DashboardCountBrandData = {
                readonly brandId: string;
                readonly brandName: string;
                readonly count: number;
                readonly extra: number | null;
            };
            export type DashboardCountSeriesData = {
                readonly brandId: string;
                readonly brandName: string;
                readonly values: number[];
            };
            export type DashboardCountsCardData = {
                readonly timezone: string;
                readonly bucket: string;
                readonly buckets: string[];
                readonly total: number;
                readonly series: Konventix.Platform.Data.DashboardCountSeriesData[];
                readonly breakdown: Konventix.Platform.Data.DashboardCountBrandData[];
            };
            export type DashboardPeriodData = {
                readonly key: string;
                readonly preset: string;
                readonly from: string;
                readonly to: string;
                readonly bucket: string;
                readonly timezone: string;
            };
            export type EndPriceData = {
                readonly unitAmountNet: string;
                readonly unitAmountGross: string;
                readonly taxRate: string;
                readonly currency: string;
                readonly smallBusinessScheme: boolean;
            };
            export type EnvironmentRibbonData = {
                name: string;
                label: string;
                color: string;
                release: string;
            };
            export type FooterColumnData = {
                heading: string | null;
                blocks: Konventix.Platform.Data.Blocks.BlockData[];
            };
            export type FooterColumnsData = {
                brandId: string | null;
                columns: Konventix.Platform.Data.FooterColumnData[];
            };
            export type FooterLinkData = {
                label: string;
                kind: Konventix.Platform.Enums.FooterLinkKind;
                url: string | null;
                dialogKey: string | null;
                opensInNewTab: boolean;
            };
            export type FooterLinksData = {
                brandId: string | null;
                links: Konventix.Platform.Data.FooterLinkData[];
            };
            export type HubCardData = {
                readonly key: string;
                readonly label: string;
                readonly component: string;
                readonly payload: Record<string, unknown>;
            };
            export type HubLinkData = {
                readonly key: string;
                readonly label: string;
                readonly url: string | null;
                readonly component: string | null;
                readonly icon: string | null;
            };
            export type HubPageData = {
                readonly event: Konventix.Platform.Data.ActiveEventData;
                readonly events: Konventix.Platform.Data.ActiveEventData[];
                readonly cards: Konventix.Platform.Data.HubCardData[];
                readonly links: Konventix.Platform.Data.HubLinkData[];
            };
            export type ImportBrandThemeData = {
                format: string;
                tokens: Record<string, string>;
                darkTokens: Record<string, string>;
                overrides: string[] | null;
                darkOverrides: string[] | null;
                shape: Record<string, any> | null;
                fonts: Record<string, any> | null;
                name: string | null;
            };
            export type InstanceVersionData = {
                version: string;
                commit: string | null;
                shortCommit: string | null;
                builtAt: string | null;
            };
            export type MediaItemData = {
                id: string;
                brandId: string;
                originalFilename: string;
                mimeType: string;
                sizeBytes: number;
                altText: string | null;
                url: string | null;
                thumbUrl: string | null;
                usageCount: number;
                variantsPending: boolean;
                uploadedAt: string | null;
            };
            export type MoneyLimitStatusData = {
                readonly limited: boolean;
                readonly allowed: boolean;
                readonly limitCents: number | null;
                readonly usedCents: number | null;
                readonly requestedCents: number;
                readonly remainingCents: number | null;
                readonly windowHours: number;
            };
            export type OperatorBrandLinkData = {
                readonly id: string;
                readonly name: string;
                readonly url: string | null;
                readonly current: boolean;
            };
            export type OperatorPresenceData = {
                readonly name: string;
                readonly legalName: string;
                readonly brandName: string;
                readonly brands: Konventix.Platform.Data.OperatorBrandLinkData[];
                readonly privacyPolicyUrl: string | null;
            };
            export type OperatorSettingsData = {
                readonly name: string;
                readonly legalName: string;
                readonly contactEmail: string | null;
                readonly addressLine: string | null;
                readonly postalCode: string | null;
                readonly city: string | null;
                readonly countryCode: string;
                readonly vatId: string | null;
                readonly taxNumber: string | null;
                readonly smallBusinessScheme: boolean;
                readonly signupsOpen: boolean;
                readonly dateFormat: Konventix.Platform.Enums.DateFormat;
                readonly timeFormat: Konventix.Platform.Enums.TimeFormat;
                readonly locale: string;
                readonly apiEnabled: boolean;
                readonly mcpEnabled: boolean | null;
            };
            export type PaymentMethodOptionData = {
                readonly key: string;
                readonly label: string;
                readonly connected: boolean;
            };
            export type PermissionGroupData = {
                readonly module: string;
                readonly permissions: string[];
            };
            export type RenderedBlockData = {
                readonly key: string;
                readonly component: string;
                readonly props: Record<string, any>;
            };
            export type RoleDetailData = {
                readonly id: string;
                readonly name: string;
                readonly displayName: string;
                readonly brandId: string;
                readonly brandName: string;
                readonly defaultKey: string | null;
                readonly customized: boolean;
            };
            export type RoleMemberData = {
                readonly id: string;
                readonly name: string | null;
                readonly email: string | null;
                readonly username: string | null;
            };
            export type RoleRowData = {
                readonly id: string;
                readonly name: string;
                readonly displayName: string;
                readonly permissions: string[];
                readonly members: Konventix.Platform.Data.RoleMemberData[];
                readonly defaultKey: string | null;
                readonly customized: boolean;
            };
            export type SearchGroupData = {
                readonly type: string;
                readonly label: string;
                readonly count: number;
                readonly capped: boolean;
                readonly results: Konventix.Platform.Data.SearchResultData[];
            };
            export type SearchResultData = {
                readonly id: string;
                readonly type: string;
                readonly typeLabel: string;
                readonly title: string;
                readonly subtitle: string | null;
                readonly url: string;
                readonly badge: string | null;
                readonly badgeState: string | null;
                readonly snippet: string | null;
                readonly personal: boolean;
                readonly exact: boolean;
            };
            export type SignupLegalTextData = {
                readonly id: string;
                readonly name: string;
                readonly slug: string;
                readonly url: string;
            };
            export type SlotContributionData = {
                readonly module: string;
                readonly component: string;
                readonly props: Record<string, any>;
            };
            export type SlotEntryData = {
                readonly module: string;
                readonly component: string;
                readonly props: Record<string, unknown>;
            };
            export type SponsorChoiceData = {
                readonly id: string;
                readonly name: string;
                readonly active: boolean;
            };
            export type SponsorDisplayData = {
                readonly id: string;
                readonly name: string;
                readonly url: string;
                readonly logoUrl: string;
                readonly logoDarkUrl: string | null;
            };
            export type SponsorUsageLineData = {
                readonly label: string;
                readonly count: number;
            };
            export type StaticPageData = {
                readonly id: string;
                readonly brandId: string;
                readonly brandName: string;
                readonly title: string;
                readonly slug: string;
                readonly published: boolean;
                readonly visibility: Konventix.Platform.Enums.PageVisibility;
                readonly commentsEnabled: boolean;
                readonly inMenu: boolean;
                readonly publicUrl: string | null;
                readonly blocks: Konventix.Platform.Data.Blocks.BlockData[];
            };
            export type StaticPageRowData = {
                readonly id: string;
                readonly title: string;
                readonly slug: string;
                readonly brandName: string;
                readonly published: boolean;
                readonly updatedAt: string | null;
            };
            export type StorageBrandRowData = {
                readonly id: string;
                readonly name: string;
                readonly bucket: string | null;
                readonly publicDirect: boolean;
                readonly diskForNewUploads: string;
                readonly itemsInOwnBucket: number;
            };
            export type StorageSettingsViewData = {
                readonly useOwnStorage: boolean;
                readonly bucket: string | null;
                readonly region: string | null;
                readonly endpoint: string | null;
                readonly prefix: string | null;
                readonly usePathStyleEndpoint: boolean;
                readonly publicDirect: boolean;
                readonly url: string | null;
                readonly accessKeyId: string | null;
                readonly hasSecretAccessKey: boolean;
            };
            export type TargetOptionData = {
                readonly kind: string;
                readonly id: string;
                readonly label: string;
                readonly group: string | null;
            };
            export type ThemeAuthoringGuideData = {
                aboutThisFile: string[];
                contrastRule: Konventix.Platform.Data.ThemeContrastRuleData;
                tokens: Record<
                    string,
                    Konventix.Platform.Data.ThemeTokenReferenceData
                >;
            };
            export type ThemeCatalogData = {
                groups: Konventix.Platform.Data.ThemeTokenGroupData[];
                contrastPairs: Konventix.Platform.Data.ThemeContrastPairData[];
                shapeDefaults: Konventix.Platform.Data.ThemeShapeData;
                maxRadius: number;
                maxBorderWidth: number;
                maxShadowOffset: number;
                borderStyles: string[];
                shadows: string[];
            };
            export type ThemeChoiceData = {
                themeId: string;
                generation: number;
            };
            export type ThemeChoiceInput = {
                themeId: string | null;
            };
            export type ThemeContrastPairData = {
                text: string;
                surface: string;
                minimum: number;
            };
            export type ThemeContrastRuleData = {
                minimumRatio: number;
                note: string;
                pairs: Konventix.Platform.Data.ThemeContrastPairData[];
            };
            export type ThemeDocumentData = {
                format: string;
                tokens: Record<string, string>;
                darkTokens: Record<string, string>;
                shape: Konventix.Platform.Data.ThemeShapeData;
                fonts: Konventix.Platform.Data.ThemeFontsData;
            };
            export type ThemeFontData = {
                id: string;
                displayName: string;
                family: string;
                weights: number[];
                styles: string[];
                url: string;
                sizeBytes: number;
                inUse: boolean;
            };
            export type ThemeFontUpdateData = {
                displayName: string;
                family: string;
                weights: (number | string)[];
                styles: string[];
            };
            export type ThemeFontsData = {
                heading: string | null;
                body: string | null;
            };
            export type ThemeOptionData = {
                id: string;
                name: string;
                kind: string;
                url: string | null;
                preview: Konventix.Platform.Data.ThemePreviewData;
            };
            export type ThemePreviewData = {
                accent: string;
                onAccent: string;
                surface: string;
                text: string;
                border: string;
                radius: number;
                shadow: string;
                headingFamily: string | null;
                headingFontUrl: string | null;
            };
            export type ThemeSelectionData = {
                brandId: string;
                defaultThemeId: string | null;
                generation: number;
                options: Konventix.Platform.Data.ThemeOptionData[];
                choice: Konventix.Platform.Data.ThemeChoiceData | null;
            };
            export type ThemeShapeData = {
                controls: Konventix.Platform.Data.ThemeShapeGroupData;
                surfaces: Konventix.Platform.Data.ThemeShapeGroupData;
                overlays: Konventix.Platform.Data.ThemeShapeGroupData;
            };
            export type ThemeShapeGroupData = {
                radius: number;
                borderWidth: number;
                borderStyle: string;
                shadow: string;
                shadowX: number;
                shadowY: number;
                shadowColor: string;
            };
            export type ThemeSummaryData = {
                id: string;
                name: string;
                kind: string;
            };
            export type ThemeTokenDefinitionData = {
                name: string;
                label: string;
                light: string;
                dark: string;
            };
            export type ThemeTokenGroupData = {
                key: string;
                label: string;
                tokens: Konventix.Platform.Data.ThemeTokenDefinitionData[];
            };
            export type ThemeTokenReferenceData = {
                label: string;
                group: string;
                groupLabel: string;
                defaultLight: string;
                defaultDark: string;
            };
            export type ThemeUsageData = {
                offeredBy: number;
                defaultFor: number;
            };
            export type UpdateBrandAnalyticsData = {
                readonly scriptId: string | null;
            };
            export type UpdateBrandData = {
                name: string;
                slug: string;
                currency: string;
                hosts: string[];
                logoMediaId: string | null;
                logoDarkMediaId: string | null;
                faviconMediaId: string | null;
                locale: string | null;
            };
            export type UpdateStaticPageData = {
                readonly title: string;
                readonly slug: string;
                readonly published: boolean;
                readonly blocks: Konventix.Platform.Data.Blocks.BlockData[];
                readonly visibility: Konventix.Platform.Enums.PageVisibility;
                readonly showInMenu: boolean | null;
                readonly commentsEnabled: boolean | null;
            };
            namespace Blocks {
                export type BlockData = {
                    readonly type: string;
                    readonly data: Record<string, any>;
                };
                export type BlockEditorContextData = {
                    readonly brandId: string | null;
                    readonly media: Konventix.Platform.Data.MediaItemData[];
                    readonly events: Konventix.Platform.Data.Blocks.BlockEditorEventData[];
                    readonly options: Record<string, Record<string, any>>;
                };
                export type BlockEditorEventData = {
                    readonly id: string;
                    readonly name: string;
                    readonly brandId: string;
                };
                export type BlockTypeOptionData = {
                    readonly key: string;
                    readonly label: string;
                    readonly module: string;
                    readonly editorComponent: string;
                    readonly defaultData: Record<string, any>;
                };
                export type CardItemData = {
                    title: string;
                    body: string;
                    icon: string | null;
                };
                export type CardsBlockData = {
                    cards: Konventix.Platform.Data.Blocks.CardItemData[];
                };
                export type HeroBlockData = {
                    heading: string;
                    subheading: string | null;
                    ctaLabel: string | null;
                    ctaUrl: string | null;
                    imageMediaId: string | null;
                };
                export type HeroResolvedData = {
                    readonly heading: string;
                    readonly subheading: string | null;
                    readonly ctaLabel: string | null;
                    readonly ctaUrl: string | null;
                    readonly imageUrl: string | null;
                    readonly imageAlt: string | null;
                    readonly imageSrcset: string | null;
                };
                export type InstanceVersionBlockData = {
                    readonly prefix: string | null;
                };
                export type InstanceVersionResolvedData = {
                    readonly prefix: string;
                    readonly version: string;
                };
                export type SocialLinkData = {
                    readonly network: string;
                    readonly url: string;
                    readonly label: string | null;
                };
                export type SocialLinksBlockData = {
                    readonly links: Konventix.Platform.Data.Blocks.SocialLinkData[];
                };
                export type TextBlockData = {
                    heading: string | null;
                    body: string;
                };
            }
            namespace Interactions {
                export type CommentData = {
                    readonly id: string;
                    readonly parentId: string | null;
                    readonly body: string | null;
                    readonly state: Konventix.Platform.Enums.CommentState;
                    readonly authorHandle: string | null;
                    readonly authorProfileUrl: string | null;
                    readonly authorDeleted: boolean;
                    readonly postedAt: string;
                    readonly isMine: boolean;
                    readonly canDelete: boolean;
                    readonly reactionCount: number;
                    readonly hasReacted: boolean;
                };
                export type CommentPageData = {
                    readonly comments: Konventix.Platform.Data.Interactions.CommentData[];
                    readonly nextCursor: string | null;
                    readonly mode: Konventix.Platform.Enums.CommentMode;
                    readonly canComment: boolean;
                    readonly signedIn: boolean;
                    readonly total: number;
                };
                export type ModerationRowData = {
                    readonly key: string;
                    readonly kind: string;
                    readonly brandId: string;
                    readonly brandName: string;
                    readonly source: string;
                    readonly subjectLabel: string;
                    readonly subjectUrl: string | null;
                    readonly thumbnailUrl: string | null;
                    readonly excerpt: string | null;
                    readonly reasons: Konventix.Platform.Enums.ReportReason[];
                    readonly reportCount: number;
                    readonly since: string;
                    readonly module: string;
                    readonly type: string;
                    readonly id: string;
                    readonly commentId: string | null;
                    readonly commentState: Konventix.Platform.Enums.CommentState | null;
                    readonly removable: boolean;
                    readonly removeLabel: string | null;
                    readonly resettableFields: Record<string, string>;
                };
                export type ReactionStateData = {
                    readonly count: number;
                    readonly reacted: boolean;
                };
                export type SubjectInteractionsData = {
                    readonly module: string;
                    readonly type: string;
                    readonly id: string;
                    readonly reactionCount: number;
                    readonly hasReacted: boolean;
                    readonly canReact: boolean;
                    readonly canReport: boolean;
                    readonly comments: Konventix.Platform.Data.Interactions.CommentPageData | null;
                };
            }
        }
        namespace Enums {
            export type BlockEditorSurface = 'page' | 'footer-column';
            export type BrandMenuItemKind = 'page' | 'url' | 'parent';
            export type CommentMode = 'off' | 'open' | 'premoderated';
            export type CommentState =
                'visible' | 'pending' | 'hidden' | 'removed';
            export type CookieCategory = 'necessary' | 'functional';
            export type DateFormat =
                'DD.MM.YYYY' | 'MM/DD/YYYY' | 'YYYY-MM-DD' | 'automatic';
            export type FooterLinkKind = 'url' | 'dialog';
            export type InteractionKind = 'comment' | 'react' | 'report';
            export type PageVisibility = 'public' | 'members' | 'registrants';
            export type Permission =
                | 'platform.access-admin'
                | 'platform.view-brands'
                | 'platform.manage-brands'
                | 'platform.manage-brand-theme'
                | 'platform.manage-module-activation'
                | 'platform.view-static-pages'
                | 'platform.manage-static-pages'
                | 'platform.manage-roles'
                | 'platform.view-media'
                | 'platform.manage-media'
                | 'platform.manage-storage-settings'
                | 'platform.manage-operator'
                | 'platform.manage-footer-links'
                | 'platform.manage-brand-menu'
                | 'platform.manage-theme-catalogue'
                | 'platform.import-data'
                | 'platform.view-diagnostics'
                | 'platform.view-request-log'
                | 'platform.moderate-interactions';
            export type ReactionTarget = 'subject' | 'comment';
            export type ReportReason =
                'spam' | 'abuse' | 'personal_rights' | 'illegal' | 'other';
            export type ReportResolution =
                | 'hidden'
                | 'removed'
                | 'subject_removed'
                | 'fields_reset'
                | 'none';
            export type ReportState = 'open' | 'upheld' | 'dismissed';
            export type TimeFormat = '24h' | '12h' | 'automatic';
        }
        namespace Fulfillment {
            export type PickupHandoverLineData = {
                readonly orderLineId: string;
                readonly label: string;
                readonly quantity: number;
                readonly handedOverQuantity: number;
                readonly creditedQuantity: number;
                readonly leftQuantity: number;
                readonly prepared: boolean;
                readonly minimumAge: number | null;
            };
            export type PickupHandoverRefusal =
                | 'unavailable'
                | 'not_found'
                | 'not_paid'
                | 'no_lines'
                | 'not_of_order'
                | 'nothing_left'
                | 'already_handed_over'
                | 'too_many'
                | 'age_not_confirmed'
                | 'changed';
            export type PickupHandoverResultData = {
                readonly handedOver: boolean;
                readonly refusal: Konventix.Platform.Fulfillment.PickupHandoverRefusal | null;
                readonly message: string | null;
                readonly units: number;
                readonly order: Konventix.Platform.Fulfillment.PickupHandoverViewData | null;
            };
            export type PickupHandoverViewData = {
                readonly pickupCode: string;
                readonly orderReference: string;
                readonly buyerName: string | null;
                readonly ticketCheckedIn: boolean | null;
                readonly lines: Konventix.Platform.Fulfillment.PickupHandoverLineData[];
                readonly open: boolean;
                readonly minimumAge: number | null;
            };
        }
        namespace Rooms {
            export type RoomSubjectKind = 'event' | 'competition' | 'match';
        }
    }
}
