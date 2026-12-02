declare namespace Konventix {
    namespace Admission {
        namespace Data {
            export type A6RuleData = {
                readonly enabled: boolean | null;
                readonly routes: string[] | null;
            };
            export type AdmissionCheckpointsData = {
                readonly checkpoints: Konventix.Admission.Data.CheckpointRowData[];
            };
            export type AdmissionDoorChecksData = {
                readonly checks: Konventix.Admission.Data.EventDoorCheckData[];
                readonly maxChecks: number;
                readonly labelMax: number;
            };
            export type AdmissionLockData = {
                readonly originModule: string;
                readonly reason: string;
                readonly label: string;
                readonly lockedAt: string | null;
            };
            export type AdmissionStatsData = {
                readonly counts: Record<string, number>;
                readonly total: number;
                readonly checkedIn: number;
                readonly issuedGuests: number;
            };
            export type AssignLaneData = {
                readonly laneId: string | null;
            };
            export type AttendeeCheckInStateData = {
                readonly direction: 'in' | 'out' | null;
                readonly at: string | null;
                readonly source: 'door' | 'console' | null;
                readonly lastKnown: boolean;
            };
            export type AttendeeRowData = {
                readonly admissionId: string;
                readonly reference: string;
                readonly state: string;
                readonly holderUserId: string | null;
                readonly holderName: string | null;
                readonly holderUsername: string | null;
                readonly buyerUserId: string | null;
                readonly buyerName: string | null;
                readonly email: string | null;
                readonly ticketType: string;
                readonly seat: string | null;
                readonly seatCategory: string | null;
                readonly registrationId: string | null;
                readonly registrationShortId: string | null;
                readonly registrationStatus: string | null;
                readonly checkIn: Konventix.Admission.Data.AttendeeCheckInStateData;
                readonly canCheckIn: boolean;
                readonly canCheckOut: boolean;
                readonly owedDoorChecks: Konventix.Admission.Data.DoorCheckData[];
                readonly serial: number | null;
            };
            export type BadgeIssuanceRowData = {
                readonly id: string;
                readonly medium: 'label' | 'a6';
                readonly route:
                    'entrance' | 'console' | 'batch' | 'download' | null;
                readonly reprint: boolean;
                readonly issuedAt: string;
            };
            export type BrandBadgeRulesData = {
                readonly labelEnabled: boolean;
                readonly crewLabel: boolean | null;
                readonly fields: Record<
                    string,
                    {
                        mode: string;
                        default: boolean;
                    }
                >;
                readonly configured: boolean;
                readonly a6: Konventix.Admission.Data.A6RuleData;
                readonly crewA6: Konventix.Admission.Data.A6RuleData;
                readonly hasDocument: boolean;
            };
            export type CheckInHistoryRowData = {
                readonly id: string;
                readonly scannedAt: string;
                readonly direction: 'in' | 'out';
                readonly result: 'accepted' | 'rejected';
                readonly reason: string | null;
                readonly source: 'door' | 'console';
                readonly checkpointName: string | null;
                readonly deviceLabel: string | null;
                readonly actorUserId: string | null;
                readonly actorName: string | null;
                readonly actorUsername: string | null;
                readonly cancelledAt: string | null;
                readonly cancelledByDeviceLabel: string | null;
            };
            export type CheckInLogAnswerData = {
                readonly key: string;
                readonly outcome: 'confirmed' | 'refused';
                readonly source: 'type' | 'event';
                readonly label: string | null;
            };
            export type CheckInLogCheckpointData = {
                readonly id: string;
                readonly name: string;
            };
            export type CheckInLogRowData = {
                readonly id: string;
                readonly scannedAt: string;
                readonly direction: 'in' | 'out';
                readonly result: 'accepted' | 'rejected';
                readonly reason: string | null;
                readonly source: 'door' | 'console';
                readonly checkpointName: string | null;
                readonly deviceLabel: string | null;
                readonly consoleUserName: string | null;
                readonly consoleUserUsername: string | null;
                readonly nameTag: string | null;
                readonly holderName: string | null;
                readonly holderUsername: string | null;
                readonly ticketReference: string | null;
                readonly answers: Konventix.Admission.Data.CheckInLogAnswerData[];
                readonly cancelledAt: string | null;
                readonly cancelledByDeviceLabel: string | null;
                readonly cancelledByNameTag: string | null;
            };
            export type CheckedInCardData = {
                readonly events: Konventix.Admission.Data.CheckedInEventData[];
            };
            export type CheckedInEventData = {
                readonly brandId: string;
                readonly brandName: string;
                readonly eventId: string;
                readonly eventName: string;
                readonly checkedIn: number;
                readonly guestTickets: number;
            };
            export type CheckpointOptionData = {
                readonly id: string;
                readonly name: string;
            };
            export type CheckpointRowData = {
                readonly id: string;
                readonly name: string;
                readonly deviceCount: number;
                readonly checkInCount: number;
                readonly deletable: boolean;
                readonly handsOverPickups: boolean;
                readonly stationId: string | null;
                readonly station: Konventix.Admission.Data.StationData | null;
                readonly pickupHint: Konventix.Admission.Enums.CheckpointPickupHint | null;
                readonly lanes: Konventix.Admission.Data.LaneData[];
            };
            export type ClaimLandingData = {
                readonly linkId: string;
                readonly eventName: string | null;
                readonly eventSlug: string | null;
                readonly role: string;
                readonly managerUsername: string | null;
                readonly intendedEmail: string | null;
                readonly expiresAt: string;
                readonly alreadyHolderOfAnother: boolean;
                readonly claimUrl: string;
            };
            export type ConsoleCheckInData = {
                readonly conditions: Array<{
                    key: string;
                    outcome: 'confirmed' | 'refused';
                }>;
            };
            export type CreateEntranceDeviceData = {
                readonly label: string;
                readonly checkpointId: string | null;
                readonly expiresAt: string;
                readonly laneId: string | null;
            };
            export type CreateLabelStationData = {
                readonly label: string;
                readonly checkpointId: string | null;
                readonly rotate: number;
                readonly expiresAt: string;
                readonly laneId: string | null;
            };
            export type DoorCheckData = {
                readonly key: string;
                readonly label: string;
                readonly documentHint: string | null;
                readonly source: 'type' | 'event';
            };
            export type DoorChecksData = {
                readonly checks: Array<{
                    key: string | null;
                    label: string;
                    scope: 'first_entry' | 'every_entry';
                }>;
            };
            export type EntranceDeviceRowData = {
                readonly id: string;
                readonly label: string;
                readonly checkpointName: string | null;
                readonly checkpointId: string | null;
                readonly laneId: string | null;
                readonly laneName: string | null;
                readonly status: 'active' | 'revoked' | 'expired';
                readonly lastSeenAt: string | null;
                readonly expiresAt: string | null;
                readonly createdByName: string | null;
                readonly createdAt: string;
                readonly hasLockPin: boolean;
                readonly lockIdleMinutes: number;
            };
            export type EntranceOwedCheckData = {
                readonly key: string;
                readonly label: string;
                readonly hint: string | null;
                readonly source: 'type' | 'event';
            };
            export type EntranceSearchResultData = {
                readonly admissionId: string;
                readonly displayName: string | null;
                readonly handle: string | null;
                readonly ticketReference: string;
                readonly typeLabel: string;
                readonly state: 'valid' | 'revoked';
                readonly inside: boolean;
                readonly owedChecks: Konventix.Admission.Data.EntranceOwedCheckData[];
            };
            export type EntranceTabsData = {
                readonly eventId: string;
                readonly eventName: string;
                readonly tabs: string[];
                readonly current: string;
                readonly notice: string | null;
            };
            export type EntranceVerdictData = {
                readonly clientScanId: string;
                readonly result: 'accepted' | 'rejected';
                readonly reasonCode: string | null;
                readonly direction: 'in' | 'out';
                readonly admissionId: string;
                readonly ticketReference: string;
                readonly typeLabel: string;
                readonly dayId: string | null;
                readonly duplicate: boolean;
            };
            export type EventBadgeRulesData = {
                readonly labelEnabled: boolean | null;
                readonly crewLabel: boolean | null;
                readonly types: Record<string, boolean | null>;
                readonly fields: Record<
                    string,
                    {
                        mode: string;
                        default: boolean;
                    }
                > | null;
                readonly a6: Konventix.Admission.Data.A6RuleData;
                readonly crewA6: Konventix.Admission.Data.A6RuleData;
                readonly typesA6: Record<
                    string,
                    Konventix.Admission.Data.A6RuleData
                >;
                readonly hasDocument: boolean;
            };
            export type EventDoorCheckData = {
                readonly key: string;
                readonly label: string;
                readonly scope: 'first_entry' | 'every_entry';
            };
            export type InviteData = {
                readonly email: string | null;
            };
            export type InviteStateData = {
                readonly intendedEmail: string | null;
                readonly expiresAt: string;
                readonly url: string;
            };
            export type IssuedDevicePairingData = {
                readonly deviceId: string;
                readonly label: string;
                readonly token: string;
                readonly pairUrl: string | null;
                readonly qrSvg: string | null;
            };
            export type IssuedLabelStationData = {
                readonly stationId: string;
                readonly label: string;
                readonly token: string;
                readonly apiBase: string | null;
            };
            export type LabelBatchPlanData = {
                readonly listed: number;
                readonly listedLimited: boolean;
                readonly missing: number;
                readonly missingLimited: boolean;
                readonly limit: number;
            };
            export type LabelStationOptionData = {
                readonly id: string;
                readonly label: string;
                readonly online: boolean;
                readonly printsLabels: boolean;
            };
            export type LabelStationRowData = {
                readonly id: string;
                readonly label: string;
                readonly checkpointName: string | null;
                readonly checkpointId: string | null;
                readonly laneId: string | null;
                readonly laneName: string | null;
                readonly status: 'active' | 'revoked' | 'expired';
                readonly rotate: number;
                readonly printOnCheckIn: boolean;
                readonly lastSeenAt: string | null;
                readonly expiresAt: string | null;
                readonly createdByName: string | null;
                readonly createdAt: string;
                readonly openJobs: number;
                readonly failedJobs: number;
                readonly lastFailure: string | null;
                readonly clientVersion: string | null;
                readonly printerState:
                    'idle' | 'printing' | 'stopped' | 'unknown' | null;
                readonly labelsRemaining: number | null;
                readonly statusDetail: string | null;
                readonly statusReportedAt: string | null;
                readonly warning: 'printer_stopped' | 'not_seen' | null;
            };
            export type LaneData = {
                readonly id: string;
                readonly name: string;
                readonly deviceCount: number;
                readonly stationCount: number;
            };
            export type LaneOptionData = {
                readonly id: string;
                readonly name: string;
                readonly checkpointId: string;
            };
            export type ManagedAdmissionData = {
                readonly id: string;
                readonly role: string;
                readonly state: string;
                readonly holderUserId: string | null;
                readonly holderUsername: string | null;
                readonly isSelf: boolean;
                readonly checkedIn: boolean;
                readonly invite: Konventix.Admission.Data.InviteStateData | null;
                readonly seat: Konventix.Admission.Data.TicketSeatData | null;
                readonly locks: Konventix.Admission.Data.AdmissionLockData[];
            };
            export type MyTicketData = {
                readonly id: string;
                readonly eventId: string;
                readonly eventName: string;
                readonly eventSlug: string | null;
                readonly role: string;
                readonly state: string;
                readonly holderUsername: string | null;
                readonly assignable: boolean;
                readonly serialLabel: string | null;
            };
            export type PlaceLabelStationData = {
                readonly checkpointId: string | null;
                readonly laneId: string | null;
            };
            export type SaveCheckpointData = {
                readonly name: string;
                readonly handsOverPickups: boolean | null;
                readonly stationId: string | null;
            };
            export type SaveLaneData = {
                readonly name: string;
            };
            export type SetDeviceLockData = {
                readonly pin: string | null;
                readonly removePin: boolean;
                readonly idleMinutes: number;
            };
            export type StationData = {
                readonly id: string;
                readonly name: string;
                readonly type: string;
                readonly typeLabel: string;
                readonly onPlan: boolean;
            };
            export type TicketBadgeData = {
                readonly username: boolean;
                readonly name: boolean;
                readonly seat: boolean;
                readonly ticketType: boolean;
                readonly socialHandles: boolean;
                readonly hasUsername: boolean;
                readonly ticketTypeLocked: boolean;
                readonly modes: Record<string, string>;
                readonly qrOwn: boolean;
                readonly qr: boolean;
            };
            export type TicketDetailData = {
                readonly admissionId: string;
                readonly reference: string;
                readonly state: string;
                readonly role: string;
                readonly validFrom: string | null;
                readonly validUntil: string | null;
                readonly eventId: string;
                readonly eventName: string;
                readonly holderUserId: string | null;
                readonly holderName: string | null;
                readonly holderUsername: string | null;
                readonly buyerUserId: string | null;
                readonly buyerName: string | null;
                readonly buyerUsername: string | null;
                readonly ticketType: string;
                readonly registrationId: string | null;
                readonly registrationShortId: string | null;
                readonly registrationTypeName: string | null;
                readonly registrationStatus: string | null;
                readonly doorChecks: Konventix.Admission.Data.TicketDoorCheckData[];
                readonly history: Konventix.Admission.Data.CheckInHistoryRowData[];
                readonly badgeUrl: string | null;
                readonly canPrintBadge: boolean;
                readonly canCheckIn: boolean;
                readonly canCheckOut: boolean;
                readonly owedDoorChecks: Konventix.Admission.Data.DoorCheckData[];
                readonly locks: Konventix.Admission.Data.AdmissionLockData[];
                readonly labelAllowed: boolean;
                readonly a6Allowed: boolean;
                readonly issuances: Konventix.Admission.Data.BadgeIssuanceRowData[];
                readonly labelStations: Konventix.Admission.Data.LabelStationOptionData[];
                readonly serial: number | null;
            };
            export type TicketDoorCheckData = {
                readonly key: string;
                readonly label: string;
                readonly verification: string;
                readonly documentHint: string | null;
                readonly outcome: 'confirmed' | 'refused' | null;
            };
            export type TicketHandoutData = {
                readonly label: boolean;
                readonly a6: 'printer' | 'batch' | 'download' | 'none';
                readonly downloadUrl: string | null;
            };
            export type TicketManagerData = {
                readonly registrationId: string;
                readonly ticketCount: number;
                readonly holdsOne: boolean;
                readonly eventClosed: boolean;
                readonly admissions: Konventix.Admission.Data.ManagedAdmissionData[];
            };
            export type TicketPageData = {
                readonly id: string;
                readonly eventId: string;
                readonly eventName: string | null;
                readonly eventSlug: string | null;
                readonly eventStartsAt: string | null;
                readonly eventEndsAt: string | null;
                readonly eventTimezone: string | null;
                readonly venueLabel: string | null;
                readonly bannerUrl: string | null;
                readonly bannerAlt: string | null;
                readonly role: string;
                readonly state: string;
                readonly validRange: string;
                readonly holderUsername: string | null;
                readonly isHolder: boolean;
                readonly isManager: boolean;
                readonly checkedIn: boolean;
                readonly qrSvg: string;
                readonly doorCode: string;
                readonly seat: Konventix.Admission.Data.TicketSeatData | null;
                readonly registrationId: string | null;
                readonly assign: Konventix.Admission.Data.TicketManagerData | null;
                readonly bannerSrcset: string | null;
                readonly badge: Konventix.Admission.Data.TicketBadgeData | null;
                readonly handout: Konventix.Admission.Data.TicketHandoutData | null;
                readonly serial: number | null;
                readonly serialLabel: string | null;
            };
            export type TicketSeatData = {
                readonly bookingId: string | null;
                readonly placeRef: string | null;
                readonly placeLabel: string | null;
                readonly rowLabel: string | null;
                readonly wording: string;
            };
            export type TurnoutCardData = {
                readonly events: Konventix.Admission.Data.TurnoutEventData[];
                readonly checkedIn: number;
                readonly guestTickets: number;
            };
            export type TurnoutEventData = {
                readonly brandId: string;
                readonly brandName: string;
                readonly eventId: string;
                readonly eventName: string;
                readonly checkedIn: number;
                readonly guestTickets: number;
            };
        }
        namespace Enums {
            export type AdmissionState =
                'issued' | 'assigned' | 'revoked' | 'expired';
            export type AdmissionUnlockReason =
                'released' | 'revoked' | 'refused';
            export type BadgeMedium = 'label' | 'a6';
            export type BadgeRoute =
                'entrance' | 'console' | 'batch' | 'download';
            export type CancelRefusalReason =
                | 'not_found'
                | 'other_device'
                | 'too_late'
                | 'not_accepted'
                | 'already_cancelled';
            export type CheckInRejectionReason =
                | 'unknown_admission'
                | 'invalid_signature'
                | 'token_expired'
                | 'nonce_superseded'
                | 'admission_not_valid'
                | 'outside_event_day'
                | 'not_valid_on_this_day'
                | 'reentry_not_permitted'
                | 'wrong_event';
            export type CheckInResult = 'accepted' | 'rejected';
            export type CheckpointKind = 'door' | 'console';
            export type CheckpointPickupHint =
                'station_without_switch' | 'switch_without_station';
            export type HubAccessEndReason =
                'day_ended' | 'concluded' | 'cancelled' | 'revoked';
            export type LabelJobKind = 'first' | 'reprint' | 'test';
            export type LabelJobStatus =
                'pending' | 'fetched' | 'printed' | 'failed' | 'expired';
            export type Permission =
                | 'admission.view-admissions'
                | 'admission.assign-holder'
                | 'admission.reassign-holder'
                | 'admission.manage-checkpoints'
                | 'admission.view-check-in-log'
                | 'admission.print-badge'
                | 'admission.manage-badge-rules'
                | 'admission.check-in-attendees';
            export type PrinterState =
                'idle' | 'printing' | 'stopped' | 'unknown';
            export type ReentryPolicy =
                'once_only' | 'once_per_day' | 'unlimited';
            export type StationType =
                | 'checkin'
                | 'infopoint'
                | 'tournament_desk'
                | 'coffee_bar'
                | 'pickup';
        }
    }
}
