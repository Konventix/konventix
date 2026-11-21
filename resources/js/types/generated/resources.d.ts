declare namespace Konventix {
    namespace Resources {
        namespace Data {
            export type AdmissionSeatRowData = {
                readonly admissionId: string;
                readonly number: number;
                readonly placeRef: string | null;
                readonly isHeld: boolean;
                readonly heldByViewer: boolean;
            };
            export type BackgroundData = {
                readonly mediaId: string;
                readonly scaleMmPerPx: number;
                readonly offsetXMm: number;
                readonly offsetYMm: number;
            };
            export type CategoryData = {
                readonly id: string;
                readonly name: string;
                readonly token: Konventix.Resources.Enums.CategoryToken;
                readonly symbol: string | null;
                readonly description: string | null;
                readonly mode: Konventix.Resources.Enums.CapacityMode;
            };
            export type CurrentPlaceData = {
                readonly placeId: string;
                readonly ref: string;
                readonly zone: string | null;
                readonly category: string;
                readonly admissionId: string | null;
            };
            export type LabelSchemaData = {
                readonly row: string;
                readonly place: string;
            };
            export type LayoutData = {
                readonly type: Konventix.Resources.Enums.LayoutKind;
                readonly spacing: number;
                readonly count: number | null;
                readonly rows: number | null;
                readonly cols: number | null;
                readonly rowSpacing: number | null;
                readonly startIndex: number;
            };
            export type LocatedPlaceData = {
                readonly id: string;
                readonly planId: string;
                readonly ref: string;
                readonly zone: string | null;
                readonly category: string;
            };
            export type LocatedRowData = {
                readonly id: string;
                readonly label: string;
                readonly placeIds: string[];
            };
            export type LocatedSeatData = {
                readonly subjectId: string;
                readonly fromRegistration: boolean;
                readonly places: Konventix.Resources.Data.LocatedPlaceData[];
                readonly row: Konventix.Resources.Data.LocatedRowData | null;
            };
            export type MoveRowData = {
                readonly seatRowId: string;
            };
            export type MySeatplanData = {
                readonly placeIds: string[];
                readonly pickerUrl: string | null;
                readonly rowPlaceIds: string[];
                readonly attendeeNames: Record<
                    string,
                    Konventix.Resources.Data.PublicSeatNameData
                >;
            };
            export type OperatorPlacementData = {
                readonly assignments: {
                    admissionId: string | null;
                    placeId: string;
                }[];
                readonly releaseAdmissionIds: string[];
            };
            export type PendingRowTicketData = {
                readonly claimId: string;
                readonly rowLabel: string | null;
                readonly seats: number;
                readonly groupName: string | null;
                readonly buyerName: string | null;
                readonly buyerUsername: string | null;
                readonly awaiting: Konventix.Resources.Enums.RowAwaiting;
                readonly dueOn: string | null;
                readonly overdue: boolean;
                readonly since: string;
                readonly registrationUrl: string | null;
                readonly listUrl: string | null;
            };
            export type PickPlacesData = {
                readonly placeIds: string[];
            };
            export type PlanAvailabilityData = {
                readonly eventId: string;
                readonly generatedAt: string;
                readonly places: Record<
                    string,
                    Konventix.Resources.Enums.PlaceState
                >;
            };
            export type PlanConflictBookingData = {
                readonly bookingId: string;
                readonly holderType: string;
                readonly registrationId: string | null;
                readonly claimId: string | null;
            };
            export type PlanConflictData = {
                readonly placeId: string;
                readonly ref: string | null;
                readonly label: string;
                readonly reason: Konventix.Resources.Enums.ConflictReason;
                readonly bookings: Konventix.Resources.Data.PlanConflictBookingData[];
                readonly rowId: string | null;
                readonly rowLabel: string | null;
            };
            export type PlanConflictResolutionData = {
                readonly placeId: string;
                readonly resolution: string;
            };
            export type PlanData = {
                readonly eventId: string;
                readonly name: string;
                readonly floorLabel: string | null;
                readonly widthMm: number;
                readonly heightMm: number;
                readonly unitDisplay: string;
                readonly snapStep: number;
                readonly venueId: string | null;
            };
            export type PlanDiffSummaryData = {
                readonly added: number;
                readonly changed: number;
                readonly removed: number;
            };
            export type PlanDocumentData = {
                readonly schema: string;
                readonly elements: Konventix.Resources.Data.PlanElementData[];
                readonly seatRows: Konventix.Resources.Data.SeatRowData[];
            };
            export type PlanEditorData = {
                readonly plan: Konventix.Resources.Data.PlanViewData;
                readonly eventId: string;
                readonly version: number;
                readonly snapStep: number;
                readonly unitDisplay: string;
                readonly publishedAt: string | null;
                readonly canReserve: boolean;
                readonly categories: Konventix.Resources.Data.CategoryData[];
                readonly occupancy: Konventix.Resources.Data.PlanOccupancyData;
                readonly venueId: string | null;
                readonly venues: Konventix.Resources.Data.PlanVenueOptionData[];
                readonly rowStates: Record<
                    string,
                    Konventix.Resources.Data.SeatRowStateData
                >;
            };
            export type PlanElementData = {
                readonly id: string;
                readonly kind: Konventix.Resources.Enums.ElementKind;
                readonly x: number;
                readonly y: number;
                readonly shape: Konventix.Resources.Data.ShapeData;
                readonly parentId: string | null;
                readonly ref: string | null;
                readonly label: string | null;
                readonly layer: string;
                readonly rotation: number;
                readonly locked: boolean;
                readonly originId: string | null;
                readonly token: Konventix.Resources.Enums.CategoryToken | null;
                readonly layout: Konventix.Resources.Data.LayoutData | null;
                readonly labelSchema: Konventix.Resources.Data.LabelSchemaData | null;
                readonly resourceTypeId: string | null;
                readonly accessible: boolean;
                readonly detached: boolean;
                readonly blocked: boolean;
                readonly seatRowId: string | null;
                readonly fixtureType: Konventix.Resources.Enums.FixtureType | null;
                readonly text: string | null;
                readonly fontSizeMm: number | null;
                readonly stationType: Konventix.Resources.Enums.StationType | null;
                readonly active: boolean | null;
            };
            export type PlanOccupancyData = {
                readonly places: Record<
                    string,
                    Konventix.Resources.Data.PlanOccupancyPlaceData
                >;
            };
            export type PlanOccupancyPlaceData = {
                readonly state: Konventix.Resources.Enums.PlaceState;
                readonly holderType: string | null;
                readonly registrationId: string | null;
                readonly bookingId: string | null;
                readonly holderName: string | null;
                readonly holderUsername: string | null;
                readonly registrationUrl: string | null;
                readonly competitionEntries: Konventix.Resources.Data.SeatCompetitionEntryData[];
                readonly seatRow: Konventix.Resources.Data.PlanOccupancySeatRowData | null;
            };
            export type PlanOccupancySeatRowData = {
                readonly id: string;
                readonly label: string;
                readonly groupName: string | null;
                readonly claimId: string;
                readonly picked: boolean;
                readonly canEditGroupName: boolean;
            };
            export type PlanOrganiserViewData = {
                readonly eventId: string;
                readonly eventName: string | null;
                readonly plans: Konventix.Resources.Data.PlanViewData[];
                readonly categories: Konventix.Resources.Data.CategoryData[];
                readonly stations: Konventix.Resources.Data.StationData[];
                readonly presets: Konventix.Resources.Data.PlanViewPresetData[];
                readonly selectedPlanId: string | null;
                readonly occupancy: Konventix.Resources.Data.PlanOccupancyData;
                readonly canManagePresets: boolean;
            };
            export type PlanRowData = {
                readonly id: string;
                readonly name: string;
                readonly eventName: string;
                readonly floorLabel: string | null;
                readonly places: number;
                readonly version: number;
                readonly publishedAt: string | null;
            };
            export type PlanSaveData = {
                readonly expectedVersion: number;
                readonly document: Konventix.Resources.Data.PlanDocumentData;
                readonly resolutions: Konventix.Resources.Data.PlanConflictResolutionData[];
            };
            export type PlanSaveResultData = {
                readonly version: number;
                readonly changedPlaceIds: string[];
                readonly warnings: Konventix.Resources.Data.PlanWarningData[];
                readonly savedAt: string;
            };
            export type PlanSeatStatsData = {
                readonly id: string;
                readonly name: string;
                readonly floorLabel: string | null;
                readonly places: number;
                readonly booked: number;
                readonly held: number;
                readonly blocked: number;
                readonly free: number;
            };
            export type PlanValidationData = {
                readonly conflicts: Konventix.Resources.Data.PlanConflictData[];
                readonly warnings: Konventix.Resources.Data.PlanWarningData[];
                readonly diff: Konventix.Resources.Data.PlanDiffSummaryData;
            };
            export type PlanVenueOptionData = {
                readonly id: string;
                readonly name: string;
                readonly isPrimary: boolean;
            };
            export type PlanViewData = {
                readonly id: string;
                readonly name: string;
                readonly floorLabel: string | null;
                readonly widthMm: number;
                readonly heightMm: number;
                readonly background: Konventix.Resources.Data.BackgroundData | null;
                readonly document: Konventix.Resources.Data.PlanDocumentData;
            };
            export type PlanViewEventData = {
                readonly id: string;
                readonly name: string;
                readonly brandName: string | null;
                readonly plans: number;
            };
            export type PlanViewPresetData = {
                readonly id: string;
                readonly planId: string;
                readonly name: string;
                readonly quarterTurns: number;
                readonly panX: number;
                readonly panY: number;
                readonly zoom: number;
                readonly stationId: string | null;
                readonly mine: boolean;
            };
            export type PlanViewPresetRenameData = {
                readonly name: string;
            };
            export type PlanViewPresetSaveData = {
                readonly name: string;
                readonly quarterTurns: number;
                readonly panX: number;
                readonly panY: number;
                readonly zoom: number;
                readonly stationId: string | null;
            };
            export type PlanWarningData = {
                readonly code: Konventix.Resources.Enums.PlanWarningCode;
                readonly placeIds: string[];
                readonly message: string;
            };
            export type PublicRowBlockData = {
                readonly placeIds: string[];
                readonly groupName: string | null;
                readonly rowLabel: string | null;
            };
            export type PublicSeatNameData = {
                readonly username: string;
                readonly profileUrl: string | null;
            };
            export type PublicSeatProfileLinksData = {
                readonly links: Record<string, string | null>;
            };
            export type PublicSeatplanBlockData = {
                readonly eventId: string;
                readonly planId: string;
                readonly showLegend: boolean;
                readonly showStations: boolean;
                readonly showAnnotations: boolean;
            };
            export type PublicSeatplanData = {
                readonly eventId: string;
                readonly plan: Konventix.Resources.Data.PlanViewData;
                readonly categories: Konventix.Resources.Data.CategoryData[];
                readonly ended: boolean;
            };
            export type PublicSeatplanEditorOptionsData = {
                readonly plans: Konventix.Resources.Data.PublicSeatplanEditorPlanData[];
            };
            export type PublicSeatplanEditorPlanData = {
                readonly id: string;
                readonly eventId: string;
                readonly name: string;
                readonly floorLabel: string | null;
                readonly eventListed: boolean;
            };
            export type PublicSeatplanOccupancyData = {
                readonly eventId: string;
                readonly planId: string;
                readonly places: Record<
                    string,
                    Konventix.Resources.Enums.PublicPlaceState
                >;
                readonly namesEnabled: boolean;
                readonly names: Record<
                    string,
                    Konventix.Resources.Data.PublicSeatNameData
                >;
                readonly rowBlocks: Konventix.Resources.Data.PublicRowBlockData[];
            };
            export type PublicSeatplanResolvedData = {
                readonly found: boolean;
                readonly planName: string | null;
                readonly floorLabel: string | null;
                readonly showLegend: boolean;
                readonly showStations: boolean;
                readonly showAnnotations: boolean;
                readonly planUrl: string | null;
                readonly occupancyUrl: string | null;
                readonly mineUrl: string | null;
                readonly profileLinksUrl: string | null;
            };
            export type RegistrationSeatCardData = {
                readonly registrantName: string | null;
                readonly registrantUsername: string | null;
                readonly canMove: boolean;
                readonly canRelease: boolean;
                readonly canPlace: boolean;
                readonly claims: Konventix.Resources.Data.RegistrationSeatClaimData[];
            };
            export type RegistrationSeatClaimData = {
                readonly claimId: string;
                readonly claimState: string;
                readonly quantity: number;
                readonly seatingMode: Konventix.Resources.Enums.SeatingMode;
                readonly isAmendment: boolean;
                readonly seats: Konventix.Resources.Data.RegistrationSeatRowData[];
                readonly admissions: Konventix.Resources.Data.RegistrationSeatTicketData[];
            };
            export type RegistrationSeatRowData = {
                readonly bookingId: string;
                readonly ref: string;
                readonly label: string;
                readonly zone: string | null;
                readonly admissionId: string | null;
                readonly holderName: string | null;
                readonly holderUsername: string | null;
            };
            export type RegistrationSeatTicketData = {
                readonly id: string;
                readonly holderName: string | null;
                readonly holderUsername: string | null;
            };
            export type ResourceTypeData = {
                readonly eventId: string;
                readonly name: string;
                readonly slug: string;
                readonly mode: Konventix.Resources.Enums.CapacityMode;
                readonly holdMinutes: number;
                readonly description: string | null;
                readonly token: Konventix.Resources.Enums.CategoryToken;
                readonly symbol: string | null;
                readonly sortOrder: number;
                readonly defaultShape: Konventix.Resources.Data.ShapeData | null;
            };
            export type ResourceTypeRowData = {
                readonly id: string;
                readonly name: string;
                readonly slug: string;
                readonly eventName: string;
                readonly mode: Konventix.Resources.Enums.CapacityMode;
                readonly token: Konventix.Resources.Enums.CategoryToken;
                readonly symbol: string | null;
                readonly sortOrder: number;
                readonly places: number;
            };
            export type RowGroupFormData = {
                readonly registrationId: string;
                readonly groupName: string | null;
                readonly rowLabel: string | null;
                readonly canEdit: boolean;
                readonly maxLength: number;
            };
            export type RowGroupNameData = {
                readonly groupName: string | null;
            };
            export type RowSeatReminderMailData = {
                readonly recipientName: string | null;
                readonly eventName: string;
                readonly eventStartsAt: string;
                readonly rowLabel: string;
                readonly groupName: string | null;
                readonly seatsToPick: number;
                readonly notHandedOut: number;
                readonly pickUrl: string | null;
                readonly ticketsUrl: string | null;
            };
            export type RowSeatUnpickedMailData = {
                readonly recipientName: string | null;
                readonly eventName: string;
                readonly eventStartsAt: string;
                readonly previousRowLabel: string;
                readonly rowLabel: string;
                readonly pickUrl: string | null;
            };
            export type RowSwitchData = {
                readonly registrationId: string;
                readonly claim: Konventix.Resources.Data.SeatClaimData;
                readonly currentRow: Konventix.Resources.Data.RowTargetData | null;
                readonly people: number;
                readonly groupName: string | null;
                readonly mayChange: boolean;
                readonly refusal: string | null;
                readonly targets: Konventix.Resources.Data.RowTargetData[];
                readonly plans: Konventix.Resources.Data.PlanViewData[];
                readonly categories: Konventix.Resources.Data.CategoryData[];
            };
            export type RowTargetData = {
                readonly id: string;
                readonly label: string;
                readonly planId: string;
                readonly planName: string;
                readonly zone: string | null;
                readonly seatCount: number;
                readonly groupsOnly: boolean;
                readonly fitsRange: boolean;
                readonly placeIds: string[];
            };
            export type RowTicketData = {
                readonly claimId: string;
                readonly registrationId: string;
                readonly registrationUrl: string | null;
                readonly buyerName: string | null;
                readonly buyerUsername: string | null;
                readonly seatRowId: string | null;
                readonly rowLabel: string | null;
                readonly groupName: string | null;
                readonly groupsOnly: boolean;
                readonly people: number;
                readonly seatCount: number;
                readonly picked: number;
                readonly status: Konventix.Resources.Enums.RowTicketStatus;
                readonly holdExpiresAt: string | null;
                readonly dueOn: string | null;
                readonly overdue: boolean;
                readonly tickets: Konventix.Resources.Data.RowTicketSeatData[];
            };
            export type RowTicketSeatData = {
                readonly admissionId: string;
                readonly number: number;
                readonly holderName: string | null;
                readonly holderUsername: string | null;
                readonly placeId: string | null;
                readonly placeRef: string | null;
                readonly bookingId: string | null;
            };
            export type SeatClaimData = {
                readonly id: string;
                readonly resourceTypeIds: string[];
                readonly categoryNames: string[];
                readonly seatingMode: Konventix.Resources.Enums.SeatingMode;
                readonly quantity: number;
                readonly state: Konventix.Resources.Enums.ClaimState;
                readonly eventName: string | null;
                readonly eventSlug: string | null;
            };
            export type SeatCompetitionEntryData = {
                readonly competitionId: string;
                readonly competitionName: string | null;
                readonly teamName: string | null;
                readonly status: Konventix.Resources.Enums.SeatCompetitionStatus;
            };
            export type SeatLocationData = {
                readonly admissions: Konventix.Resources.Data.LocatedSeatData[];
                readonly users: Konventix.Resources.Data.LocatedSeatData[];
            };
            export type SeatPickerData = {
                readonly registrationId: string;
                readonly claim: Konventix.Resources.Data.SeatClaimData;
                readonly categories: Konventix.Resources.Data.CategoryData[];
                readonly plans: Konventix.Resources.Data.PlanViewData[];
                readonly availability: Konventix.Resources.Data.PlanAvailabilityData;
                readonly currentPlaceIds: string[];
                readonly admissionId: string | null;
                readonly maxPlaces: number | null;
                readonly rowLabel: string | null;
                readonly rowPlanId: string | null;
                readonly mayPick: boolean;
                readonly eventClosed: boolean;
            };
            export type SeatRowData = {
                readonly id: string;
                readonly label: string;
                readonly groupsOnly: boolean;
            };
            export type SeatRowStateData = {
                readonly state: Konventix.Resources.Enums.SeatRowState;
                readonly claimId: string | null;
                readonly registrationId: string | null;
                readonly holderName: string | null;
                readonly holderUsername: string | null;
                readonly registrationUrl: string | null;
                readonly groupName: string | null;
            };
            export type SeatStatsData = {
                readonly plans: Konventix.Resources.Data.PlanSeatStatsData[];
                readonly unplaced: number;
                readonly total: Konventix.Resources.Data.SeatStatsTotalData;
            };
            export type SeatStatsTotalData = {
                readonly places: number;
                readonly booked: number;
                readonly held: number;
                readonly blocked: number;
                readonly free: number;
            };
            export type SeatSummaryData = {
                readonly registrationId: string;
                readonly claimState: string;
                readonly quantity: number;
                readonly placeRefs: string[];
                readonly noFreePlaces: boolean;
                readonly seatingMode: Konventix.Resources.Enums.SeatingMode;
                readonly admissions: Konventix.Resources.Data.AdmissionSeatRowData[];
                readonly categoryNames: string[];
                readonly operatorChangedAt: string | null;
                readonly row: Konventix.Resources.Data.SeatSummaryRowData | null;
                readonly eventClosed: boolean;
            };
            export type SeatSummaryRowData = {
                readonly label: string | null;
                readonly seatCount: number;
                readonly people: number;
                readonly picked: number;
                readonly groupName: string | null;
                readonly mayChange: boolean;
            };
            export type SeatsCardData = {
                readonly events: Konventix.Resources.Data.SeatsEventData[];
            };
            export type SeatsEventData = {
                readonly brandId: string;
                readonly brandName: string;
                readonly eventId: string;
                readonly eventName: string;
                readonly running: boolean;
                readonly places: number;
                readonly booked: number;
                readonly held: number;
                readonly blocked: number;
                readonly free: number;
                readonly unplaced: number;
                readonly unplacedUrl: string;
            };
            export type ShapeData = {
                readonly type: Konventix.Resources.Enums.ShapeKind;
                readonly w: number | null;
                readonly h: number | null;
                readonly radius: number | null;
                readonly rx: number | null;
                readonly ry: number | null;
                readonly points: number[][] | null;
            };
            export type StationData = {
                readonly id: string;
                readonly planId: string;
                readonly name: string;
                readonly type: Konventix.Resources.Enums.StationType;
                readonly xMm: number;
                readonly yMm: number;
                readonly headingDegrees: number;
                readonly active: boolean;
            };
            export type SwapRowSeatsData = {
                readonly firstAdmissionId: string;
                readonly secondAdmissionId: string;
            };
            export type TicketSeatActionData = {
                readonly admissionId: string;
                readonly placeLabel: string | null;
                readonly seatingMode: string;
                readonly noFreePlaces: boolean;
                readonly eventClosed: boolean;
                readonly pickUrl: string | null;
            };
            export type UnpickedRowHolderData = {
                readonly admissionId: string;
                readonly claimId: string;
                readonly rowId: string;
                readonly rowLabel: string;
                readonly groupName: string | null;
                readonly holderName: string | null;
                readonly holderUsername: string | null;
                readonly buyerName: string | null;
                readonly buyerUsername: string | null;
                readonly registrationUrl: string | null;
                readonly lastReminderAt: string | null;
            };
            export type UnplacedClaimAdmissionData = {
                readonly id: string;
                readonly holderName: string | null;
                readonly holderUsername: string | null;
            };
            export type UnplacedClaimRowData = {
                readonly id: string;
                readonly registrationId: string;
                readonly registrationUrl: string | null;
                readonly registrantName: string | null;
                readonly registrantUsername: string | null;
                readonly quantity: number;
                readonly seatingMode: 'pick' | 'assign';
                readonly categoryNames: string[];
                readonly createdAt: string | null;
                readonly partial: boolean;
                readonly isRowTicket: boolean;
                readonly admissions: Konventix.Resources.Data.UnplacedClaimAdmissionData[];
            };
        }
        namespace Enums {
            export type BookingState =
                'held' | 'confirmed' | 'released' | 'cancelled' | 'expired';
            export type CapacityMode = 'unit' | 'quantity';
            export type CategoryToken =
                | 'chart-1'
                | 'chart-2'
                | 'chart-3'
                | 'chart-4'
                | 'chart-5'
                | 'accent'
                | 'success'
                | 'warning'
                | 'danger';
            export type ClaimState = 'unplaced' | 'placed' | 'released';
            export type ConflictReason =
                'deleted' | 'category_changed' | 'blocked' | 'row_booked';
            export type ElementKind =
                | 'zone'
                | 'group'
                | 'place'
                | 'fixture'
                | 'annotation'
                | 'station';
            export type FixtureType =
                'table' | 'counter' | 'stage' | 'wall' | 'pillar' | 'custom';
            export type LayoutKind = 'linear' | 'grid';
            export type Permission =
                | 'resources.view-resources'
                | 'resources.manage-resource-types'
                | 'resources.manage-plans'
                | 'resources.book-on-behalf'
                | 'resources.release-bookings';
            export type PlaceState =
                | 'free'
                | 'mine'
                | 'held'
                | 'booked'
                | 'unavailable'
                | 'row-reserved'
                | 'groups-reserved';
            export type PlanVersionSource = 'editor' | 'import' | 'copy';
            export type PlanWarningCode =
                | 'overlap'
                | 'outside_zone'
                | 'row_mixed_categories'
                | 'row_groups_only_occupied';
            export type PublicPlaceState = 'free' | 'occupied' | 'blocked';
            export type RowAwaiting =
                'approval' | 'bank_transfer' | 'on_site' | 'invoice';
            export type RowReminderStage = '7d' | '1d';
            export type RowTicketStatus =
                | 'seated'
                | 'held'
                | 'awaiting_approval'
                | 'awaiting_invoice'
                | 'awaiting_transfer'
                | 'awaiting_door_payment'
                | 'awaiting_confirmation'
                | 'awaiting_payment'
                | 'without_row';
            export type SeatCompetitionStatus =
                | 'incomplete'
                | 'entered'
                | 'checked_in'
                | 'playing'
                | 'finished'
                | 'withdrawn'
                | 'disqualified'
                | 'cancelled';
            export type SeatRowState = 'empty' | 'held' | 'booked';
            export type SeatingMode = 'pick' | 'assign';
            export type ShapeKind = 'point' | 'rect' | 'ellipse' | 'polygon';
            export type StationType =
                | 'checkin'
                | 'infopoint'
                | 'tournament_desk'
                | 'coffee_bar'
                | 'pickup';
        }
    }
}
