declare namespace Konventix {
    namespace Event {
        namespace Data {
            export type EventData = {
                readonly name: string;
                readonly slug: string;
                readonly description: string | null;
                readonly startsAt: string;
                readonly endsAt: string;
                readonly timezone: string;
                readonly visibility: Konventix.Event.Enums.EventVisibility;
                readonly reentryPolicy: Konventix.Event.Enums.ReentryPolicy;
                readonly predecessorEventId: string | null;
                readonly bannerMediaId: string | null;
                readonly ticketImageMediaId: string | null;
                readonly attendeeListVisibility: Konventix.Event.Enums.AttendeeListVisibility;
                readonly seatNamesPublic: boolean;
                readonly seatNamesAttendees: boolean;
                readonly legacySlug: string | null;
            };
            export type EventDayFormData = {
                readonly date: string;
                readonly label: string | null;
                readonly day_ends_at: string | null;
            };
            export type EventHeaderData = {
                readonly id: string;
                readonly name: string;
                readonly state: string;
                readonly startsAt: string;
                readonly endsAt: string;
                readonly timezone: string;
            };
            export type EventLandingData = {
                readonly event: Konventix.Event.Data.PublicEventData;
                readonly days: Konventix.Event.Data.PublicEventDayData[];
                readonly venues: Konventix.Event.Data.PublicEventVenueData[];
            };
            export type EventRowData = {
                readonly id: string;
                readonly name: string;
                readonly slug: string;
                readonly state: string;
                readonly startsAt: string;
                readonly timezone: string;
            };
            export type EventVenueLinkData = {
                readonly id: string;
                readonly name: string;
                readonly city: string;
                readonly isPrimary: boolean;
            };
            export type HubCatalogueEntryData = {
                readonly key: string;
                readonly label: string;
                readonly kind: 'card' | 'link';
                readonly module: string;
            };
            export type HubLayoutEntryData = {
                readonly key: string;
                readonly visible: boolean;
            };
            export type LanDetailFieldData = {
                readonly property: string;
                readonly label: string;
                readonly options: Konventix.Event.Data.LanDetailOptionData[];
            };
            export type LanDetailOptionData = {
                readonly value: number;
                readonly label: string;
            };
            export type LanDetailsCardData = {
                readonly eventId: string;
                readonly details: Konventix.Event.Data.LanDetailsData;
                readonly fields: Konventix.Event.Data.LanDetailFieldData[];
            };
            export type LanDetailsData = {
                readonly notListed: boolean;
                readonly attendanceMode: number;
                readonly sleeping: number;
                readonly hasShowers: boolean;
                readonly alcoholPolicy: number;
                readonly smokingPolicy: number;
                readonly agePolicy: number;
                readonly foodPolicy: number;
                readonly networkMbps: number | null;
                readonly internetMbps: number | null;
                readonly wifiMbps: number | null;
            };
            export type LppsBrandSettingsData = {
                readonly enabled: boolean;
                readonly steamGroupUrl: string | null;
                readonly discordInviteUrl: string | null;
            };
            export type MapLinksData = {
                readonly openStreetMapUrl: string;
                readonly googleMapsUrl: string;
                readonly appleMapsUrl: string;
                readonly geoUri: string;
            };
            export type NextEventCardData = {
                readonly events: Konventix.Event.Data.NextEventData[];
            };
            export type NextEventData = {
                readonly brandId: string;
                readonly brandName: string;
                readonly eventId: string;
                readonly eventName: string;
                readonly running: boolean;
                readonly startsAt: string;
                readonly endsAt: string;
                readonly timezone: string;
                readonly daysToStart: number | null;
                readonly url: string;
            };
            export type OpeningPeriodData = {
                readonly dayOfWeek: number;
                readonly opensAt: string;
                readonly closesAt: string;
            };
            export type PublicEventData = {
                readonly name: string;
                readonly description: string | null;
                readonly bannerUrl: string | null;
                readonly bannerAlt: string | null;
                readonly state: string;
                readonly startsAt: string;
                readonly endsAt: string;
                readonly timezone: string;
                readonly bannerSrcset: string | null;
            };
            export type PublicEventDayData = {
                readonly date: string;
                readonly sequence: number;
                readonly label: string | null;
            };
            export type PublicEventSummaryData = {
                readonly slug: string;
                readonly name: string;
                readonly description: string | null;
                readonly state: string;
                readonly startsAt: string;
                readonly endsAt: string;
                readonly timezone: string;
                readonly venue: string | null;
            };
            export type PublicEventVenueData = {
                readonly slug: string;
                readonly name: string;
                readonly addressLine1: string;
                readonly postalCode: string;
                readonly city: string;
                readonly isPrimary: boolean;
                readonly imageUrl: string | null;
                readonly imageAlt: string | null;
            };
            export type VenueAccessPlaceData = {
                readonly label: string;
                readonly address: string | null;
                readonly mapLinks: Konventix.Event.Data.MapLinksData | null;
            };
            export type VenueData = {
                readonly name: string;
                readonly addressLine1: string;
                readonly addressLine2: string | null;
                readonly postalCode: string;
                readonly city: string;
                readonly countryCode: string;
                readonly latitude: number | null;
                readonly longitude: number | null;
                readonly accessNotes: string | null;
                readonly openingTimes: Konventix.Event.Data.OpeningPeriodData[];
                readonly slug: string | null;
                readonly description: string | null;
                readonly entryLatitude: number | null;
                readonly entryLongitude: number | null;
                readonly seatPlanReference: string | null;
                readonly publicTransport: string | null;
                readonly parkingSpots: Konventix.Event.Data.VenuePlaceData[];
                readonly loadingZones: Konventix.Event.Data.VenuePlaceData[];
                readonly imageMediaIds: string[];
                readonly primaryMediaId: string | null;
            };
            export type VenueImageData = {
                readonly url: string;
                readonly alt: string | null;
            };
            export type VenueOptionData = {
                readonly id: string;
                readonly name: string;
                readonly city: string;
            };
            export type VenuePageData = {
                readonly name: string;
                readonly description: string | null;
                readonly addressLine1: string;
                readonly addressLine2: string | null;
                readonly postalCode: string;
                readonly city: string;
                readonly countryCode: string;
                readonly accessNotes: string | null;
                readonly publicTransport: string | null;
                readonly seatPlanReference: string | null;
                readonly mapLinks: Konventix.Event.Data.MapLinksData | null;
            };
            export type VenuePlaceData = {
                readonly label: string;
                readonly address: string | null;
                readonly latitude: number | null;
                readonly longitude: number | null;
            };
            export type VenueRowData = {
                readonly id: string;
                readonly name: string;
                readonly addressLine1: string;
                readonly addressLine2: string | null;
                readonly postalCode: string;
                readonly city: string;
                readonly countryCode: string;
                readonly latitude: number | null;
                readonly longitude: number | null;
                readonly accessNotes: string | null;
                readonly openingTimes: Konventix.Event.Data.OpeningPeriodData[];
                readonly slug: string | null;
                readonly description: string | null;
                readonly entryLatitude: number | null;
                readonly entryLongitude: number | null;
                readonly seatPlanReference: string | null;
                readonly publicTransport: string | null;
                readonly parkingSpots: Konventix.Event.Data.VenuePlaceData[];
                readonly loadingZones: Konventix.Event.Data.VenuePlaceData[];
                readonly imageMediaIds: string[];
                readonly primaryMediaId: string | null;
            };
            namespace Blocks {
                export type CountdownBlockData = {
                    readonly eventId: string;
                    readonly label: string | null;
                };
                export type CountdownResolvedData = {
                    readonly found: boolean;
                    readonly label: string | null;
                    readonly eventName: string | null;
                    readonly targetIso: string | null;
                    readonly slug: string | null;
                };
                export type EventHeroBlockData = {
                    readonly eventId: string;
                    readonly showCapacity: boolean;
                };
                export type EventHeroResolvedData = {
                    readonly found: boolean;
                    readonly name: string | null;
                    readonly startsAt: string | null;
                    readonly endsAt: string | null;
                    readonly timezone: string | null;
                    readonly venueCity: string | null;
                    readonly slug: string | null;
                    readonly bannerUrl: string | null;
                    readonly bannerAlt: string | null;
                    readonly capacityPercent: number | null;
                    readonly bannerSrcset: string | null;
                };
            }
        }
        namespace Enums {
            export type AttendeeListVisibility = 'off' | 'members' | 'public';
            export type EventLifecycleState =
                | 'draft'
                | 'announced'
                | 'published'
                | 'running'
                | 'concluded'
                | 'archived'
                | 'cancelled';
            export type EventVisibility = 'public' | 'unlisted';
            export type Permission =
                | 'event.view-events'
                | 'event.create-event'
                | 'event.update-event'
                | 'event.publish-event'
                | 'event.cancel-event'
                | 'event.archive-event'
                | 'event.view-venues'
                | 'event.manage-venues';
            export type ReentryPolicy =
                'once_only' | 'once_per_day' | 'unlimited';
        }
    }
}
