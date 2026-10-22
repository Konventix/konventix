declare namespace Konventix {
    namespace Sponsoring {
        namespace Data {
            export type CompetitionSponsorsPageData = {
                readonly competitionId: string;
                readonly competitionName: string;
                readonly eventName: string | null;
                readonly brandName: string;
                readonly hasEnded: boolean;
                readonly cancelled: boolean;
                readonly selected: Konventix.Sponsoring.Data.SponsorOptionData[];
                readonly available: Konventix.Sponsoring.Data.SponsorOptionData[];
            };
            export type EventSponsorSelectionInput = {
                readonly sponsorIds: string[];
            };
            export type EventSponsorsPageData = {
                readonly eventId: string;
                readonly eventName: string;
                readonly brandName: string;
                readonly hasEnded: boolean;
                readonly selected: Konventix.Sponsoring.Data.SponsorOptionData[];
                readonly available: Konventix.Sponsoring.Data.SponsorOptionData[];
            };
            export type PublicSponsorData = {
                readonly id: string;
                readonly name: string;
                readonly url: string;
                readonly logoUrl: string;
                readonly logoDarkUrl: string | null;
            };
            export type SponsorEditData = {
                readonly id: string;
                readonly name: string;
                readonly url: string;
                readonly logoMediaId: string;
                readonly logoDarkMediaId: string | null;
                readonly description: string | null;
                readonly descriptionHtml: string | null;
                readonly active: boolean;
                readonly eventCount: number;
                readonly competitionCount: number;
                readonly pageCount: number;
                readonly usages: Konventix.Platform.Data.SponsorUsageLineData[];
            };
            export type SponsorInput = {
                readonly name: string;
                readonly url: string;
                readonly logoMediaId: string;
                readonly logoDarkMediaId: string | null;
                readonly description: string | null;
                readonly active: boolean;
            };
            export type SponsorOptionData = {
                readonly id: string;
                readonly name: string;
                readonly active: boolean;
                readonly logoUrl: string | null;
            };
            export type SponsorRowData = {
                readonly id: string;
                readonly name: string;
                readonly url: string;
                readonly brandName: string;
                readonly active: boolean;
                readonly logoUrl: string | null;
                readonly eventCount: number;
            };
            export type SponsorsCardData = {
                readonly sponsors: Konventix.Sponsoring.Data.PublicSponsorData[];
            };
            namespace Blocks {
                export type SponsorHeroBlockData = {
                    readonly sponsorId: string;
                    readonly headline: string | null;
                    readonly text: string | null;
                };
                export type SponsorHeroResolvedData = {
                    readonly found: boolean;
                    readonly headline: string | null;
                    readonly textHtml: string | null;
                    readonly sponsor: Konventix.Sponsoring.Data.PublicSponsorData | null;
                };
                export type SponsorsBlockData = {
                    readonly sponsorIds: string[];
                    readonly heading: string | null;
                    readonly logoSize: Konventix.Sponsoring.Enums.SponsorLogoSize;
                };
                export type SponsorsBlockResolvedData = {
                    readonly heading: string | null;
                    readonly logoSize: Konventix.Sponsoring.Enums.SponsorLogoSize;
                    readonly sponsors: Konventix.Sponsoring.Data.PublicSponsorData[];
                };
            }
        }
        namespace Enums {
            export type Permission =
                | 'sponsoring.manage-sponsors'
                | 'sponsoring.select-event-sponsors';
            export type SponsorLogoSize = 'small' | 'large';
        }
    }
}
