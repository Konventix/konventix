declare namespace Konventix {
    namespace Admission {
        namespace Data {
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
            };
            export type BadgeLayoutData = {
                readonly size: string;
                readonly orientation: string;
                readonly logoMediaId: string | null;
                readonly backgroundMediaId: string | null;
                readonly accentColor: string;
                readonly showRole: boolean;
                readonly showQrCode: boolean;
                readonly footerText: string | null;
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
                readonly nameTag: string | null;
                readonly holderName: string | null;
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
                readonly status: 'active' | 'revoked' | 'expired';
                readonly lastSeenAt: string | null;
                readonly expiresAt: string | null;
                readonly createdByName: string | null;
                readonly createdAt: string;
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
            };
            export type MyTicketData = {
                readonly id: string;
                readonly eventId: string;
                readonly eventName: string;
                readonly eventSlug: string | null;
                readonly role: string;
                readonly state: string;
                readonly holderUsername: string | null;
            };
            export type SaveCheckpointData = {
                readonly name: string;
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
                readonly canCheckIn: boolean;
                readonly canCheckOut: boolean;
                readonly owedDoorChecks: Konventix.Admission.Data.DoorCheckData[];
            };
            export type TicketDoorCheckData = {
                readonly key: string;
                readonly label: string;
                readonly verification: string;
                readonly documentHint: string | null;
                readonly outcome: 'confirmed' | 'refused' | null;
            };
            export type TicketManagerData = {
                readonly registrationId: string;
                readonly ticketCount: number;
                readonly holdsOne: boolean;
                readonly admissions: Konventix.Admission.Data.ManagedAdmissionData[];
            };
            export type TicketPageData = {
                readonly id: string;
                readonly eventId: string;
                readonly eventName: string | null;
                readonly eventSlug: string | null;
                readonly eventWhen: string | null;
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
            };
            export type TicketSeatData = {
                readonly bookingId: string;
                readonly placeRef: string | null;
                readonly placeLabel: string;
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
            export type HubAccessEndReason =
                'day_ended' | 'concluded' | 'cancelled' | 'revoked';
            export type Permission =
                | 'admission.view-admissions'
                | 'admission.assign-holder'
                | 'admission.reassign-holder'
                | 'admission.manage-checkpoints'
                | 'admission.view-check-in-log'
                | 'admission.print-badge'
                | 'admission.check-in-attendees';
            export type ReentryPolicy =
                'once_only' | 'once_per_day' | 'unlimited';
        }
    }
    namespace Agenda {
        namespace Data {
            export type AgendaItemData = {
                readonly id: string | null;
                readonly title: string;
                readonly description: string | null;
                readonly trackId: string | null;
                readonly locationId: string | null;
                readonly locationNote: string | null;
                readonly speaker: string | null;
                readonly startsAt: string | null;
                readonly endsAt: string | null;
                readonly competitionPause: string | null;
                readonly competitionPauseFactor: number | null;
            };
            export type CompetitionEntryData = {
                readonly competitionId: string;
                readonly trackId: string | null;
                readonly position: number;
            };
            export type CompetitionSelectionRowData = {
                readonly competitionId: string;
                readonly name: string;
                readonly startsAt: string | null;
                readonly cancelled: boolean;
                readonly withdrawn: boolean;
                readonly selected: boolean;
                readonly trackId: string | null;
                readonly position: number;
            };
            export type LocationData = {
                readonly id: string | null;
                readonly name: string;
                readonly venueId: string | null;
                readonly position: number;
            };
            export type NowNextCardData = {
                readonly now: Konventix.Agenda.Data.ProgrammeCellData | null;
                readonly next: Konventix.Agenda.Data.ProgrammeCellData | null;
                readonly programmeUrl: string;
            };
            export type ProgrammeCellData = {
                readonly itemId: string;
                readonly title: string;
                readonly speaker: string | null;
                readonly location: string | null;
                readonly startsAt: string | null;
                readonly endsAt: string | null;
                readonly rowSpan: number;
                readonly cancelled: boolean;
                readonly cancelledReason: string | null;
                readonly kind: Konventix.Agenda.Enums.ProgrammeEntryKind;
                readonly url: string | null;
            };
            export type ProgrammeDayData = {
                readonly dayId: string;
                readonly label: string;
                readonly date: string;
                readonly trackNames: string[];
                readonly rows: Konventix.Agenda.Data.ProgrammeRowData[];
                readonly untracked: Konventix.Agenda.Data.ProgrammeCellData[];
            };
            export type ProgrammeRowData = {
                readonly time: string;
                readonly cells: Konventix.Agenda.Data.ProgrammeCellData[][];
            };
            export type TrackData = {
                readonly id: string | null;
                readonly name: string;
                readonly position: number;
            };
        }
        namespace Enums {
            export type CompetitionBlockState = 'published' | 'cancelled';
            export type CompetitionPauseFlag = 'stop' | 'slow';
            export type ItemState = 'draft' | 'published' | 'cancelled';
            export type Permission = 'agenda.manage-agenda';
            export type ProgrammeEntryKind = 'item' | 'competition';
        }
    }
    namespace Commerce {
        namespace Data {
            export type AddToCartData = {
                readonly variantId: string;
                readonly quantity: number;
            };
            export type AvailableCouponData = {
                readonly code: string;
                readonly name: string;
                readonly summary: string;
                readonly validUntil: string | null;
            };
            export type BankTransferDetailsData = {
                readonly accountHolder: string;
                readonly iban: string;
                readonly bic: string | null;
                readonly bankName: string;
                readonly paymentWindowDays: number;
            };
            export type BankTransferInstructionsData = {
                readonly accountHolder: string;
                readonly iban: string;
                readonly ibanGrouped: string;
                readonly bic: string | null;
                readonly bankName: string;
                readonly amount: string;
                readonly currency: string;
                readonly dueOn: string | null;
                readonly purpose: string;
                readonly purposeIsInvoiceNumber: boolean;
            };
            export type BankTransferMailData = {
                readonly orderNumberShort: string;
                readonly recipientName: string | null;
                readonly accountHolder: string;
                readonly iban: string;
                readonly bic: string | null;
                readonly bankName: string;
                readonly amount: string;
                readonly currency: string;
                readonly dueOn: string | null;
                readonly purpose: string;
                readonly invoiceNumber: string | null;
                readonly giroCodeAttached: boolean;
                readonly orderUrl: string;
                readonly ordersUrl: string;
            };
            export type BillingPartyData = {
                readonly organizationName: string | null;
                readonly recipientName: string | null;
                readonly email: string | null;
                readonly addressLine: string | null;
                readonly postalCode: string | null;
                readonly city: string | null;
                readonly countryCode: string | null;
                readonly vatId: string | null;
            };
            export type CartCouponData = {
                readonly id: string;
                readonly code: string;
                readonly name: string;
                readonly discountGross: string;
            };
            export type CartData = {
                readonly lines: Konventix.Commerce.Data.CartLineData[];
                readonly removedLines: Konventix.Commerce.Data.RemovedCartLineData[];
                readonly totalNet: string;
                readonly totalTax: string;
                readonly totalGross: string;
                readonly currency: string;
                readonly expiresAt: string | null;
                readonly accounts: Konventix.Commerce.Data.CheckoutAccountData[];
                readonly billingAddressRequired: boolean;
                readonly smallBusinessScheme: boolean;
                readonly subtotalGross: string;
                readonly coupons: Konventix.Commerce.Data.CartCouponData[];
                readonly availableCoupons: Konventix.Commerce.Data.AvailableCouponData[];
                readonly droppedCoupons: Konventix.Commerce.Data.DroppedCouponData[];
                readonly acceptsCodes: boolean;
                readonly zeroTotal: boolean;
                readonly expiredRecently: boolean;
            };
            export type CartLineData = {
                readonly id: string;
                readonly kind: string;
                readonly label: string;
                readonly quantity: number;
                readonly unitAmountNet: string;
                readonly unitAmountGross: string;
                readonly lineGross: string;
                readonly canChangeQuantity: boolean;
                readonly maxQuantity: number | null;
                readonly url: string | null;
                readonly ageRestriction: Konventix.Commerce.Enums.AgeRestriction | null;
                readonly preOrderClosed: boolean;
            };
            export type CartLineQuantityData = {
                readonly quantity: number;
            };
            export type CheckoutAccountData = {
                readonly id: string;
                readonly provider: string;
                readonly label: string;
            };
            export type CommerceBrandSettingsData = {
                readonly reversalRepaymentDays: number;
            };
            export type ConnectBankTransferData = {
                readonly brandId: string;
                readonly checkoutLabel: string | null;
                readonly accountHolder: string;
                readonly iban: string;
                readonly bic: string | null;
                readonly bankName: string;
                readonly paymentWindowDays: number;
            };
            export type ConnectOnSiteData = {
                readonly brandId: string;
                readonly checkoutLabel: string | null;
                readonly instructions: string | null;
            };
            export type CouponAudienceData = {
                readonly rule: Konventix.Commerce.Enums.CouponAudienceRule;
                readonly eventId: string;
            };
            export type CouponCodeRowData = {
                readonly id: string;
                readonly code: string;
                readonly personal: boolean;
                readonly ownerName: string | null;
                readonly ownerEmail: string | null;
                readonly maxUses: number | null;
                readonly uses: number;
                readonly disabled: boolean;
            };
            export type CouponEditorData = {
                readonly id: string;
                readonly brandName: string;
                readonly name: string;
                readonly kind: string;
                readonly value: string;
                readonly combinable: boolean;
                readonly startsAt: string;
                readonly endsAt: string | null;
                readonly minOrderGross: string | null;
                readonly maxUses: number | null;
                readonly maxUsesPerPerson: number | null;
                readonly maxUnitsPerOrder: number | null;
                readonly status: string;
                readonly targets: {
                    kind: string;
                    targetId: string;
                    label: string | null;
                }[];
                readonly audiences: {
                    rule: string;
                    eventId: string;
                    label: string | null;
                }[];
                readonly uses: number;
                readonly codes: number;
            };
            export type CouponRedemptionRowData = {
                readonly id: string;
                readonly code: string;
                readonly payerName: string | null;
                readonly orderId: string | null;
                readonly orderUrl: string | null;
                readonly discountGross: string;
                readonly currency: string;
                readonly state: string;
                readonly releasedReason: string | null;
                readonly createdAt: string;
                readonly canGiveBack: boolean;
            };
            export type CouponRowData = {
                readonly id: string;
                readonly name: string;
                readonly brandName: string;
                readonly summary: string;
                readonly targets: string;
                readonly audience: string | null;
                readonly startsAt: string;
                readonly endsAt: string | null;
                readonly uses: number;
                readonly maxUses: number | null;
                readonly status: string;
                readonly discountGrossSpent: string;
                readonly currency: string;
            };
            export type CouponTargetData = {
                readonly kind: Konventix.Commerce.Enums.CouponTargetKind;
                readonly targetId: string;
            };
            export type CreditNoteMailData = {
                readonly creditNoteNumber: string;
                readonly invoiceNumber: string | null;
                readonly recipientName: string;
                readonly sellerName: string;
                readonly totalGross: string;
                readonly currency: string;
                readonly reasonLabelDe: string;
                readonly reasonLabelEn: string;
                readonly issuedOn: string;
            };
            export type DroppedCouponData = {
                readonly code: string;
                readonly reason: string;
            };
            export type MyCouponData = {
                readonly id: string;
                readonly code: string;
                readonly name: string;
                readonly summary: string;
                readonly appliesTo: string[];
                readonly validFrom: string;
                readonly validUntil: string | null;
                readonly status: string;
            };
            export type MyCreditNoteData = {
                readonly number: string;
                readonly issuedOn: string;
                readonly totalGross: string;
                readonly currency: string;
                readonly documentUrl: string | null;
            };
            export type MyOrderData = {
                readonly id: string;
                readonly placedAt: string;
                readonly settlesType: string;
                readonly settlesId: string;
                readonly settlesLabel: string;
                readonly status: Konventix.Commerce.Enums.OrderStatus;
                readonly currency: string;
                readonly totalGross: string;
                readonly invoiceNumber: string | null;
                readonly invoicePaid: boolean;
                readonly payUrl: string | null;
                readonly documentUrl: string | null;
                readonly lines: Konventix.Commerce.Data.MyOrderLineData[];
                readonly creditNotes: Konventix.Commerce.Data.MyCreditNoteData[];
                readonly settledExternally: Konventix.Commerce.Data.MySettledExternallyData | null;
            };
            export type MyOrderDetailData = {
                readonly id: string;
                readonly placedAt: string;
                readonly settlesType: string;
                readonly settlesId: string;
                readonly settlesLabel: string;
                readonly status: Konventix.Commerce.Enums.OrderStatus;
                readonly currency: string;
                readonly totalNet: string;
                readonly totalTax: string;
                readonly totalGross: string;
                readonly smallBusinessScheme: boolean;
                readonly invoiceNumber: string | null;
                readonly invoicePaid: boolean;
                readonly payUrl: string | null;
                readonly documentUrl: string | null;
                readonly lines: Konventix.Commerce.Data.MyOrderLineData[];
                readonly creditNotes: Konventix.Commerce.Data.MyCreditNoteData[];
                readonly paymentStatus: Konventix.Commerce.Enums.PaymentStatus | null;
                readonly paidAt: string | null;
                readonly billingParty: Konventix.Commerce.Data.BillingPartyData | null;
                readonly repayDueOn: string | null;
                readonly settledExternally: Konventix.Commerce.Data.MySettledExternallyData | null;
                readonly awaitingSettlementVia: string | null;
                readonly bankTransfer: Konventix.Commerce.Data.BankTransferInstructionsData | null;
                readonly giroCodeSvg: string | null;
                readonly onSite: Konventix.Commerce.Data.OnSiteInstructionsData | null;
                readonly invoiceFollows: boolean;
                readonly settlementOverdue: boolean;
                readonly subtotalGross: string | null;
                readonly coupons: {
                    code: string;
                    discountGross: string;
                }[];
                readonly paymentProviderLabel: string | null;
                readonly paymentMethodLabel: string | null;
                readonly paymentReference: string | null;
            };
            export type MyOrderLineData = {
                readonly label: string;
                readonly quantity: number;
                readonly lineGross: string;
                readonly kind: string | null;
                readonly registrationUrl: string | null;
                readonly productUrl: string | null;
                readonly listGross: string | null;
            };
            export type MySettledExternallyData = {
                readonly source: string;
                readonly settledAt: string;
            };
            export type OnSiteDetailsData = {
                readonly instructions: string | null;
            };
            export type OnSiteInstructionsData = {
                readonly amount: string;
                readonly currency: string;
                readonly reference: string;
                readonly instructions: string | null;
            };
            export type OnSiteMailData = {
                readonly orderNumberShort: string;
                readonly recipientName: string | null;
                readonly amount: string;
                readonly currency: string;
                readonly reference: string;
                readonly instructions: string | null;
                readonly orderUrl: string;
                readonly ordersUrl: string;
            };
            export type OperationsNoticeData = {
                readonly kind: Konventix.Commerce.Enums.OperationsNoticeKind;
                readonly title: string;
                readonly detail: string;
                readonly url: string;
            };
            export type OrderConfirmationMailData = {
                readonly orderNumberShort: string;
                readonly recipientName: string | null;
                readonly placedAt: string;
                readonly lines: {
                    label: string;
                    quantity: number;
                    lineGross: string;
                }[];
                readonly totalGross: string;
                readonly currency: string;
                readonly paid: boolean;
                readonly reservationUntil: string | null;
                readonly ordersUrl: string;
                readonly orderUrl: string;
                readonly payUrl: string | null;
                readonly subtotalGross: string | null;
                readonly coupons: {
                    code: string;
                    discountGross: string;
                }[];
            };
            export type OrderCreditLineData = {
                readonly id: string;
                readonly label: string;
                readonly quantity: number;
                readonly unitAmountNet: string;
                readonly taxRate: string;
                readonly lineNet: string;
                readonly lineGross: string;
                readonly creditedQuantity: number;
                readonly remainingQuantity: number;
                readonly stockReleasable: number;
                readonly listGross: string | null;
                readonly discounts: {
                    code: string;
                    discountNet: string;
                    discountGross: string;
                }[];
                readonly kind: string | null;
                readonly hasDeposit: boolean;
            };
            export type OrderReversalData = {
                readonly id: string;
                readonly provider: string;
                readonly kind: Konventix.Commerce.Enums.ReversalKind;
                readonly status: Konventix.Commerce.Enums.ReversalStatus;
                readonly amount: string;
                readonly currency: string;
                readonly providerReference: string;
                readonly reasonCode: string | null;
                readonly feeAmount: string | null;
                readonly occurredAt: string;
                readonly finalizedAt: string | null;
                readonly repayDueOn: string | null;
            };
            export type PaymentFailedMailData = {
                readonly orderNumberShort: string;
                readonly reason: string;
                readonly retryUrl: string;
                readonly ordersUrl: string;
                readonly orderUrl: string;
                readonly payBy: string | null;
            };
            export type PaymentReceivedMailData = {
                readonly orderNumberShort: string;
                readonly recipientName: string | null;
                readonly amount: string;
                readonly currency: string;
                readonly receivedOn: string;
                readonly paidVia: string;
                readonly invoiceNumber: string | null;
                readonly orderUrl: string;
                readonly ordersUrl: string;
            };
            export type PaymentReversedMailData = {
                readonly orderNumberShort: string;
                readonly amount: string;
                readonly currency: string;
                readonly reasonDe: string;
                readonly reasonEn: string;
                readonly dueOn: string;
                readonly payUrl: string | null;
                readonly ordersUrl: string;
                readonly orderUrl: string;
                readonly bankTransfer: Konventix.Commerce.Data.BankTransferInstructionsData | null;
            };
            export type ProductCategoryData = {
                readonly id: string;
                readonly brandId: string;
                readonly brandName: string;
                readonly name: string;
                readonly slug: string;
                readonly position: number;
                readonly description: string | null;
                readonly defaultPreOrderDeadlineAt: string | null;
                readonly productCount: number;
            };
            export type ProductCategoryRowData = {
                readonly id: string;
                readonly name: string;
                readonly slug: string;
                readonly brandName: string;
                readonly position: number;
                readonly productCount: number;
                readonly defaultPreOrderDeadlineAt: string | null;
            };
            export type ProductData = {
                readonly id: string;
                readonly brandId: string;
                readonly brandName: string;
                readonly eventId: string | null;
                readonly name: string;
                readonly slug: string;
                readonly description: string | null;
                readonly imageMediaId: string | null;
                readonly taxClass: Konventix.Commerce.Enums.TaxClass;
                readonly unitAmountNet: string;
                readonly priceDisplay: Konventix.Commerce.Enums.PriceDisplay;
                readonly published: boolean;
                readonly variants: Konventix.Commerce.Data.ProductVariantData[];
                readonly categoryId: string | null;
                readonly ageRestriction: Konventix.Commerce.Enums.AgeRestriction;
                readonly preOrderDeadlineAt: string | null;
                readonly depositNet: string | null;
            };
            export type ProductRowData = {
                readonly id: string;
                readonly name: string;
                readonly slug: string;
                readonly brandName: string;
                readonly unitAmountNet: string;
                readonly priceDisplay: Konventix.Commerce.Enums.PriceDisplay;
                readonly published: boolean;
                readonly updatedAt: string | null;
                readonly categoryName: string | null;
            };
            export type ProductVariantData = {
                readonly id: string | null;
                readonly label: string | null;
                readonly sku: string | null;
                readonly unitAmountNet: string | null;
                readonly stockCapacity: number;
                readonly position: number;
                readonly remaining: number | null;
                readonly depositNet: string | null;
            };
            export type RegistrationCartSettlementData = {
                readonly status: string;
                readonly currency: string;
                readonly totalGross: string;
                readonly expiresAt: string | null;
                readonly cartUrl: string | null;
                readonly ordersUrl: string | null;
                readonly orderUrl: string | null;
            };
            export type RegistrationSettlementData = {
                readonly orderId: string;
                readonly status: string;
                readonly currency: string;
                readonly totalGross: string;
                readonly payUrl: string | null;
                readonly repayDueOn: string | null;
                readonly invoiceNumber: string | null;
                readonly issuedOn: string | null;
                readonly dueOn: string | null;
                readonly documentUrl: string | null;
                readonly orderUrl: string | null;
            };
            export type RemovedCartLineData = {
                readonly id: string;
                readonly kind: string;
                readonly label: string;
                readonly quantity: number;
                readonly url: string | null;
            };
            export type RevenueBrandData = {
                readonly brandId: string;
                readonly brandName: string;
                readonly paid: string;
                readonly refunded: string;
                readonly open: string;
            };
            export type RevenueCardData = {
                readonly timezone: string;
                readonly bucket: string;
                readonly buckets: string[];
                readonly currencies: Konventix.Commerce.Data.RevenueCurrencyData[];
            };
            export type RevenueCurrencyData = {
                readonly currency: string;
                readonly paid: number[];
                readonly refunded: number[];
                readonly totalPaid: string;
                readonly totalRefunded: string;
                readonly open: string;
                readonly breakdown: Konventix.Commerce.Data.RevenueBrandData[];
            };
            export type SaveCouponData = {
                readonly name: string;
                readonly kind: Konventix.Commerce.Enums.CouponKind;
                readonly value: string;
                readonly combinable: boolean;
                readonly startsAt: string;
                readonly endsAt: string | null;
                readonly minOrderGross: string | null;
                readonly maxUses: number | null;
                readonly maxUsesPerPerson: number | null;
                readonly maxUnitsPerOrder: number | null;
                readonly targets: Konventix.Commerce.Data.CouponTargetData[];
                readonly audiences: Konventix.Commerce.Data.CouponAudienceData[];
            };
            export type SaveProductData = {
                readonly name: string;
                readonly slug: string;
                readonly description: string | null;
                readonly eventId: string | null;
                readonly imageMediaId: string | null;
                readonly taxClass: Konventix.Commerce.Enums.TaxClass;
                readonly unitAmountNet: string;
                readonly priceDisplay: Konventix.Commerce.Enums.PriceDisplay;
                readonly published: boolean;
                readonly stockCapacity: number | null;
                readonly variants: Konventix.Commerce.Data.ProductVariantData[];
                readonly categoryId: string | null;
                readonly ageRestriction: Konventix.Commerce.Enums.AgeRestriction;
                readonly preOrderDeadlineAt: string | null;
                readonly depositNet: string | null;
            };
            export type SaveStripeSettingsData = {
                readonly secretKey: string;
                readonly webhookSecret: string;
                readonly publishableKey: string | null;
            };
            export type ShopCategoryData = {
                readonly id: string;
                readonly name: string;
                readonly description: string | null;
            };
            export type ShopProductData = {
                readonly id: string;
                readonly name: string;
                readonly slug: string;
                readonly description: string | null;
                readonly imageUrl: string | null;
                readonly unitAmountNet: string;
                readonly unitAmountGross: string;
                readonly priceDisplay: Konventix.Commerce.Enums.PriceDisplay;
                readonly smallBusinessScheme: boolean;
                readonly soldOut: boolean;
                readonly variants: Konventix.Commerce.Data.ShopVariantData[];
                readonly category: Konventix.Commerce.Data.ShopCategoryData | null;
                readonly ageRestriction: Konventix.Commerce.Enums.AgeRestriction;
                readonly preOrderDeadlineAt: string | null;
                readonly preOrderClosed: boolean;
                readonly depositNet: string | null;
                readonly depositGross: string | null;
            };
            export type ShopVariantData = {
                readonly id: string;
                readonly label: string | null;
                readonly unitAmountNet: string;
                readonly unitAmountGross: string;
                readonly remaining: number;
                readonly depositNet: string | null;
                readonly depositGross: string | null;
            };
            export type StripeSetupData = {
                readonly webhookUrl: string;
                readonly events: string[];
                readonly configured: boolean;
                readonly secretKeySet: boolean;
                readonly webhookSecretSet: boolean;
                readonly source: string;
                readonly mode: string | null;
                readonly lastFour: string | null;
                readonly publishableKeySet: boolean;
                readonly liveKeyOffProduction: boolean;
                readonly secretGroupHint: string;
            };
            export type UnappliedPaymentData = {
                readonly id: string;
                readonly provider: string;
                readonly amount: string;
                readonly currency: string;
                readonly externalId: string | null;
                readonly receivedAt: string | null;
            };
            export type UpdateSettlementAccountLabelData = {
                readonly checkoutLabel: string | null;
                readonly statementDescriptorSuffix: undefined | string | null;
            };
            export type WaitingRoomSettingsData = {
                readonly admitPerInterval: number;
                readonly admissionTtlMinutes: number;
            };
            export type WaitingRoomStatusData = {
                readonly position: number | null;
                readonly admitted: boolean;
                readonly redirectTo: string | null;
                readonly depth: number;
            };
        }
        namespace Enums {
            export type AgeRestriction = 'none' | '16' | '18';
            export type CartLineKind = 'product' | 'registration';
            export type CartStatus = 'open' | 'expired' | 'checked_out';
            export type CouponAudienceRule =
                'event_audience' | 'event_attended';
            export type CouponKind =
                | 'target_price'
                | 'percent'
                | 'amount_per_unit'
                | 'amount_per_order';
            export type CouponRedemptionState =
                'reserved' | 'spent' | 'released';
            export type CouponRefusal =
                | 'unknown'
                | 'disabled'
                | 'not_started'
                | 'expired'
                | 'exhausted'
                | 'per_person_exhausted'
                | 'audience'
                | 'no_eligible_line'
                | 'min_order'
                | 'not_combinable';
            export type CouponStatus =
                | 'active'
                | 'scheduled'
                | 'expired'
                | 'switched_off'
                | 'archived';
            export type CouponTargetKind =
                'event' | 'registration_type' | 'product' | 'product_variant';
            export type HostedPaymentState =
                | 'paid'
                | 'not_paid'
                | 'in_flight'
                | 'unreachable'
                | 'unprobed'
                | 'unanswerable';
            export type OperationsNoticeKind =
                | 'stock-exhausted'
                | 'payment-failed'
                | 'payment-reconciled'
                | 'payment-reversed'
                | 'dispute-opened'
                | 'payment-unapplied'
                | 'unit-refund-failed'
                | 'sweep-cancelled-unsettled'
                | 'legacy-payment-reversal'
                | 'deferred-order-placed';
            export type OrderStatus =
                | 'pending'
                | 'paid'
                | 'cancelled'
                | 'refunded'
                | 'payment_reversed';
            export type PaymentMethod =
                'bank_transfer' | 'cash' | 'card_terminal' | 'other';
            export type PaymentStatus =
                'pending' | 'succeeded' | 'failed' | 'expired' | 'reversed';
            export type Permission =
                | 'commerce.view-orders'
                | 'commerce.view-invoices'
                | 'commerce.issue-invoices'
                | 'commerce.book-manual-payment'
                | 'commerce.issue-refunds'
                | 'commerce.issue-credit-notes'
                | 'commerce.run-dunning'
                | 'commerce.manage-coupons'
                | 'commerce.manage-settlement-account'
                | 'commerce.manage-brand-settings'
                | 'commerce.export-bookkeeping'
                | 'commerce.view-products'
                | 'commerce.manage-products'
                | 'commerce.manage-waiting-room';
            export type PriceDisplay = 'net' | 'gross';
            export type RefundReason =
                | 'customer-request'
                | 'event-cancelled'
                | 'duplicate-payment'
                | 'goodwill';
            export type ReversalKind =
                'return' | 'dispute' | 'external_refund' | 'refund';
            export type ReversalStatus = 'open' | 'final' | 'withdrawn';
            export type TaxClass = 'standard' | 'reduced';
            export type TaxTreatment =
                'standard' | 'reverse_charge' | 'small_business';
        }
    }
    namespace Community {
        namespace Data {
            export type HiddenProfileData = {
                readonly id: string;
                readonly brandId: string;
                readonly brandName: string;
                readonly username: string;
                readonly displayName: string;
                readonly hiddenAt: string;
                readonly hiddenReason: string | null;
            };
            export type ModerationLineData = {
                readonly id: string;
                readonly authorUserId: string | null;
                readonly authorDisplayName: string | null;
                readonly username: string | null;
                readonly body: string;
                readonly postedAt: string;
                readonly removedAt: string | null;
                readonly removedReason: string | null;
            };
            export type ModerationMuteData = {
                readonly userId: string;
                readonly displayName: string | null;
                readonly username: string | null;
                readonly reason: string;
                readonly expiresAt: string | null;
                readonly mutedAt: string;
            };
            export type ModerationRoomData = {
                readonly id: string;
                readonly lockedAt: string | null;
                readonly lockedReason: string | null;
                readonly closedAt: string | null;
            };
            export type MuteData = {
                readonly reason: string;
                readonly minutes: number | null;
            };
            export type PostMessageData = {
                readonly body: string;
            };
            export type RoomHeartbeatData = {
                readonly leave: boolean;
                readonly presence: Konventix.Community.Data.ShoutboxPresenceData[];
                readonly hub: Konventix.Community.Data.ShoutboxPresenceData[];
                readonly state: Konventix.Community.Data.RoomLiveStateData | null;
            };
            export type RoomLiveStateData = {
                readonly notice: string | null;
                readonly mute: string | null;
                readonly retryAfterSeconds: number | null;
            };
            export type RoomSnapshotData = {
                readonly roomId: string;
                readonly channel: string;
                readonly kind: Konventix.Platform.Rooms.RoomSubjectKind;
                readonly lines: Array<
                    | Konventix.Community.Data.ShoutboxLineData
                    | Konventix.Community.Data.ShoutboxTombstoneData
                >;
                readonly hasOlder: boolean;
                readonly notice: string | null;
                readonly mute: string | null;
                readonly retryAfterSeconds: number | null;
                readonly maxLength: number;
                readonly syncedAt: string;
                readonly canWrite: boolean;
                readonly canModerate: boolean;
                readonly readOnlyReason: Konventix.Community.Enums.RoomReadOnlyReason | null;
                readonly presence: Konventix.Community.Data.ShoutboxPresenceData[];
                readonly viewerRole: string | null;
                readonly lastReadMessageId: string | null;
            };
            export type ShoutboxCardData = {
                readonly wall: Konventix.Community.Data.ShoutboxWallData;
                readonly roomUrl: string;
                readonly messagesUrl: string;
                readonly postUrl: string;
                readonly presenceUrl: string;
            };
            export type ShoutboxFeedData = {
                readonly lines: Array<
                    | Konventix.Community.Data.ShoutboxLineData
                    | Konventix.Community.Data.ShoutboxTombstoneData
                >;
                readonly hasMore: boolean;
                readonly removed: Konventix.Community.Data.ShoutboxTombstoneData[];
                readonly syncedAt: string;
            };
            export type ShoutboxLineData = {
                readonly id: string;
                readonly roomId: string;
                readonly authorUserId: string | null;
                readonly authorDisplayName: string | null;
                readonly body: string | null;
                readonly postedAt: string;
                readonly source:
                    Konventix.Community.Enums.MessageSource | undefined;
                readonly authorRole: undefined | string | null;
                readonly authorLabel: undefined | string | null;
                readonly systemKind: undefined | string | null;
                readonly params: Record<string, unknown> | null;
            };
            export type ShoutboxModerationData = {
                readonly eventId: string;
                readonly room: Konventix.Community.Data.ModerationRoomData | null;
                readonly mutes: Konventix.Community.Data.ModerationMuteData[];
                readonly lines: Konventix.Community.Data.ModerationLineData[];
                readonly moderationUrl: string;
                readonly muteReasonMaxLength: number;
            };
            export type ShoutboxPresenceData = {
                readonly displayName: string | null;
                readonly status: Konventix.Community.Enums.ConnectionStatus;
                readonly checkedIn: boolean;
                readonly ref: string;
            };
            export type ShoutboxRoomData = {
                readonly eventName: string | null;
                readonly wall: Konventix.Community.Data.ShoutboxWallData;
                readonly presence: Konventix.Community.Data.ShoutboxPresenceData[];
            };
            export type ShoutboxTombstoneData = {
                readonly id: string;
                readonly roomId: string;
                readonly removedAt: string;
            };
            export type ShoutboxWallData = {
                readonly roomId: string;
                readonly lines: Array<
                    | Konventix.Community.Data.ShoutboxLineData
                    | Konventix.Community.Data.ShoutboxTombstoneData
                >;
                readonly hasOlder: boolean;
                readonly notice: string | null;
                readonly mute: string | null;
                readonly retryAfterSeconds: number | null;
                readonly maxLength: number;
                readonly syncedAt: string;
            };
        }
        namespace Enums {
            export type ConnectionStatus = 'online' | 'away' | 'offline';
            export type MessageSource = 'web' | 'game' | 'system';
            export type Permission = 'community.moderate-community';
            export type PresenceScope = 'room' | 'hub';
            export type RoomReadOnlyReason = 'closed' | 'locked' | 'read_only';
            export type RoomTransition =
                'locked' | 'unlocked' | 'closed' | 'reopened';
            export type ShoutboxRefusal =
                | 'room_locked'
                | 'room_closed'
                | 'muted'
                | 'message_empty'
                | 'message_too_long'
                | 'too_many_messages'
                | 'read_only';
        }
    }
    namespace Competition {
        namespace Data {
            export type BoardBlockData = {
                readonly stageId: string;
                readonly name: string;
                readonly format: string;
                readonly sequence: number;
                readonly isLeaderboard: boolean;
                readonly plannedStartsAt: string;
                readonly plannedEndsAt: string;
                readonly projectedStartsAt: string;
                readonly projectedEndsAt: string;
                readonly driftMinutes: number;
                readonly mapsPlayed: number;
                readonly mapsExpected: number;
                readonly workDone: number;
                readonly dispersion: number;
                readonly dispersionLeft: string | null;
                readonly dispersionRight: string | null;
                readonly blockingShare: number;
                readonly entrantsElsewhere: number;
                readonly status: Konventix.Competition.Enums.BlockStatus;
                readonly calibration: number;
                readonly entrantCount: number;
                readonly plan: Konventix.Competition.Data.BoardPlanData;
                readonly rounds: Konventix.Competition.Data.BoardRoundData[];
                readonly leaderboardVerified: number | null;
                readonly leaderboardExpected: number | null;
            };
            export type BoardData = {
                readonly eventId: string;
                readonly brandId: string;
                readonly eventName: string;
                readonly timezone: string | null;
                readonly startsAt: string;
                readonly endsAt: string;
                readonly now: string;
                readonly version: number;
                readonly boxMinutes: number;
                readonly rows: Konventix.Competition.Data.BoardRowData[];
                readonly pauses: Konventix.Competition.Data.BoardPauseData[];
                readonly lens: Konventix.Competition.Data.BoardPersonData[];
                readonly demand: Konventix.Competition.Data.BoardDemandBoxData[];
            };
            export type BoardDemandBoxData = {
                readonly startsAt: string;
                readonly demand: number;
                readonly collision: number;
                readonly collisionFactor: number;
                readonly pause: Konventix.Competition.Enums.PauseKind | null;
            };
            export type BoardPageData = {
                readonly board: Konventix.Competition.Data.BoardData | null;
                readonly events: {
                    id: string;
                    name: string;
                }[];
                readonly selectedEventId: string | null;
                readonly boxMinutes: number;
                readonly powers: Konventix.Competition.Data.BoardPowersData;
            };
            export type BoardPauseData = {
                readonly id: string;
                readonly label: string;
                readonly kind: Konventix.Competition.Enums.PauseKind;
                readonly slowFactor: number | null;
                readonly startsAt: string;
                readonly endsAt: string;
                readonly agendaItemId: string | null;
            };
            export type BoardPersonData = {
                readonly userId: string;
                readonly name: string;
                readonly load: number;
                readonly blocks: number;
                readonly liveMatch: Konventix.Competition.Data.BoardPersonMatchData | null;
                readonly nextUp: Konventix.Competition.Data.BoardPersonMatchData | null;
                readonly openMatches: Konventix.Competition.Data.BoardPersonMatchData[];
            };
            export type BoardPersonMatchData = {
                readonly matchId: string;
                readonly competitionId: string;
                readonly competitionName: string;
                readonly stageId: string;
                readonly roundKey: string;
                readonly bracket: string | null;
                readonly round: number;
                readonly opponentName: string;
                readonly state: Konventix.Competition.Enums.MatchState;
                readonly scheduledAt: string | null;
                readonly playable: boolean;
            };
            export type BoardPhaseData = {
                readonly kind: string;
                readonly startsAt: string;
                readonly endsAt: string;
            };
            export type BoardPlanData = {
                readonly plannedStartsAt: string | null;
                readonly turnaroundMinutes: number;
                readonly reserveMinutes: number;
                readonly entrantCountOverride: number | null;
                readonly leaderboardMinutes: number | null;
                readonly calibrate: boolean;
                readonly notes: string | null;
                readonly roundOverrides: Record<
                    string,
                    {
                        turnaround?: number;
                        reserve?: number;
                    }
                >;
            };
            export type BoardPlayCallData = {
                readonly roundKey: string | null;
                readonly issuedAt: string;
            };
            export type BoardPowersData = {
                readonly manageSchedule: boolean;
                readonly manageCompetitions: boolean;
                readonly recordResults: boolean;
                readonly correctResults: boolean;
                readonly checkInEntrants: boolean;
            };
            export type BoardRoundData = {
                readonly key: string;
                readonly bracket: string | null;
                readonly brackets: (string | null)[];
                readonly round: number;
                readonly wave: number;
                readonly matches: number;
                readonly openMatches: number;
                readonly callableMatches: number;
                readonly expectedMaps: number;
                readonly playMinutes: number;
                readonly turnaround: number;
                readonly reserve: number;
                readonly overridden: boolean;
                readonly plannedStartsAt: string;
                readonly plannedEndsAt: string;
                readonly projectedStartsAt: string;
                readonly projectedEndsAt: string;
                readonly actualStartsAt: string | null;
                readonly actualEndsAt: string | null;
                readonly finished: boolean;
                readonly current: boolean;
            };
            export type BoardRowData = {
                readonly competitionId: string;
                readonly name: string;
                readonly slug: string;
                readonly disciplineName: string;
                readonly status: Konventix.Competition.Enums.CompetitionStatus;
                readonly startsAt: string | null;
                readonly mustFinishBy: string | null;
                readonly deadline: string | null;
                readonly plannedEndsAt: string | null;
                readonly projectedEndsAt: string | null;
                readonly slackMinutes: number | null;
                readonly slackState: Konventix.Competition.Enums.SlackState | null;
                readonly stalled: boolean;
                readonly phases: Konventix.Competition.Data.BoardPhaseData[];
                readonly blocks: Konventix.Competition.Data.BoardBlockData[];
            };
            export type BoardStageData = {
                readonly desk: Konventix.Competition.Data.TournamentDeskData;
                readonly people: Konventix.Competition.Data.BoardStagePersonData[];
                readonly calls: Konventix.Competition.Data.BoardPlayCallData[];
            };
            export type BoardStagePersonData = {
                readonly userId: string;
                readonly name: string;
                readonly entrantId: string;
                readonly teamName: string;
                readonly whereabouts: string;
                readonly whereCompetitionName: string | null;
                readonly holdsUp: number;
            };
            export type BracketConnectionData = {
                readonly sourceMatchId: string;
                readonly outcome: string;
                readonly targetMatchId: string;
                readonly targetSlot: number;
            };
            export type BracketData = {
                readonly format: string;
                readonly matches: Konventix.Competition.Data.BracketMatchData[];
                readonly connections: Konventix.Competition.Data.BracketConnectionData[];
            };
            export type BracketMatchData = {
                readonly id: string;
                readonly bracket: string | null;
                readonly round: number;
                readonly position: number;
                readonly state: Konventix.Competition.Enums.MatchState;
                readonly scheduledAt: string | null;
                readonly disputed: boolean;
                readonly sides: Konventix.Competition.Data.BracketSideData[];
            };
            export type BracketSideData = {
                readonly position: number;
                readonly entrantId: string | null;
                readonly teamId: string | null;
                readonly teamName: string | null;
                readonly score: number | null;
                readonly winner: boolean;
                readonly awaiting: boolean;
            };
            export type CompetitionChoiceData = {
                readonly id: string;
                readonly name: string;
                readonly eventName: string | null;
                readonly status: string;
            };
            export type CompetitionData = {
                readonly eventId: string;
                readonly disciplineId: string;
                readonly name: string;
                readonly slug: string;
                readonly stageName: string;
                readonly stageFormat: string;
                readonly checkInMode: Konventix.Competition.Enums.CheckInMode;
                readonly checkInOpensMinutesBefore: number;
                readonly requiresEventCheckIn: boolean;
                readonly resultSubmissionMode: Konventix.Competition.Enums.ResultSubmissionMode;
                readonly proofPolicy: Konventix.Competition.Enums.ProofPolicy;
                readonly description: string | null;
                readonly rules: string | null;
                readonly maxEntrants: number | null;
                readonly signupOpensAt: string | null;
                readonly signupClosesAt: string | null;
                readonly startsAt: string | null;
                readonly stageSettings: Record<string, any> | null;
                readonly mustFinishBy: string | null;
                readonly gameServerResults: Konventix.Competition.Enums.GameServerResultMode | null;
                readonly gameServerConfirmMinutes: number;
            };
            export type CompetitionDetailData = {
                readonly id: string;
                readonly slug: string;
                readonly name: string;
                readonly status: Konventix.Competition.Enums.CompetitionStatus;
                readonly descriptionHtml: string | null;
                readonly rulesHtml: string | null;
                readonly disciplineName: string;
                readonly teamSize: number;
                readonly format: string | null;
                readonly entrants: number;
                readonly maxEntrants: number | null;
                readonly startsAt: string | null;
                readonly signupOpen: boolean;
                readonly resultSubmissionMode: Konventix.Competition.Enums.ResultSubmissionMode;
                readonly proofRequired: boolean;
                readonly unit: string | null;
                readonly heats: number | null;
                readonly requiredLinkedAccount: string | null;
                readonly decimals: number | null;
                readonly proofAccepted: boolean;
            };
            export type CompetitionPageData = {
                readonly event: Konventix.Competition.Data.EventRefData;
                readonly competition: Konventix.Competition.Data.CompetitionDetailData;
                readonly teams: Konventix.Competition.Data.EnteredTeamData[];
                readonly interested: Konventix.Competition.Data.InterestedPersonData[];
                readonly bracket: Konventix.Competition.Data.BracketData | null;
                readonly standings: Konventix.Competition.Data.DeskStandingData[];
                readonly viewer: Konventix.Competition.Data.CompetitionViewerData;
                readonly pollSeconds: number | null;
                readonly prizes: Konventix.Competition.Data.PrizeData[];
                readonly sponsors: Konventix.Platform.Data.SponsorDisplayData[];
            };
            export type CompetitionPrizeInput = {
                readonly placement: string;
                readonly prize: string;
                readonly description: string | null;
                readonly imageMediaId: string | null;
                readonly sponsorId: string | null;
            };
            export type CompetitionPrizesInput = {
                readonly prizes: Konventix.Competition.Data.CompetitionPrizeInput[];
            };
            export type CompetitionRowData = {
                readonly id: string;
                readonly name: string;
                readonly slug: string;
                readonly status: Konventix.Competition.Enums.CompetitionStatus;
                readonly eventName: string;
                readonly disciplineName: string;
                readonly stageFormat: string;
                readonly entrants: number;
                readonly maxEntrants: number | null;
                readonly startsAt: string | null;
                readonly nextStatus: Konventix.Competition.Enums.CompetitionStatus | null;
                readonly nextLabel: string | null;
            };
            export type CompetitionViewerData = {
                readonly signedIn: boolean;
                readonly eligible: boolean;
                readonly enteredTeamName: string | null;
                readonly enterableTeams: Konventix.Competition.Data.TeamOptionData[];
                readonly interested: boolean;
                readonly canSubmitScore: boolean;
                readonly missingLinkedAccount: boolean;
                readonly entrantId: string | null;
            };
            export type DeskDisputeData = {
                readonly matchId: string;
                readonly bracket: string | null;
                readonly round: number;
                readonly position: number;
                readonly disputedAt: string;
                readonly reason: string | null;
                readonly recorded: boolean;
                readonly reports: Konventix.Competition.Data.DeskReportData[];
                readonly serverReport: Konventix.Competition.Data.DeskServerReportData | null;
            };
            export type DeskEntrantData = {
                readonly id: string;
                readonly teamName: string;
                readonly seed: number | null;
                readonly state: Konventix.Competition.Enums.EntrantState;
            };
            export type DeskInboxData = {
                readonly competitionId: string;
                readonly name: string;
                readonly rooms: Konventix.Competition.Data.DeskInboxRoomData[];
                readonly canRecord: boolean;
                readonly canOpenDesk: boolean;
            };
            export type DeskInboxRoomData = {
                readonly kind: string;
                readonly subjectId: string;
                readonly roomId: string | null;
                readonly bracket: string | null;
                readonly round: number | null;
                readonly position: number | null;
                readonly state: string;
                readonly sideNames: string[];
                readonly lastLineAt: string | null;
                readonly preview: string | null;
                readonly unread: number;
                readonly lastAuthorRole: string | null;
                readonly waitingForDesk: boolean;
                readonly serverResult: Konventix.Competition.Data.DeskServerResultData | null;
            };
            export type DeskMatchData = {
                readonly id: string;
                readonly bracket: string | null;
                readonly round: number;
                readonly position: number;
                readonly state: Konventix.Competition.Enums.MatchState;
                readonly scheduledAt: string | null;
                readonly disputed: boolean;
                readonly sides: Konventix.Competition.Data.DeskSideData[];
                readonly startedAt: string | null;
                readonly sessionState: string | null;
                readonly serverPassword: string | null;
            };
            export type DeskPowersData = {
                readonly checkInEntrants: boolean;
                readonly recordResults: boolean;
                readonly correctResults: boolean;
                readonly manageSchedule: boolean;
                readonly chatInbox: boolean;
            };
            export type DeskReportData = {
                readonly entrantId: string;
                readonly teamName: string;
                readonly scores: (number | null)[];
                readonly proofUrl: string | null;
                readonly reportedAt: string;
            };
            export type DeskScoreEntryData = {
                readonly id: string;
                readonly entrantId: string;
                readonly teamName: string;
                readonly heat: number | null;
                readonly value: number;
                readonly note: string | null;
                readonly proofUrl: string | null;
                readonly submittedAt: string;
            };
            export type DeskServerReportData = {
                readonly scores: (number | null)[];
                readonly winnerEntrantId: string | null;
                readonly reportedAt: string;
            };
            export type DeskServerResultData = {
                readonly matchId: string;
                readonly reportId: string;
                readonly bracket: string | null;
                readonly round: number;
                readonly position: number;
                readonly scores: (number | null)[];
                readonly reportedAt: string;
                readonly escalatedAt: string;
                readonly stageName: string | null;
                readonly sides: string[];
                readonly disputed: boolean;
                readonly winnerName: string | null;
            };
            export type DeskSideData = {
                readonly position: number;
                readonly entrantId: string | null;
                readonly teamName: string | null;
                readonly score: number | null;
                readonly winner: boolean;
                readonly awaiting: boolean;
            };
            export type DeskStageData = {
                readonly id: string;
                readonly name: string;
                readonly format: string;
                readonly isLeaderboard: boolean;
                readonly generated: boolean;
                readonly hasResult: boolean;
                readonly heats: number | null;
                readonly unit: string | null;
                readonly sequence: number;
                readonly entrySource: string;
                readonly closed: boolean;
                readonly done: boolean;
            };
            export type DeskStandingData = {
                readonly entrantId: string;
                readonly teamName: string;
                readonly group: string | null;
                readonly placement: number | null;
                readonly wins: number;
                readonly losses: number;
                readonly draws: number;
                readonly points: number;
                readonly tiebreaker: number | null;
            };
            export type DisciplineData = {
                readonly kind: Konventix.Competition.Enums.DisciplineKind;
                readonly name: string;
                readonly slug: string;
                readonly teamSize: number;
                readonly avgMatchMinutes: number;
                readonly allowDraws: boolean;
                readonly gameId: string | null;
                readonly requiresLinkedProvider: Konventix.Competition.Enums.LinkedProvider | null;
                readonly gameMode: string | null;
                readonly mapPool: string[] | null;
                readonly gameServerResults: Konventix.Competition.Enums.GameServerResultMode;
            };
            export type DisciplineRowData = {
                readonly id: string;
                readonly name: string;
                readonly slug: string;
                readonly kind: Konventix.Competition.Enums.DisciplineKind;
                readonly brandName: string;
                readonly teamSize: number;
                readonly avgMatchMinutes: number;
                readonly allowDraws: boolean;
                readonly gameId: string | null;
                readonly competitions: number;
            };
            export type EnteredTeamData = {
                readonly teamId: string;
                readonly name: string;
                readonly state: Konventix.Competition.Enums.EntrantState;
                readonly members: string[];
            };
            export type EventRefData = {
                readonly id: string;
                readonly slug: string;
                readonly name: string;
                readonly timezone: string | null;
            };
            export type EventTournamentsPageData = {
                readonly event: Konventix.Competition.Data.EventRefData;
                readonly competitions: Konventix.Competition.Data.TournamentCardData[];
                readonly pollSeconds: number | null;
            };
            export type GameCatalogueModeData = {
                readonly key: string;
                readonly name: string;
                readonly teamSize: number;
            };
            export type GameCatalogueOptionData = {
                readonly id: string;
                readonly name: string;
                readonly engine: string;
                readonly retired: boolean;
                readonly modes: Konventix.Competition.Data.GameCatalogueModeData[];
            };
            export type InterestedPersonData = {
                readonly displayName: string;
                readonly note: string | null;
            };
            export type MatchConnectData = {
                readonly host: string;
                readonly port: number;
                readonly password: string | null;
            };
            export type MatchHistoryRowData = {
                readonly kind: Konventix.Competition.Enums.MatchHistoryKind;
                readonly at: string | null;
                readonly teamName: string | null;
                readonly scores: (number | null)[] | null;
                readonly note: string | null;
                readonly proofUrl: string | null;
            };
            export type MatchPageData = {
                readonly event: Konventix.Competition.Data.EventRefData;
                readonly competition: Konventix.Competition.Data.CompetitionDetailData;
                readonly match: Konventix.Competition.Data.BracketMatchData;
                readonly history: Konventix.Competition.Data.MatchHistoryRowData[];
                readonly viewer: Konventix.Competition.Data.MatchViewerData;
                readonly pollSeconds: number | null;
                readonly connect: Konventix.Competition.Data.MatchConnectData | null;
                readonly gameChatBridged: boolean;
            };
            export type MatchViewerData = {
                readonly position: number | null;
                readonly ownReport: (number | null)[] | null;
                readonly opposingReport: (number | null)[] | null;
                readonly canReport: boolean;
                readonly canConfirm: boolean;
                readonly canDispute: boolean;
                readonly canStart: boolean;
                readonly entrantId: string | null;
                readonly serverReport: (number | null)[] | null;
                readonly serverReportConfirmedByYou: boolean;
                readonly canConfirmServer: boolean;
                readonly serverReportWithDesk: boolean;
                readonly serverReportWinnerName: string | null;
            };
            export type MyCompetitionEntryData = {
                readonly competitionName: string;
                readonly status: Konventix.Competition.Enums.CompetitionStatus;
                readonly checkInRequired: boolean;
                readonly checkedIn: boolean;
                readonly competitionUrl: string;
            };
            export type MyCompetitionsCardData = {
                readonly entries: Konventix.Competition.Data.MyCompetitionEntryData[];
                readonly hasMore: boolean;
                readonly myTournamentsUrl: string;
                readonly tournamentsUrl: string;
            };
            export type MyScoreEntryData = {
                readonly competitionName: string;
                readonly teamName: string;
                readonly heat: number | null;
                readonly value: number;
                readonly state: string;
                readonly rejectionNote: string | null;
            };
            export type NextGameData = {
                readonly matchId: string;
                readonly competitionName: string;
                readonly bracket: string | null;
                readonly round: number;
                readonly opponentName: string | null;
                readonly awaitingOpponent: boolean;
                readonly scheduledAt: string | null;
                readonly nudge: Konventix.Competition.Enums.NextGameNudge | null;
                readonly matchUrl: string;
                readonly connect: Konventix.Competition.Data.MatchConnectData | null;
                readonly chatUrl: string | null;
                readonly unread: boolean;
            };
            export type NextGamesCardData = {
                readonly games: Konventix.Competition.Data.NextGameData[];
                readonly hasMore: boolean;
                readonly myTournamentsUrl: string;
                readonly nextGamesUrl: string;
                readonly eventTimezone: string | null;
                readonly pollSeconds: number | null;
            };
            export type PauseData = {
                readonly label: string;
                readonly startsAt: string;
                readonly endsAt: string;
                readonly kind: Konventix.Competition.Enums.PauseKind;
                readonly slowFactor: number | null;
            };
            export type PendingConfirmationData = {
                readonly eventSlug: string | null;
                readonly competitionSlug: string;
                readonly competitionName: string;
                readonly matchId: string;
                readonly opponentName: string;
                readonly scores: (number | null)[];
            };
            export type PersonOptionData = {
                readonly userId: string;
                readonly displayName: string;
                readonly username: string;
            };
            export type PrizeData = {
                readonly id: string;
                readonly placement: string;
                readonly prize: string;
                readonly description: string | null;
                readonly imageUrl: string | null;
                readonly sponsor: Konventix.Platform.Data.SponsorDisplayData | null;
            };
            export type PrizeRowData = {
                readonly id: string;
                readonly placement: string;
                readonly prize: string;
                readonly description: string | null;
                readonly imageMediaId: string | null;
                readonly sponsorId: string | null;
            };
            export type PrizesCardCompetitionData = {
                readonly name: string;
                readonly url: string;
                readonly prizes: Konventix.Competition.Data.PrizeData[];
            };
            export type PrizesCardData = {
                readonly competitions: Konventix.Competition.Data.PrizesCardCompetitionData[];
            };
            export type PrizesPanelData = {
                readonly brandId: string;
                readonly prizes: Konventix.Competition.Data.PrizeRowData[];
                readonly sponsors: Konventix.Platform.Data.SponsorChoiceData[];
                readonly media: Konventix.Platform.Data.MediaItemData[];
            };
            export type StageData = {
                readonly name: string;
                readonly format: string;
                readonly entrySource: Konventix.Competition.Enums.StageEntrySource;
                readonly advanceCount: number | null;
                readonly settings: Record<string, any> | null;
            };
            export type StagePlanData = {
                readonly turnaroundMinutes: number;
                readonly reserveMinutes: number;
                readonly calibrate: boolean;
                readonly plannedStartsAt: string | null;
                readonly entrantCountOverride: number | null;
                readonly leaderboardMinutes: number | null;
                readonly notes: string | null;
                readonly roundOverrides: Record<string, any>;
            };
            export type StageRowData = {
                readonly id: string;
                readonly name: string;
                readonly format: string;
                readonly sequence: number;
                readonly entrySource: string;
                readonly advanceCount: number | null;
                readonly generated: boolean;
            };
            export type TeamMatchData = {
                readonly competitionSlug: string;
                readonly competitionName: string;
                readonly match: Konventix.Competition.Data.BracketMatchData;
            };
            export type TeamOptionData = {
                readonly id: string;
                readonly name: string;
                readonly members: number;
            };
            export type TeamPageData = {
                readonly event: Konventix.Competition.Data.EventRefData;
                readonly competition: Konventix.Competition.Data.CompetitionDetailData;
                readonly teamName: string;
                readonly members: string[];
                readonly matches: Konventix.Competition.Data.TeamMatchData[];
                readonly pollSeconds: number | null;
            };
            export type TournamentCardData = {
                readonly slug: string;
                readonly name: string;
                readonly disciplineName: string;
                readonly format: string | null;
                readonly teamSize: number;
                readonly status: Konventix.Competition.Enums.CompetitionStatus;
                readonly entrants: number;
                readonly maxEntrants: number | null;
                readonly startsAt: string | null;
                readonly sponsors: Konventix.Platform.Data.SponsorDisplayData[];
                readonly moreSponsors: number;
                readonly hasPrizes: boolean;
            };
            export type TournamentDeskData = {
                readonly competitionId: string;
                readonly name: string;
                readonly status: Konventix.Competition.Enums.CompetitionStatus;
                readonly startsAt: string | null;
                readonly checkInMode: Konventix.Competition.Enums.CheckInMode;
                readonly resultSubmissionMode: Konventix.Competition.Enums.ResultSubmissionMode;
                readonly checkedIn: number;
                readonly stage: Konventix.Competition.Data.DeskStageData | null;
                readonly field: Konventix.Competition.Data.DeskEntrantData[];
                readonly matches: Konventix.Competition.Data.DeskMatchData[];
                readonly disputes: Konventix.Competition.Data.DeskDisputeData[];
                readonly standings: Konventix.Competition.Data.DeskStandingData[];
                readonly queue: Konventix.Competition.Data.DeskScoreEntryData[];
                readonly powers: Konventix.Competition.Data.DeskPowersData;
                readonly stages: Konventix.Competition.Data.DeskStageData[];
                readonly serverResults: Konventix.Competition.Data.DeskServerResultData[];
            };
            namespace Blocks {
                export type CompetitionPrizesBlockData = {
                    readonly competitionId: string;
                    readonly heading: string | null;
                    readonly showSponsors: boolean;
                };
                export type CompetitionPrizesBlockResolvedData = {
                    readonly heading: string | null;
                    readonly competitionName: string | null;
                    readonly competitionUrl: string | null;
                    readonly prizes: Konventix.Competition.Data.PrizeData[];
                    readonly sponsors: Konventix.Platform.Data.SponsorDisplayData[];
                };
            }
        }
        namespace Enums {
            export type BlockStatus =
                'not_started' | 'running' | 'stalled' | 'done';
            export type CheckInMode = 'none' | 'self_service' | 'desk';
            export type CompetitionStatus =
                | 'draft'
                | 'published'
                | 'signup_closed'
                | 'running'
                | 'finished'
                | 'cancelled';
            export type DisciplineKind =
                'video_game' | 'tabletop' | 'quiz' | 'judged';
            export type EntrantState =
                | 'incomplete'
                | 'registered'
                | 'checked_in'
                | 'withdrawn'
                | 'disqualified';
            export type GameServerResultMode =
                'automatic' | 'sides_confirm' | 'desk_confirm' | 'off';
            export type LeaderboardAggregate = 'best' | 'sum' | 'average';
            export type LeaderboardDirection = 'higher' | 'lower';
            export type LinkedProvider = 'steam' | 'discord';
            export type MatchCancellationReason =
                'redrawn' | 'side_removed' | 'voided' | 'cancelled';
            export type MatchHistoryKind =
                | 'scheduled'
                | 'rescheduled'
                | 'started'
                | 'checked_in'
                | 'reported'
                | 'confirmed'
                | 'disputed'
                | 'resolved'
                | 'recorded'
                | 'corrected'
                | 'voided_by_correction'
                | 'cancelled'
                | 'session_live'
                | 'session_failed'
                | 'server_result_pending'
                | 'server_result_confirmed'
                | 'server_result_escalated'
                | 'server_result_rejected'
                | 'session_result';
            export type MatchState =
                'pending' | 'scheduled' | 'live' | 'finished' | 'cancelled';
            export type NextGameNudge =
                | 'disputed'
                | 'confirm'
                | 'awaiting_confirmation'
                | 'report'
                | 'due';
            export type PauseKind = 'stop' | 'slow';
            export type Permission =
                | 'competition.view-competitions'
                | 'competition.manage-disciplines'
                | 'competition.manage-competitions'
                | 'competition.manage-entrants'
                | 'competition.check-in-entrants'
                | 'competition.manage-schedule'
                | 'competition.record-results'
                | 'competition.correct-results'
                | 'competition.view-entrant-contacts';
            export type ProofPolicy = 'none' | 'optional' | 'required';
            export type ReportSource = 'participant' | 'game_server';
            export type ResultSubmissionMode = 'desk_only' | 'participants';
            export type SlackState =
                'ahead' | 'on_track' | 'behind' | 'critical';
            export type StageEntrySource = 'signup' | 'previous_stage';
            export type StageFormat =
                | 'single_elimination'
                | 'double_elimination'
                | 'round_robin'
                | 'group_stage'
                | 'swiss'
                | 'leaderboard';
            export type TeamRole = 'captain' | 'member';
            export type WithdrawalReason =
                | 'incomplete_roster'
                | 'captain_withdrew'
                | 'organizer_withdrew'
                | 'disqualified';
        }
    }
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
    namespace Content {
        namespace Data {
            export type AnnouncementItemData = {
                readonly title: string;
                readonly teaser: string | null;
                readonly url: string;
                readonly publishedAt: string;
            };
            export type AnnouncementsCardData = {
                readonly entries: Konventix.Content.Data.AnnouncementItemData[];
                readonly newsUrl: string;
            };
            export type ContentEntryData = {
                readonly type: Konventix.Content.Enums.ContentType;
                readonly title: string;
                readonly slug: string;
                readonly audience: Konventix.Content.Enums.Audience;
                readonly commentsEnabled: boolean;
                readonly teaser: string | null;
                readonly body: string | null;
                readonly urgency: Konventix.Content.Enums.Urgency | null;
                readonly eventId: string | null;
                readonly mailFullText: boolean;
                readonly notificationAudience: Konventix.Content.Enums.NotificationAudience;
            };
            export type LatestNewsBlockData = {
                readonly heading: string | null;
                readonly limit: number;
            };
            export type PublicEntryData = {
                readonly id: string;
                readonly slug: string;
                readonly type: Konventix.Content.Enums.ContentType;
                readonly title: string;
                readonly teaser: string | null;
                readonly body: string | null;
                readonly urgency: Konventix.Content.Enums.Urgency | null;
                readonly authorUsername: string | null;
                readonly authorProfileUrl: string | null;
                readonly publishedAt: string | null;
                readonly commentsEnabled: boolean;
            };
        }
        namespace Enums {
            export type Audience = 'everyone' | 'logged-in';
            export type ContentType = 'news' | 'page' | 'announcement';
            export type NotificationAudience =
                'members' | 'registered' | 'admitted';
            export type Permission =
                | 'content.view-entries'
                | 'content.manage-entries'
                | 'content.publish-entries';
            export type PublicationState =
                | 'draft'
                | 'scheduled'
                | 'published'
                | 'unpublished'
                | 'archived';
            export type Urgency = 'normal' | 'urgent';
        }
    }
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
                readonly legacySlug: string | null;
            };
            export type HubLayoutEntryData = {
                readonly key: string;
                readonly visible: boolean;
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
            export type VenuePlaceData = {
                readonly label: string;
                readonly address: string | null;
                readonly latitude: number | null;
                readonly longitude: number | null;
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
                readonly status: 'active' | 'expired' | 'revoked';
            };
            export type IssueApiTokenData = {
                readonly name: string;
                readonly roleIds: string[];
                readonly expiresAt: string | null;
                readonly neverExpires: boolean;
            };
        }
        namespace Enums {
            export type Permission = 'extensibility.manage-api-tokens';
        }
    }
    namespace Faq {
        namespace Data {
            export type FaqCategoryEditData = {
                readonly id: string;
                readonly title: string;
                readonly slug: string;
                readonly description: string;
                readonly published: boolean;
            };
            export type FaqCategoryInput = {
                readonly title: string;
                readonly slug: string | null;
                readonly description: string | null;
                readonly published: boolean;
            };
            export type FaqCategoryPublicData = {
                readonly id: string;
                readonly slug: string;
                readonly title: string;
                readonly description: string | null;
                readonly entries: Konventix.Faq.Data.FaqEntryPublicData[];
            };
            export type FaqCategoryRowData = {
                readonly id: string;
                readonly title: string;
                readonly slug: string;
                readonly entryCount: number;
                readonly published: boolean;
                readonly publishedAt: string | null;
            };
            export type FaqEntryEditData = {
                readonly id: string;
                readonly categoryId: string;
                readonly question: string;
                readonly slug: string;
                readonly answer: string;
                readonly visibility: Konventix.Faq.Enums.FaqVisibility;
                readonly published: boolean;
            };
            export type FaqEntryInput = {
                readonly question: string;
                readonly slug: string | null;
                readonly answer: string;
                readonly visibility: string;
                readonly published: boolean;
                readonly categoryId: string | null;
            };
            export type FaqEntryPublicData = {
                readonly id: string;
                readonly slug: string;
                readonly question: string;
                readonly answerHtml: string;
                readonly visibility: string;
            };
            export type FaqEntryRowData = {
                readonly id: string;
                readonly question: string;
                readonly slug: string;
                readonly visibility: Konventix.Faq.Enums.FaqVisibility;
                readonly published: boolean;
            };
        }
        namespace Enums {
            export type FaqVisibility = 'public' | 'members';
            export type Permission = 'faq.manage-entries';
        }
    }
    namespace Gallery {
        namespace Data {
            export type ExpandedImageData = {
                readonly image: Konventix.Gallery.Data.GalleryImageData;
                readonly total: number;
                readonly previousId: string | null;
                readonly nextId: string | null;
                readonly interactions: Konventix.Platform.Data.Interactions.SubjectInteractionsData;
            };
            export type GalleryEditData = {
                readonly id: string;
                readonly brandId: string;
                readonly name: string;
                readonly slug: string;
                readonly description: string | null;
                readonly eventId: string | null;
                readonly visibility: Konventix.Gallery.Enums.GalleryVisibility;
                readonly commentMode: Konventix.Platform.Enums.CommentMode;
                readonly coverImageId: string | null;
                readonly state: Konventix.Gallery.Enums.GalleryState;
                readonly publishedAt: string | null;
                readonly moving: boolean;
                readonly images: Konventix.Gallery.Data.GalleryImageRowData[];
            };
            export type GalleryHeaderData = {
                readonly name: string;
                readonly slug: string;
                readonly description: string | null;
                readonly eventName: string | null;
                readonly eventUrl: string | null;
                readonly imageCount: number;
            };
            export type GalleryImageData = {
                readonly id: string;
                readonly thumbUrl: string;
                readonly largeUrl: string;
                readonly alt: string;
                readonly caption: string | null;
                readonly likeCount: number;
                readonly position: number;
            };
            export type GalleryImagePageData = {
                readonly images: Konventix.Gallery.Data.GalleryImageData[];
                readonly nextCursor: string | null;
            };
            export type GalleryImageRowData = {
                readonly id: string;
                readonly thumbUrl: string | null;
                readonly caption: string | null;
                readonly altText: string | null;
                readonly processingState: Konventix.Gallery.Enums.ImageProcessingState;
                readonly capturedAt: string | null;
                readonly originalFilename: string;
            };
            export type GalleryInput = {
                readonly name: string;
                readonly slug: string;
                readonly description: string | null;
                readonly eventId: string | null;
                readonly visibility: Konventix.Gallery.Enums.GalleryVisibility;
                readonly commentMode: Konventix.Platform.Enums.CommentMode;
                readonly coverImageId: string | null;
            };
            export type GalleryRowData = {
                readonly id: string;
                readonly name: string;
                readonly brandName: string;
                readonly eventName: string | null;
                readonly visibility: Konventix.Gallery.Enums.GalleryVisibility;
                readonly state: Konventix.Gallery.Enums.GalleryState;
                readonly imageCount: number;
                readonly openReports: number;
                readonly moving: boolean;
            };
            export type GalleryTileData = {
                readonly slug: string;
                readonly name: string;
                readonly eventName: string | null;
                readonly imageCount: number;
                readonly coverUrl: string | null;
                readonly coverAlt: string;
            };
            export type OpenGraphData = {
                readonly title: string;
                readonly description: string | null;
                readonly image: string | null;
                readonly url: string;
            };
            namespace Blocks {
                export type GalleriesBlockData = {
                    readonly mode: 'pick' | 'latest';
                    readonly galleryIds: string[];
                    readonly latest: number;
                    readonly eventId: string | null;
                };
                export type GalleriesBlockResolvedData = {
                    readonly galleries: Konventix.Gallery.Data.Blocks.GalleryPreviewData[];
                };
                export type GalleryPreviewData = {
                    readonly slug: string;
                    readonly name: string;
                    readonly url: string;
                    readonly eventName: string | null;
                    readonly coverUrl: string | null;
                    readonly coverAlt: string;
                    readonly thumbs: { url: string; alt: string }[];
                };
                export type GallerySliderBlockData = {
                    readonly galleryId: string;
                    readonly autoplay: boolean;
                    readonly intervalSeconds: number;
                    readonly showCaptions: boolean;
                    readonly showGalleryLink: boolean;
                };
                export type GallerySliderResolvedData = {
                    readonly found: boolean;
                    readonly galleryName: string | null;
                    readonly galleryUrl: string | null;
                    readonly slides: Konventix.Gallery.Data.Blocks.SlideData[];
                    readonly autoplay: boolean;
                    readonly intervalSeconds: number;
                    readonly showCaptions: boolean;
                    readonly showGalleryLink: boolean;
                };
                export type SlideData = {
                    readonly id: string;
                    readonly url: string;
                    readonly alt: string;
                    readonly caption: string | null;
                };
            }
        }
        namespace Enums {
            export type GalleryState = 'draft' | 'published';
            export type GalleryVisibility = 'public' | 'members' | 'event';
            export type ImageProcessingState = 'pending' | 'ready' | 'failed';
            export type Permission = 'gallery.manage-galleries';
        }
    }
    namespace GameOps {
        namespace Data {
            export type ConnectionBrandData = {
                readonly id: string;
                readonly name: string;
                readonly cards: Konventix.GameOps.Data.ConnectionCardData[];
            };
            export type ConnectionCardData = {
                readonly brandId: string;
                readonly brandName: string;
                readonly kind: Konventix.GameOps.Enums.ConnectionKind;
                readonly configured: boolean;
                readonly baseUrl: string | null;
                readonly tokenUrl: string | null;
                readonly clientId: string | null;
                readonly username: string | null;
                readonly webhookBaseUrl: string | null;
                readonly passwordSet: boolean;
                readonly webhookHmacSet: boolean;
                readonly tokenSet: boolean;
                readonly lastTestedAt: string | null;
                readonly lastTestOutcome: string | null;
            };
            export type ConnectionInput = {
                readonly baseUrl: string;
                readonly tokenUrl: string | null;
                readonly clientId: string | null;
                readonly username: string | null;
                readonly password: string | null;
                readonly webhookHmac: string | null;
                readonly token: string | null;
                readonly webhookBaseUrl: string | null;
                readonly clearWebhookHmac: boolean;
            };
            export type ConnectionTestData = {
                readonly ok: boolean;
                readonly outcome: string;
                readonly message: string;
                readonly testedAt: string | null;
            };
            export type DeploymentRowData = {
                readonly id: string;
                readonly attempt: number;
                readonly provider: string;
                readonly state: string;
                readonly leaseId: string | null;
                readonly endpoint: string | null;
                readonly allocatedAt: string | null;
                readonly expiresAt: string | null;
                readonly releasedAt: string | null;
                readonly failureDetail: string | null;
            };
            export type GameEditData = {
                readonly id: string;
                readonly brandId: string;
                readonly brandName: string;
                readonly name: string;
                readonly slug: string;
                readonly engine: Konventix.GameOps.Enums.GameEngine;
                readonly iconMediaId: string | null;
                readonly isActive: boolean;
                readonly modes: Konventix.GameOps.Data.GameModeInput[];
            };
            export type GameInput = {
                readonly name: string;
                readonly slug: string;
                readonly engine: Konventix.GameOps.Enums.GameEngine;
                readonly modes: Konventix.GameOps.Data.GameModeInput[];
                readonly iconMediaId: string | null;
                readonly isActive: boolean;
            };
            export type GameModeInput = {
                readonly key: string;
                readonly name: string;
                readonly teamSize: number;
                readonly spawnpointTemplate: string;
                readonly ttlSeconds: number;
                readonly leadMinutes: number;
                readonly id: string | null;
            };
            export type GameOptionData = {
                readonly id: string;
                readonly brandId: string;
                readonly name: string;
            };
            export type GameRowData = {
                readonly id: string;
                readonly brandName: string;
                readonly name: string;
                readonly slug: string;
                readonly engine: Konventix.GameOps.Enums.GameEngine;
                readonly isActive: boolean;
                readonly modeCount: number;
            };
            export type ManualServerInput = {
                readonly host: string;
                readonly port: number;
                readonly rconPassword: string;
                readonly serverPassword: string | null;
            };
            export type SessionDetailData = {
                readonly id: string;
                readonly brandId: string;
                readonly label: string;
                readonly gameLabel: string;
                readonly eventName: string | null;
                readonly scheduledAt: string | null;
                readonly state: string;
                readonly failureReason: string | null;
                readonly failureDetail: string | null;
                readonly attempt: number;
                readonly bestOf: number;
                readonly mapPool: string[];
                readonly sides: Konventix.GameOps.Data.SessionSideData[];
                readonly unhealthySince: string | null;
                readonly lastHandlerSeenAt: string | null;
                readonly liveAt: string | null;
                readonly endedAt: string | null;
                readonly scores: Record<string, number>;
                readonly maps: {
                    name: string;
                    scores: Record<string, number>;
                }[];
                readonly lateReports: number;
                readonly deployments: Konventix.GameOps.Data.DeploymentRowData[];
                readonly serverEndsAt: string | null;
                readonly serverTimeCapped: boolean;
                readonly tooLateForAutomaticStart: boolean;
            };
            export type SessionRowData = {
                readonly id: string;
                readonly label: string;
                readonly gameLabel: string;
                readonly brandName: string;
                readonly eventName: string | null;
                readonly scheduledAt: string | null;
                readonly state: string;
                readonly unhealthy: boolean;
                readonly failureReason: string | null;
                readonly provider: string | null;
                readonly endpoint: string | null;
                readonly expiresAt: string | null;
            };
            export type SessionSideData = {
                readonly entrantId: string;
                readonly name: string;
                readonly members: number;
                readonly linked: number;
            };
            export type StaticServerInput = {
                readonly name: string;
                readonly host: string;
                readonly port: number;
                readonly gameId: string | null;
                readonly tvPort: number | null;
                readonly rconPassword: string | null;
                readonly serverPassword: string | null;
                readonly clearRconPassword: boolean;
                readonly clearServerPassword: boolean;
                readonly notes: string | null;
            };
            export type StaticServerOptionData = {
                readonly id: string;
                readonly name: string;
                readonly address: string;
                readonly gameName: string | null;
                readonly inUse: boolean;
                readonly inUseBy: string | null;
                readonly hasRconPassword: boolean;
            };
            export type StaticServerPick = {
                readonly staticServerId: string;
            };
            export type StaticServerRowData = {
                readonly id: string;
                readonly brandId: string;
                readonly brandName: string;
                readonly name: string;
                readonly gameId: string | null;
                readonly gameName: string | null;
                readonly host: string;
                readonly port: number;
                readonly tvPort: number | null;
                readonly isEnabled: boolean;
                readonly notes: string | null;
                readonly rconPasswordSet: boolean;
                readonly serverPasswordSet: boolean;
                readonly inUseSessionId: string | null;
                readonly inUseBy: string | null;
            };
            export type TemplateOptionData = {
                readonly name: string;
                readonly readyServers: number;
                readonly activeBuild: string | null;
                readonly buildPolicy: string;
                readonly defaultTtlSeconds: number;
                readonly maxTtlSeconds: number;
            };
        }
        namespace Enums {
            export type ConnectionKind = 'spawnpoint' | 'tmt2';
            export type DeploymentProvider = 'spawnpoint' | 'manual';
            export type DeploymentState =
                | 'requested'
                | 'allocating'
                | 'ready'
                | 'in_use'
                | 'releasing'
                | 'released'
                | 'failed'
                | 'expired';
            export type FailureReason =
                | 'provisioning_failed'
                | 'configure_failed'
                | 'missing_game_accounts'
                | 'lease_expired'
                | 'handler_lost'
                | 'server_lost';
            export type GameEngine = 'cs2';
            export type MatchSessionState =
                | 'waiting'
                | 'provisioning'
                | 'configuring'
                | 'live'
                | 'ended'
                | 'cancelled'
                | 'failed';
            export type Permission =
                | 'game-ops.manage-catalogue'
                | 'game-ops.manage-connections'
                | 'game-ops.manage-servers'
                | 'game-ops.view-sessions'
                | 'game-ops.operate-sessions';
        }
    }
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
            };
            export type AdminUpdateUserData = {
                name: string;
                email: string;
                locale: string | null;
                timezone: string | null;
                markVerified: boolean;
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
                | 'identity.manage-console-sso';
            export type ProfileVisibility = 'event' | 'internal' | 'public';
            export type SocialAction = 'signup' | 'login' | 'link';
            export type SwitchSource = 'brand' | 'operator' | 'config';
            export type ValueSource = 'database' | 'environment' | 'none';
        }
    }
    namespace Messaging {
        namespace Data {
            export type BounceMailboxFormData = {
                address: string | null;
                verp: boolean | null;
                imapHost: string | null;
                imapPort: number | null;
                imapEncryption: string | null;
                imapUsername: string | null;
                imapPassword: string | null;
                imapFolder: string | null;
            };
            export type BounceMailboxTestData = {
                readonly ok: boolean;
                readonly message: string;
            };
            export type BrandMailIdentityData = {
                readonly brandId: string;
                readonly brandName: string;
                readonly logoUrl: string | null;
                readonly logoAlt: string | null;
                readonly accentColor: string;
                readonly accentTextColor: string;
                readonly sellerLine: string;
                readonly imprintUrl: string | null;
                readonly privacyUrl: string | null;
            };
            export type MailBounceRowData = {
                readonly id: string;
                readonly messageId: string;
                readonly address: string;
                readonly kind: string;
                readonly statusCode: string | null;
                readonly diagnostic: string | null;
                readonly receivedAt: string;
                readonly suppression: string | null;
            };
            export type MailQuotaBudgetData = {
                readonly key: string;
                readonly label: string;
                readonly shared: boolean;
                readonly brandNames: string[];
                readonly hourUsed: number;
                readonly hourLimit: number;
                readonly dayUsed: number;
                readonly dayLimit: number;
                readonly timezone: string;
            };
            export type MailQuotaCardData = {
                readonly budgets: Konventix.Messaging.Data.MailQuotaBudgetData[];
            };
            export type MailSettingsData = {
                fromName: string;
                fromAddress: string;
                replyTo: string | null;
                timezone: string | null;
                useCustomTransport: boolean;
                smtpHost: string | null;
                smtpPort: number | null;
                smtpUsername: string | null;
                smtpPassword: string | null;
                smtpScheme: string | null;
                mailQuotaPerHour: number | null;
                mailQuotaPerDay: number | null;
                useBounceMailbox: boolean;
                bounce: Konventix.Messaging.Data.BounceMailboxFormData | null;
            };
            export type MailWaveSummaryData = {
                readonly sent: number;
                readonly queued: number;
                readonly held: number;
                readonly failed: number;
                readonly suppressed: number;
                readonly skipped: number;
                readonly withheld: number;
                readonly total: number;
                readonly expectedDoneAt: string | null;
            };
            export type MailsSentBrandData = {
                readonly brandId: string;
                readonly brandName: string;
                readonly sent: number;
            };
            export type MailsSentCardData = {
                readonly timezone: string;
                readonly bucket: string;
                readonly buckets: string[];
                readonly total: number;
                readonly series: Konventix.Messaging.Data.MailsSentSeriesData[];
                readonly breakdown: Konventix.Messaging.Data.MailsSentBrandData[];
                readonly budgets: Konventix.Messaging.Data.MailQuotaBudgetData[];
            };
            export type MailsSentSeriesData = {
                readonly brandId: string;
                readonly brandName: string;
                readonly values: number[];
            };
            export type MessageLogDetailData = {
                readonly id: string;
                readonly brandName: string;
                readonly recipientEmail: string;
                readonly recipientId: string | null;
                readonly templateKey: string;
                readonly channel: Konventix.Messaging.Enums.Channel;
                readonly status: Konventix.Messaging.Enums.MessageStatus;
                readonly queuedAt: string;
                readonly sentAt: string | null;
                readonly failedAt: string | null;
                readonly lastError: string | null;
                readonly resentFromId: string | null;
                readonly payload: Record<string, any> | null;
                readonly renderedSubject: string | null;
                readonly renderedBody: string | null;
                readonly bodyRedacted: boolean;
                readonly attachments: string[];
                readonly attempts: number;
                readonly topicKey: string | null;
                readonly urgent: boolean;
                readonly providerMessageId: string | null;
                readonly resends: Konventix.Messaging.Data.MessageResendRowData[];
                readonly correlationKey: string | null;
                readonly statusReason: string | null;
                readonly recipientName: string | null;
                readonly recipientUsername: string | null;
                readonly recipientUrl: string | null;
                readonly bounces: Konventix.Messaging.Data.MailBounceRowData[];
                readonly canOpenSuppressionList: boolean;
            };
            export type MessageLogRowData = {
                readonly id: string;
                readonly brandName: string;
                readonly recipientEmail: string;
                readonly recipientId: string | null;
                readonly templateKey: string;
                readonly channel: Konventix.Messaging.Enums.Channel;
                readonly status: Konventix.Messaging.Enums.MessageStatus;
                readonly queuedAt: string;
                readonly sentAt: string | null;
                readonly failedAt: string | null;
                readonly lastError: string | null;
                readonly resentFromId: string | null;
                readonly correlationKey: string | null;
                readonly statusReason: string | null;
            };
            export type MessageResendRowData = {
                readonly id: string;
                readonly queuedAt: string;
                readonly status: Konventix.Messaging.Enums.MessageStatus;
            };
            export type NotificationData = {
                readonly id: string;
                readonly topicKey: string | null;
                readonly title: string;
                readonly body: string;
                readonly url: string | null;
                readonly readAt: string | null;
                readonly archivedAt: string | null;
                readonly createdAt: string;
            };
            export type OperatorBounceMailboxData = {
                readonly address: string | null;
                readonly verp: boolean | null;
                readonly imapHost: string | null;
                readonly imapPort: number | null;
                readonly imapEncryption: string | null;
                readonly imapUsername: string | null;
                readonly imapFolder: string | null;
                readonly hasDatabasePassword: boolean;
                readonly sources: Record<string, string>;
                readonly defaults: Record<
                    string,
                    string | number | boolean | null
                >;
                readonly configured: boolean;
            };
            export type SaveTemplateOverrideData = {
                readonly locale: string;
                readonly subject: string;
                readonly body: string;
            };
            export type SuppressionRowData = {
                readonly id: string;
                readonly email: string;
                readonly brandName: string;
                readonly reasonCode: string;
                readonly bounceMessageId: string | null;
                readonly suppressedAt: string;
                readonly liftedAt: string | null;
            };
            export type TemplateEditData = {
                readonly key: string;
                readonly module: string;
                readonly locales: string[];
                readonly defaultLocale: string;
                readonly defaults: Record<
                    string,
                    {
                        subject: string;
                        body: string;
                    }
                >;
                readonly overrides: Record<
                    string,
                    {
                        subject: string;
                        body: string;
                    } | null
                >;
                readonly sample: Record<string, any>;
                readonly brandId: string;
                readonly brandName: string;
            };
            export type TemplatePreviewData = {
                readonly subject: string;
                readonly body: string;
                readonly locale: string;
            };
            export type TemplateSummaryData = {
                readonly key: string;
                readonly module: string;
                readonly locales: string[];
                readonly defaultLocale: string;
                readonly overriddenLocales: string[];
            };
        }
        namespace Enums {
            export type Channel = 'mail' | 'in_app' | 'push';
            export type MessageStatus =
                | 'queued'
                | 'held'
                | 'sent'
                | 'failed'
                | 'suppressed'
                | 'skipped'
                | 'withheld'
                | 'bounced';
            export type Permission =
                | 'messaging.view-message-log'
                | 'messaging.view-message-content'
                | 'messaging.resend-message'
                | 'messaging.manage-message-templates'
                | 'messaging.manage-sender-identity'
                | 'messaging.manage-suppression-list';
            export type SettingSource = 'database' | 'environment' | 'none';
            export type TopicAudience = 'participant' | 'operator';
        }
    }
    namespace Platform {
        namespace Data {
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
            };
            export type SignupLegalTextData = {
                readonly id: string;
                readonly name: string;
                readonly slug: string;
                readonly url: string;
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
            };
            namespace Blocks {
                export type BlockData = {
                    readonly type: string;
                    readonly data: Record<string, any>;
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
            export type BrandMenuItemKind = 'page' | 'url' | 'parent';
            export type CommentMode = 'off' | 'open' | 'premoderated';
            export type CommentState =
                'visible' | 'pending' | 'hidden' | 'removed';
            export type CookieCategory = 'necessary' | 'functional';
            export type DateFormat = 'DD.MM.YYYY' | 'MM/DD/YYYY' | 'YYYY-MM-DD';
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
            export type TimeFormat = '24h' | '12h';
        }
        namespace Rooms {
            export type RoomSubjectKind = 'event' | 'competition' | 'match';
        }
    }
    namespace Registration {
        namespace Data {
            export type AttendeeData = {
                readonly username: string;
                readonly profileUrl: string | null;
            };
            export type ConfirmedTicketsBrandData = {
                readonly brandId: string;
                readonly brandName: string;
                readonly confirmed: number;
            };
            export type ConfirmedTicketsCardData = {
                readonly timezone: string;
                readonly bucket: string;
                readonly buckets: string[];
                readonly total: number;
                readonly series: Konventix.Registration.Data.ConfirmedTicketsSeriesData[];
                readonly breakdown: Konventix.Registration.Data.ConfirmedTicketsBrandData[];
            };
            export type ConfirmedTicketsSeriesData = {
                readonly brandId: string;
                readonly brandName: string;
                readonly values: number[];
            };
            export type DecideEntryConditionData = {
                readonly state: Konventix.Registration.Enums.EntryConditionAssertionState;
                readonly reasonCode: Konventix.Registration.Enums.EntryConditionReasonCode | null;
            };
            export type EntryConditionAssertionData = {
                readonly conditionId: string;
                readonly conditionKey: string;
                readonly conditionName: string;
                readonly assertionText: string;
                readonly documentHint: string | null;
                readonly verification: Konventix.Registration.Enums.EntryConditionVerification;
                readonly state: Konventix.Registration.Enums.EntryConditionAssertionState | null;
                readonly stillRequired: boolean;
                readonly assertedAt: string | null;
                readonly decidedAt: string | null;
                readonly decidedVia: Konventix.Registration.Enums.EntryConditionDecisionSource | null;
                readonly reasonCode: Konventix.Registration.Enums.EntryConditionReasonCode | null;
            };
            export type EntryConditionData = {
                readonly id: string | null;
                readonly eventId: string | null;
                readonly key: string;
                readonly name: string;
                readonly description: string | null;
                readonly assertionText: string;
                readonly documentHint: string | null;
                readonly verification: Konventix.Registration.Enums.EntryConditionVerification;
                readonly archived: boolean;
            };
            export type EventAttendeesData = {
                readonly eventName: string;
                readonly eventUrl: string;
                readonly url: string;
                readonly visibility: string;
                readonly count: number;
                readonly namesVisible: boolean;
                readonly namedCount: number;
                readonly attendees: Konventix.Registration.Data.AttendeeData[];
            };
            export type GrantData = {
                readonly kind: Konventix.Registration.Enums.GrantKind;
                readonly role: string;
                readonly quantity: number;
                readonly resourceTypeId: string | null;
                readonly resourceTypeIds: string[] | null;
                readonly seatingMode: Konventix.Registration.Enums.SeatingMode | null;
            };
            export type MyRegistrationData = {
                readonly id: string;
                readonly eventId: string;
                readonly eventName: string;
                readonly eventSlug: string | null;
                readonly typeName: string;
                readonly status: string;
                readonly paymentStatus: string;
                readonly organizationName: string | null;
                readonly submittedAt: string;
                readonly confirmedAt: string | null;
            };
            export type PriceDeclarationData = {
                readonly unitAmountNet: string;
                readonly taxClass: Konventix.Registration.Enums.TaxClass;
                readonly display: Konventix.Registration.Enums.PriceDisplay;
            };
            export type PublicEntryConditionData = {
                readonly id: string;
                readonly key: string;
                readonly name: string;
                readonly assertionText: string;
                readonly documentHint: string | null;
            };
            export type PublicOfferData = {
                readonly registrationTypeId: string;
                readonly name: string;
                readonly url: string;
                readonly price: Konventix.Registration.Data.PriceDeclarationData | null;
                readonly requiresApproval: boolean;
                readonly onSale: boolean;
                readonly salesStart: string | null;
                readonly eventName: string | null;
                readonly eventSlug: string | null;
                readonly endPrice: Konventix.Platform.Data.EndPriceData | null;
            };
            export type QuotaData = {
                readonly name: string;
                readonly capacity: number;
                readonly resourceTypeId: string | null;
            };
            export type RegistrationFormData = {
                readonly registrationTypeId: string;
                readonly eventId: string;
                readonly name: string;
                readonly settlement: string;
                readonly confirmationGate: string;
                readonly price: Konventix.Registration.Data.PriceDeclarationData | null;
                readonly endPrice: Konventix.Platform.Data.EndPriceData | null;
                readonly termsDays: number;
                readonly maxQuantity: number;
                readonly entryConditions: Konventix.Registration.Data.PublicEntryConditionData[];
                readonly alternativeRegistrationTypeId: string | null;
                readonly alternativeRegistrationTypeName: string | null;
            };
            export type RegistrationMailData = {
                readonly registrationTypeName: string;
                readonly registrationUrl: string;
                readonly eventName: string | null;
                readonly holderName: string | null;
                readonly nextStep: string | null;
                readonly reason: string | null;
                readonly cancelReason: string | null;
                readonly wasPaid: boolean;
                readonly cartUrl: string | null;
                readonly cartHoldExpiresAt: string | null;
                readonly removedUnits: number | null;
                readonly newQuantity: number | null;
            };
            export type RegistrationTypeData = {
                readonly eventId: string;
                readonly name: string;
                readonly visibility: Konventix.Registration.Enums.RegistrationVisibility;
                readonly approval: Konventix.Registration.Enums.RegistrationApproval;
                readonly settlement: Konventix.Registration.Enums.RegistrationSettlement;
                readonly confirmationGate: Konventix.Registration.Enums.ConfirmationGate;
                readonly termsDays: number;
                readonly maxQuantityPerRegistration: number | null;
                readonly grants: Konventix.Registration.Data.GrantData[];
                readonly priceDeclaration: Konventix.Registration.Data.PriceDeclarationData | null;
                readonly quotaIds: string[];
                readonly entryConditionIds: string[];
                readonly alternativeRegistrationTypeId: string | null;
                readonly salesStart: string | null;
                readonly salesEnd: string | null;
            };
            export type SalesCurveCardData = {
                readonly brandPicked: boolean;
                readonly timezone: string;
                readonly days: number[];
                readonly next: Konventix.Registration.Data.SalesCurveEventData | null;
                readonly previous: Konventix.Registration.Data.SalesCurveEventData | null;
            };
            export type SalesCurveEventData = {
                readonly eventId: string;
                readonly eventName: string;
                readonly total: number;
                readonly cumulative: number[];
            };
            export type SubmitRegistrationData = {
                readonly organizationName: string | null;
                readonly billingRecipientName: string | null;
                readonly billingEmail: string | null;
                readonly billingAddressLine: string | null;
                readonly billingPostalCode: string | null;
                readonly billingCity: string | null;
                readonly billingCountryCode: string | null;
                readonly billingVatId: string | null;
                readonly quantity: number;
                readonly acceptedEntryConditionIds: string[];
                readonly acceptedLegalTexts: boolean;
                readonly couponCodes: string[];
            };
            export type TicketTypeAvailabilityData = {
                readonly id: string;
                readonly name: string;
                readonly sold: number;
                readonly capacity: number | null;
            };
            export type TicketsCardData = {
                readonly events: Konventix.Registration.Data.TicketsEventData[];
            };
            export type TicketsEventData = {
                readonly brandId: string;
                readonly brandName: string;
                readonly eventId: string;
                readonly eventName: string;
                readonly running: boolean;
                readonly types: Konventix.Registration.Data.TicketTypeAvailabilityData[];
            };
            export type TicketsForEventBlockData = {
                readonly eventId: string;
                readonly heading: string | null;
            };
            export type TicketsForEventResolvedData = {
                readonly found: boolean;
                readonly heading: string | null;
                readonly eventName: string | null;
                readonly offers: Konventix.Registration.Data.PublicOfferData[];
            };
        }
        namespace Enums {
            export type CartHoldEnded = 'cart_expired' | 'cart_line_removed';
            export type ConfirmationGate =
                'on_submit' | 'on_approval' | 'on_payment';
            export type EntryConditionAssertionState =
                'asserted' | 'verified' | 'refused' | 'waived';
            export type EntryConditionDecisionSource = 'console' | 'door';
            export type EntryConditionReasonCode =
                'document_missing' | 'document_invalid' | 'operator_waived';
            export type EntryConditionVerification =
                'self_declared' | 'document_at_door' | 'operator_checked';
            export type GrantKind = 'admission' | 'resource_claim' | 'seating';
            export type PaymentStatus = 'none' | 'pending' | 'paid' | 'overdue';
            export type Permission =
                | 'registration.view-registrations'
                | 'registration.manage-registration-types'
                | 'registration.manage-quotas'
                | 'registration.approve-registrations'
                | 'registration.reject-registrations'
                | 'registration.cancel-registrations'
                | 'registration.reduce-registration-quantity'
                | 'registration.manage-entry-conditions'
                | 'registration.verify-entry-conditions'
                | 'registration.export-registrations';
            export type PriceDisplay = 'net' | 'gross';
            export type PublicOfferStatus =
                'offered' | 'not_yet' | 'ended' | 'link' | 'invite';
            export type QuantityReductionReason =
                | 'registrant-request'
                | 'duplicate-booking'
                | 'operator-correction'
                | 'goodwill';
            export type RegistrationApproval = 'none' | 'required';
            export type RegistrationSettlement =
                'free' | 'instant' | 'invoice' | 'external';
            export type RegistrationStatus =
                | 'submitted'
                | 'approved'
                | 'rejected'
                | 'confirmed'
                | 'cancelled';
            export type RegistrationVisibility =
                'public' | 'link' | 'invite_only';
            export type SeatingMode = 'pick' | 'assign';
            export type TaxClass = 'standard' | 'reduced';
            export type WaitlistState =
                'queued' | 'offered' | 'converted' | 'expired' | 'withdrawn';
        }
    }
    namespace Resources {
        namespace Data {
            export type AdmissionSeatRowData = {
                readonly admissionId: string;
                readonly number: number;
                readonly placeRef: string | null;
                readonly isHeld: boolean;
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
            export type OperatorPlacementData = {
                readonly assignments: {
                    admissionId: string | null;
                    placeId: string;
                }[];
                readonly releaseAdmissionIds: string[];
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
                readonly registrationUrl: string | null;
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
            export type PlanWarningData = {
                readonly code: Konventix.Resources.Enums.PlanWarningCode;
                readonly placeIds: string[];
                readonly message: string;
            };
            export type RegistrationSeatCardData = {
                readonly registrantName: string | null;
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
            };
            export type RegistrationSeatTicketData = {
                readonly id: string;
                readonly holderName: string | null;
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
            export type SeatPickerData = {
                readonly registrationId: string;
                readonly claim: Konventix.Resources.Data.SeatClaimData;
                readonly categories: Konventix.Resources.Data.CategoryData[];
                readonly plans: Konventix.Resources.Data.PlanViewData[];
                readonly availability: Konventix.Resources.Data.PlanAvailabilityData;
                readonly currentPlaceIds: string[];
                readonly admissionId: string | null;
                readonly maxPlaces: number | null;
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
            export type TicketSeatActionData = {
                readonly admissionId: string;
                readonly placeLabel: string | null;
                readonly seatingMode: string;
                readonly noFreePlaces: boolean;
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
                'deleted' | 'category_changed' | 'blocked';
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
                'free' | 'mine' | 'held' | 'booked' | 'unavailable';
            export type PlanVersionSource = 'editor' | 'import' | 'copy';
            export type PlanWarningCode = 'overlap' | 'outside_zone';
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
    namespace Staffing {
        namespace Data {
            export type CrewMemberData = {
                readonly handle: string;
                readonly displayName: string;
                readonly avatarUrl: string | null;
                readonly onDutyNow: boolean;
            };
            export type CrewSectionData = {
                readonly teams: Konventix.Staffing.Data.CrewTeamData[];
            };
            export type CrewTeamData = {
                readonly name: string;
                readonly area: string | null;
                readonly memberCount: number;
                readonly members: Konventix.Staffing.Data.CrewMemberData[];
            };
            export type RosterAssignmentData = {
                readonly id: string;
                readonly userId: string;
                readonly displayName: string | null;
                readonly username: string | null;
                readonly state: 'offered' | 'accepted';
                readonly mine: boolean;
                readonly assignedByName: string | null;
            };
            export type RosterData = {
                readonly event: Konventix.Staffing.Data.RosterEventData;
                readonly teams: Konventix.Staffing.Data.RosterTeamData[];
                readonly shifts: Konventix.Staffing.Data.RosterShiftData[];
                readonly summary: Konventix.Staffing.Data.RosterSummaryData;
                readonly can: Konventix.Staffing.Data.RosterPermissionsData;
                readonly viewerUserId: string;
            };
            export type RosterDayData = {
                readonly dayId: string;
                readonly date: string;
                readonly label: string | null;
            };
            export type RosterEventData = {
                readonly id: string;
                readonly name: string | null;
                readonly slug: string | null;
                readonly timezone: string;
                readonly days: Konventix.Staffing.Data.RosterDayData[];
            };
            export type RosterNextShiftData = {
                readonly title: string;
                readonly teamName: string;
                readonly startsAt: string;
            };
            export type RosterPermissionsData = {
                readonly manageTeams: boolean;
                readonly manageShifts: boolean;
                readonly manageShiftRoles: boolean;
                readonly manageAssignments: boolean;
                readonly claimOwnShifts: boolean;
            };
            export type RosterRoleData = {
                readonly id: string;
                readonly name: string;
                readonly admissionRole: string;
                readonly requiredHeadcount: number;
                readonly assignments: Konventix.Staffing.Data.RosterAssignmentData[];
            };
            export type RosterShiftData = {
                readonly id: string;
                readonly teamId: string;
                readonly title: string;
                readonly startsAt: string;
                readonly endsAt: string;
                readonly dayId: string | null;
                readonly state: 'draft' | 'published' | 'cancelled';
                readonly version: number;
                readonly filled: number;
                readonly required: number;
                readonly coverage:
                    'full' | 'pending' | 'gap' | 'draft' | 'cancelled';
                readonly roles: Konventix.Staffing.Data.RosterRoleData[];
            };
            export type RosterSummaryData = {
                readonly publishedShifts: number;
                readonly filled: number;
                readonly required: number;
                readonly openOffers: number;
                readonly nextShift: Konventix.Staffing.Data.RosterNextShiftData | null;
            };
            export type RosterTeamData = {
                readonly id: string;
                readonly name: string;
                readonly area: string | null;
                readonly requiresApproval: boolean;
                readonly shiftCount: number;
            };
            export type ShiftInput = {
                readonly teamId: string;
                readonly title: string;
                readonly startsAt: string;
                readonly endsAt: string;
                readonly roles: Konventix.Staffing.Data.ShiftRoleInput[];
            };
            export type ShiftRoleInput = {
                readonly id: string | null;
                readonly name: string;
                readonly admissionRole: string;
                readonly requiredHeadcount: number;
            };
            export type TeamInput = {
                readonly name: string;
                readonly area: string | null;
                readonly requiresApproval: boolean;
            };
        }
        namespace Enums {
            export type AssignmentState =
                | 'offered'
                | 'accepted'
                | 'declined'
                | 'released'
                | 'completed'
                | 'no_show';
            export type Permission =
                | 'staffing.view-roster'
                | 'staffing.manage-teams'
                | 'staffing.manage-shift-roles'
                | 'staffing.manage-shifts'
                | 'staffing.manage-assignments'
                | 'staffing.claim-own-shifts';
        }
    }
    namespace Support {
        namespace Data {
            export type EscalationGroupData = {
                readonly id: string;
                readonly name: string;
                readonly members: Konventix.Support.Data.EscalationMemberData[];
            };
            export type EscalationGroupInputData = {
                readonly name: string;
                readonly userIds: string[];
            };
            export type EscalationMemberData = {
                readonly id: string;
                readonly name: string | null;
                readonly email: string | null;
                readonly lacksAccess: string[];
            };
            export type EscalationRoleData = {
                readonly key: string;
                readonly label: string;
                readonly presentOn: string[];
                readonly missingOn: string[];
                readonly lacksAccess: string[];
                readonly holderCount: number;
            };
            export type EscalationStageData = {
                readonly position: number;
                readonly delayMinutes: number;
                readonly pauseAtNight: boolean;
                readonly members: Konventix.Support.Data.EscalationMemberData[];
                readonly groupIds: string[];
                readonly roleKeys: string[];
            };
            export type EscalationStageInputData = {
                readonly delayMinutes: number;
                readonly pauseAtNight: boolean;
                readonly userIds: string[];
                readonly groupIds: string[] | null;
                readonly roleKeys: string[] | null;
            };
            export type EscalationStagesInputData = {
                readonly stages: Konventix.Support.Data.EscalationStageInputData[];
            };
            export type KnownIssueData = {
                readonly id: string;
                readonly notice: string;
            };
            export type SupportAssigneeInputData = {
                readonly assignedToUserId: string | null;
            };
            export type SupportAssigneeOptionData = {
                readonly id: string;
                readonly name: string | null;
                readonly email: string | null;
            };
            export type SupportClientContextData = {
                readonly pageCorrelationId: string | null;
                readonly url: string | null;
                readonly previousUrl: string | null;
                readonly previousCorrelationId: string | null;
                readonly recentVisits: Konventix.Support.Data.SupportVisitData[];
                readonly viewport: Konventix.Support.Data.SupportViewportData | null;
                readonly clientSentAt: string | null;
                readonly lastClientError: string | null;
            };
            export type SupportContextData = {
                readonly pageCorrelationId: string | null;
                readonly submitCorrelationId: string | null;
                readonly url: string | null;
                readonly route: string | null;
                readonly previousUrl: string | null;
                readonly previousCorrelationId: string | null;
                readonly recentVisits: Konventix.Support.Data.SupportVisitData[];
                readonly release: string | null;
                readonly commit: string | null;
                readonly brand: string | null;
                readonly event: string | null;
                readonly userId: string | null;
                readonly locale: string | null;
                readonly timezone: string | null;
                readonly userAgent: string | null;
                readonly viewport: Konventix.Support.Data.SupportViewportData | null;
                readonly clientSentAt: string | null;
                readonly receivedAt: string | null;
                readonly lastClientError: string | null;
            };
            export type SupportEscalationPersonData = {
                readonly id: string;
                readonly name: string | null;
            };
            export type SupportEscalationRowData = {
                readonly stagePosition: number;
                readonly escalatedAt: string;
                readonly notified: Konventix.Support.Data.SupportEscalationPersonData[];
                readonly skipped: Konventix.Support.Data.SupportEscalationPersonData[];
            };
            export type SupportExternalReferenceInputData = {
                readonly externalReference: string | null;
            };
            export type SupportInboxRowData = {
                readonly id: string;
                readonly reference: string;
                readonly categories: Konventix.Support.Enums.SupportCategory[];
                readonly state: Konventix.Support.Enums.SupportRequestState;
                readonly brandLabel: string;
                readonly release: string | null;
                readonly reporterLabel: string;
                readonly assignedToUserId: string | null;
                readonly assignedToName: string | null;
                readonly isKnownIssue: boolean;
                readonly createdAt: string | null;
            };
            export type SupportKnownIssueInputData = {
                readonly isKnownIssue: boolean;
                readonly knownIssueNotice: string | null;
            };
            export type SupportLinkReissueInputData = {
                readonly reference: string;
            };
            export type SupportMessageInputData = {
                readonly visibility: Konventix.Support.Enums.MessageVisibility;
                readonly body: string;
            };
            export type SupportMyRequestRowData = {
                readonly id: string;
                readonly reference: string;
                readonly categories: Konventix.Support.Enums.SupportCategory[];
                readonly state: Konventix.Support.Enums.SupportRequestState;
                readonly createdAt: string | null;
                readonly lastUpdateAt: string | null;
            };
            export type SupportReplyInputData = {
                readonly body: string;
            };
            export type SupportReporterRequestData = {
                readonly id: string;
                readonly reference: string;
                readonly categories: Konventix.Support.Enums.SupportCategory[];
                readonly message: string;
                readonly state: Konventix.Support.Enums.SupportRequestState;
                readonly context: Konventix.Support.Data.SupportContextData;
                readonly messages: Konventix.Support.Data.SupportRequestMessageData[];
                readonly canReply: boolean;
                readonly createdAt: string | null;
                readonly closedAt: string | null;
            };
            export type SupportRequestData = {
                readonly id: string;
                readonly reference: string;
                readonly filedOnBrandId: string | null;
                readonly categories: Konventix.Support.Enums.SupportCategory[];
                readonly message: string;
                readonly state: Konventix.Support.Enums.SupportRequestState;
                readonly isKnownIssue: boolean;
                readonly knownIssueNotice: string | null;
                readonly externalReference: string | null;
                readonly assignedToUserId: string | null;
                readonly reporterLabel: string;
                readonly contactConsent: boolean;
                readonly context: Konventix.Support.Data.SupportContextData;
                readonly messages: Konventix.Support.Data.SupportRequestMessageData[];
                readonly seenAt: string | null;
                readonly closedAt: string | null;
                readonly createdAt: string | null;
            };
            export type SupportRequestDetailData = {
                readonly request: Konventix.Support.Data.SupportRequestData;
                readonly brandLabel: string;
                readonly reporterContact: string | null;
                readonly allowedNext: Konventix.Support.Enums.SupportRequestState[];
                readonly pageLogsUrl: string | null;
                readonly submitLogsUrl: string | null;
                readonly escalations: Konventix.Support.Data.SupportEscalationRowData[];
                readonly nextEscalationAt: string | null;
                readonly assignedToName: string | null;
                readonly escalationTimezone: string;
            };
            export type SupportRequestInputData = {
                readonly categories: string[];
                readonly message: string;
                readonly email: string | null;
                readonly contactConsent: boolean;
                readonly context: Konventix.Support.Data.SupportClientContextData;
                readonly honeypot: string | null;
            };
            export type SupportRequestMessageData = {
                readonly id: string;
                readonly authorUserId: string | null;
                readonly isFromReporter: boolean;
                readonly visibility: Konventix.Support.Enums.MessageVisibility;
                readonly body: string;
                readonly createdAt: string | null;
            };
            export type SupportStateInputData = {
                readonly state: Konventix.Support.Enums.SupportRequestState;
            };
            export type SupportViewportData = {
                readonly width: number;
                readonly height: number;
                readonly dpr: number;
            };
            export type SupportVisitData = {
                readonly url: string;
                readonly correlationId: string | null;
                readonly at: string | null;
            };
        }
        namespace Enums {
            export type MessageVisibility = 'external' | 'internal';
            export type Permission =
                | 'support.view-requests'
                | 'support.triage-requests'
                | 'support.view-reporter-contact'
                | 'support.manage-escalation';
            export type SupportCategory =
                | 'purchase_affected'
                | 'visibility'
                | 'function'
                | 'display'
                | 'suggestion';
            export type SupportRequestState =
                'received' | 'seen' | 'in_progress' | 'resolved' | 'wont_fix';
        }
    }
}
