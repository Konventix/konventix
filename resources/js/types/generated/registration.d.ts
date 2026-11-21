declare namespace Konventix {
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
            export type DoorPhaseData = {
                readonly startsAt: string;
                readonly feeNet: string;
                readonly inPhase: boolean;
                readonly feeEndPrice: Konventix.Platform.Data.EndPriceData | null;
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
            export type EntryConditionRowData = {
                readonly id: string;
                readonly brandName: string;
                readonly key: string;
                readonly name: string;
                readonly assertionText: string;
                readonly verification: string;
                readonly archived: boolean;
                readonly types: number;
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
                readonly rowSeatsMin: number | null;
                readonly rowSeatsMax: number | null;
            };
            export type MyRegistrationBillingData = {
                readonly recipientName: string;
                readonly email: string | null;
                readonly addressLine: string | null;
                readonly postalCode: string | null;
                readonly city: string | null;
                readonly countryCode: string | null;
                readonly vatId: string | null;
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
                readonly isAddOn: boolean;
            };
            export type MyRegistrationGrantData = {
                readonly kind: string;
                readonly role: string;
                readonly quantity: number;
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
                readonly isAddOn: boolean;
                readonly door: Konventix.Registration.Data.DoorPhaseData | null;
            };
            export type QuotaData = {
                readonly name: string;
                readonly capacity: number;
                readonly resourceTypeId: string | null;
            };
            export type QuotaRowData = {
                readonly id: string;
                readonly name: string;
                readonly brandId: string;
                readonly brandName: string;
                readonly resourceTypeId: string | null;
                readonly categoryName: string | null;
                readonly capacity: number;
                readonly consumed: number;
                readonly remaining: number;
                readonly typeNames: string[];
            };
            export type RegistrationEventStatsData = {
                readonly brandId: string | null;
                readonly counts: Record<string, number>;
                readonly salesCurve: {
                    timezone: string;
                    days: { date: string; count: number; total: number }[];
                };
                readonly types: {
                    id: string;
                    name: string;
                    sold: number;
                    capacity: number | null;
                    remaining: number | null;
                    offer: 'offered' | 'not_yet' | 'ended' | 'link' | 'invite';
                    salesStart: string | null;
                    editUrl: string;
                    row: Konventix.Registration.Data.RowTicketFiguresData | null;
                }[];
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
                readonly rowSoldOut: boolean;
                readonly door: Konventix.Registration.Data.DoorPhaseData | null;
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
            export type RegistrationRowData = {
                readonly id: string;
                readonly eventId: string;
                readonly registrant: string;
                readonly registrantEmail: string | null;
                readonly registrantUsername: string | null;
                readonly organization: string | null;
                readonly status: string;
                readonly paymentStatus: string;
                readonly submittedAt: string;
                readonly approvable: boolean;
                readonly quantity: number;
                readonly reducible: boolean;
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
                readonly paymentMethods: string[];
                readonly defaultPaymentMethod: string | null;
                readonly isAddOn: boolean;
                readonly doorStartsAt: string | null;
                readonly doorFeeNet: string | null;
                readonly doorPaymentMethods: string[];
            };
            export type RegistrationTypeOptionData = {
                readonly id: string;
                readonly name: string;
            };
            export type RegistrationTypeRowData = {
                readonly id: string;
                readonly name: string;
                readonly eventName: string;
                readonly eventPageUrl: string | null;
                readonly visibility: string;
                readonly approval: string;
                readonly settlement: string;
                readonly confirmationGate: string;
                readonly price: string | null;
                readonly registrations: number;
            };
            export type RowTicketFiguresData = {
                readonly rows: number;
                readonly people: number;
                readonly seats: number;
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
            export type TicketStatsBlockData = {
                readonly eventId: string;
                readonly mode: 'event' | 'types';
                readonly registrationTypeIds: string[];
                readonly display: 'numbers' | 'status';
                readonly fewLeftThreshold: number;
                readonly label: string | null;
            };
            export type TicketStatsEditorOptionsData = {
                readonly types: Konventix.Registration.Data.TicketStatsEditorTypeData[];
            };
            export type TicketStatsEditorTypeData = {
                readonly id: string;
                readonly eventId: string;
                readonly name: string;
                readonly visibility: Konventix.Registration.Enums.RegistrationVisibility;
            };
            export type TicketStatsResolvedData = {
                readonly found: boolean;
                readonly heading: string | null;
                readonly display: 'numbers' | 'status';
                readonly rows: Konventix.Registration.Data.TicketStatsRowData[];
            };
            export type TicketStatsRowData = {
                readonly name: string | null;
                readonly state: Konventix.Registration.Enums.TicketStatsState;
                readonly salesStart: string | null;
                readonly sold: number | null;
                readonly total: number | null;
                readonly available: number | null;
            };
            export type TicketTypeAvailabilityData = {
                readonly id: string;
                readonly name: string;
                readonly sold: number;
                readonly capacity: number | null;
                readonly row: Konventix.Registration.Data.RowTicketFiguresData | null;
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
            export type TicketStatsState =
                | 'before-sale'
                | 'on-sale'
                | 'few-left'
                | 'sold-out'
                | 'in-carts'
                | 'after-sale';
            export type WaitlistState =
                'queued' | 'offered' | 'converted' | 'expired' | 'withdrawn';
        }
    }
}
