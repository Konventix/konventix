declare namespace Konventix {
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
                readonly fulfillmentType: string;
                readonly pickupPointName: string | null;
                readonly pickupAddress: string | null;
                readonly pickupCode: string | null;
                readonly minimumAge: number | null;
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
            export type BulkCancelItemData = {
                readonly orderId: string;
                readonly reference: string;
                readonly cancelled: boolean;
                readonly reason: string | null;
            };
            export type BulkCancelOutcomeData = {
                readonly cancelled: number;
                readonly skipped: number;
                readonly items: Konventix.Commerce.Data.BulkCancelItemData[];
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
                readonly fulfillment: Konventix.Commerce.Data.FulfillmentData | null;
                readonly fulfillmentProblem: string | null;
                readonly fulfillmentProblemUrl: string | null;
                readonly transferNotice: string | null;
                readonly paymentMethodsProblem: string | null;
                readonly defaultChoice: string | null;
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
            export type CommerceBookkeepingSettingsData = {
                readonly consultantNumber: number | null;
                readonly clientNumber: number | null;
                readonly glAccountLength: number;
                readonly debtorAccount: string;
                readonly revenueStandard: string;
                readonly revenueReduced: string;
                readonly revenueReverseCharge: string;
                readonly revenueSmallBusiness: string;
            };
            export type CommerceBrandSettingsData = {
                readonly reversalRepaymentDays: number;
                readonly defaultPaymentMethod: undefined | string | null;
            };
            export type CommerceEventOpenData = {
                readonly provider: string;
                readonly providerLabel: string;
                readonly currency: string;
                readonly count: number;
                readonly gross: string;
            };
            export type CommerceEventOptionData = {
                readonly id: string;
                readonly name: string;
            };
            export type CommerceEventPaidData = {
                readonly currency: string;
                readonly gross: string;
                readonly count: number;
                readonly refunded: string;
            };
            export type CommerceEventReversedData = {
                readonly currency: string;
                readonly count: number;
                readonly gross: string;
            };
            export type CommerceEventStatsData = {
                readonly paid: Konventix.Commerce.Data.CommerceEventPaidData[];
                readonly open: Konventix.Commerce.Data.CommerceEventOpenData[];
                readonly reversed: Konventix.Commerce.Data.CommerceEventReversedData[];
            };
            export type CommerceOrderBillingPartyData = {
                readonly organizationName: string | null;
                readonly recipientName: string | null;
                readonly email: string | null;
                readonly addressLine: string | null;
                readonly postalCode: string | null;
                readonly city: string | null;
                readonly countryCode: string | null;
                readonly vatId: string | null;
                readonly hasPostalAddress: boolean;
            };
            export type CommerceOrderCreditNoteData = {
                readonly id: string;
                readonly number: string;
                readonly totalGross: string;
                readonly reasonCode: string | null;
                readonly issuedOn: string;
                readonly documentReady: boolean;
            };
            export type CommerceOrderDetailData = {
                readonly order: Konventix.Commerce.Data.CommerceOrderDetailOrderData;
                readonly lines: Konventix.Commerce.Data.OrderCreditLineData[];
                readonly invoice: Konventix.Commerce.Data.CommerceOrderInvoiceData | null;
                readonly payments: Konventix.Commerce.Data.CommerceOrderPaymentData[];
                readonly reversals: Konventix.Commerce.Data.OrderReversalData[];
                readonly unappliedPayment: Konventix.Commerce.Data.UnappliedPaymentData | null;
                readonly creditNotes: Konventix.Commerce.Data.CommerceOrderCreditNoteData[];
            };
            export type CommerceOrderDetailOrderData = {
                readonly id: string;
                readonly brandId: string;
                readonly brand: string;
                readonly settlesType: string;
                readonly settlesId: string;
                readonly status: string;
                readonly currency: string;
                readonly totalNet: string;
                readonly totalTax: string;
                readonly totalGross: string;
                readonly taxTreatment: string;
                readonly provider: string | null;
                readonly providerLabel: string | null;
                readonly method: string | null;
                readonly methodLabel: string | null;
                readonly brandToday: string;
                readonly settlementDueOn: string | null;
                readonly remindedAt: string | null;
                readonly paidAt: string | null;
                readonly createdAt: string | null;
                readonly stockNote: string | null;
                readonly legacy: Konventix.Commerce.Data.CommerceOrderLegacyData | null;
                readonly billingAddressRequired: boolean;
                readonly billingParty: Konventix.Commerce.Data.CommerceOrderBillingPartyData | null;
            };
            export type CommerceOrderInvoiceData = {
                readonly id: string;
                readonly number: string;
                readonly issuedOn: string;
                readonly dueOn: string;
                readonly totalGross: string;
                readonly documentReady: boolean;
                readonly billingParty: Konventix.Commerce.Data.CommerceOrderInvoicePartyData;
            };
            export type CommerceOrderInvoicePartyData = {
                readonly name: string;
                readonly email: string | null;
                readonly city: string | null;
                readonly countryCode: string | null;
                readonly vatId: string | null;
            };
            export type CommerceOrderLegacyData = {
                readonly source: string | null;
                readonly reference: string | null;
            };
            export type CommerceOrderPaymentData = {
                readonly id: string;
                readonly provider: string;
                readonly providerLabel: string;
                readonly methodLabel: string | null;
                readonly reference: string | null;
                readonly status: string;
                readonly amount: string;
                readonly currency: string;
                readonly externalId: string | null;
                readonly failureReason: string | null;
                readonly receivedAt: string | null;
                readonly failedAt: string | null;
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
                readonly ownerUsername: string | null;
                readonly ownerEmail: string | null;
                readonly maxUses: number | null;
                readonly uses: number;
                readonly disabled: boolean;
            };
            export type CouponEditorAudienceData = {
                readonly rule: string;
                readonly eventId: string;
                readonly label: string | null;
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
                readonly targets: Konventix.Commerce.Data.CouponEditorTargetData[];
                readonly audiences: Konventix.Commerce.Data.CouponEditorAudienceData[];
                readonly uses: number;
                readonly codes: number;
            };
            export type CouponEditorTargetData = {
                readonly kind: string;
                readonly targetId: string;
                readonly label: string | null;
            };
            export type CouponRecipientHitData = {
                readonly id: string;
                readonly name: string;
                readonly email: string;
                readonly username: string;
            };
            export type CouponRedemptionRowData = {
                readonly id: string;
                readonly code: string;
                readonly payerName: string | null;
                readonly payerUsername: string | null;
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
            export type EventRevenueStatsData = {
                readonly paid: Konventix.Commerce.Data.CommerceEventPaidData[];
                readonly open: Konventix.Commerce.Data.CommerceEventOpenData[];
                readonly reversed: Konventix.Commerce.Data.CommerceEventReversedData[];
                readonly canBook: boolean;
                readonly canHandOver: boolean;
                readonly pickupOrders: number;
            };
            export type FulfillmentData = {
                readonly type: Konventix.Commerce.Enums.FulfillmentType;
                readonly pickupPointName: string | null;
                readonly pickupAddress: string[];
            };
            export type FulfillmentTypeOptionData = {
                readonly value: Konventix.Commerce.Enums.FulfillmentType;
                readonly selectable: boolean;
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
                readonly fulfillment: Konventix.Commerce.Data.FulfillmentData | null;
                readonly pickup: Konventix.Commerce.Data.MyPickupData | null;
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
            export type MyPickupData = {
                readonly code: string;
                readonly qrSvg: string;
                readonly lines: Konventix.Commerce.Data.PickupLineData[];
                readonly open: boolean;
                readonly minimumAge: number | null;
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
                readonly fulfillmentType: string;
                readonly pickupPointName: string | null;
                readonly pickupAddress: string | null;
                readonly pickupCode: string | null;
                readonly minimumAge: number | null;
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
            export type OrderRowData = {
                readonly id: string;
                readonly reference: string;
                readonly payerName: string | null;
                readonly payerUsername: string | null;
                readonly pendingProvider: string | null;
                readonly pendingProviderLabel: string | null;
                readonly settlementDueOn: string | null;
                readonly remindedAt: string | null;
                readonly daysOverdue: number;
                readonly settlesType: string;
                readonly settlesId: string;
                readonly eventId: string | null;
                readonly status: string;
                readonly currency: string;
                readonly totalNet: string;
                readonly totalGross: string;
                readonly taxTreatment: string;
                readonly provider: string | null;
                readonly providerLabel: string | null;
                readonly method: string | null;
                readonly methodLabel: string | null;
                readonly reversals: Konventix.Commerce.Data.OrderReversalData[];
                readonly unappliedPayment: Konventix.Commerce.Data.UnappliedPaymentData | null;
                readonly paidAt: string | null;
                readonly createdAt: string | null;
                readonly legacySource: string | null;
                readonly brandToday: string;
                readonly invoice: Konventix.Commerce.Data.OrderRowInvoiceData | null;
            };
            export type OrderRowInvoiceData = {
                readonly id: string;
                readonly number: string;
                readonly dueOn: string;
                readonly documentReady: boolean;
            };
            export type OverdueOrderPreviewData = {
                readonly id: string;
                readonly reference: string;
                readonly payerName: string | null;
                readonly payerUsername: string | null;
                readonly currency: string;
                readonly totalGross: string;
                readonly settlementDueOn: string | null;
                readonly daysOverdue: number;
            };
            export type PayOrderData = {
                readonly id: string;
                readonly status: string;
                readonly currency: string;
                readonly smallBusinessScheme: boolean;
                readonly totalNet: string;
                readonly totalTax: string;
                readonly totalGross: string;
                readonly lines: Konventix.Commerce.Data.MyOrderLineData[];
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
                readonly fulfillmentType: string;
                readonly pickupPointName: string | null;
                readonly pickupAddress: string | null;
                readonly pickupCode: string | null;
                readonly minimumAge: number | null;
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
            export type PickingListData = {
                readonly eventId: string;
                readonly pickupPoint: Konventix.Commerce.Data.PickupPointStatusData;
                readonly orderCount: number;
                readonly rows: Konventix.Commerce.Data.PickingListRowData[];
            };
            export type PickingListRowData = {
                readonly variantId: string;
                readonly label: string;
                readonly sku: string | null;
                readonly total: number;
                readonly prepared: number;
                readonly open: number;
                readonly handedOver: number;
                readonly depositGross: string | null;
                readonly currency: string;
            };
            export type PickupCodeMailData = {
                readonly orderNumberShort: string;
                readonly recipientName: string | null;
                readonly fulfillmentType: string;
                readonly pickupPointName: string | null;
                readonly pickupAddress: string | null;
                readonly pickupCode: string;
                readonly minimumAge: number | null;
                readonly lines: {
                    label: string;
                    quantity: number;
                }[];
                readonly eventName: string | null;
                readonly eventStartsAt: string | null;
                readonly orderUrl: string;
                readonly ordersUrl: string;
                readonly qrContentId: string | null;
            };
            export type PickupConsoleData = {
                readonly eventId: string;
                readonly pickupPoint: Konventix.Commerce.Data.PickupPointStatusData;
                readonly orders: Konventix.Commerce.Data.PickupOrderData[];
                readonly selected: Konventix.Commerce.Data.PickupOrderData | null;
                readonly counts: Konventix.Commerce.Data.PickupCountsData;
                readonly truncated: boolean;
                readonly status: Konventix.Commerce.Enums.PickupListFilter;
                readonly search: string | null;
                readonly limit: number;
            };
            export type PickupCountsData = {
                readonly all: number;
                readonly open: number;
                readonly paid: number;
                readonly prepared: number;
                readonly partial: number;
                readonly done: number;
            };
            export type PickupLineData = {
                readonly orderLineId: string;
                readonly label: string;
                readonly quantity: number;
                readonly handedOverQuantity: number;
                readonly creditedQuantity: number;
                readonly leftQuantity: number;
                readonly status: Konventix.Commerce.Enums.FulfillmentStatus | null;
                readonly minimumAge: number | null;
                readonly preparedAt: string | null;
                readonly handedOverAt: string | null;
            };
            export type PickupOrderData = {
                readonly orderId: string;
                readonly orderReference: string;
                readonly pickupCode: string;
                readonly fulfillmentType: Konventix.Commerce.Enums.FulfillmentType;
                readonly eventId: string | null;
                readonly paidAt: string | null;
                readonly buyerName: string | null;
                readonly buyerUsername: string | null;
                readonly ticketCheckedIn: boolean | null;
                readonly lines: Konventix.Commerce.Data.PickupLineData[];
                readonly open: boolean;
                readonly progress: Konventix.Commerce.Enums.PickupProgress;
                readonly minimumAge: number | null;
            };
            export type PickupPointStatusData = {
                readonly eventId: string;
                readonly state: 'none' | 'one' | 'several';
                readonly names: string[];
            };
            export type PickupReminderMailData = {
                readonly orderNumberShort: string;
                readonly recipientName: string | null;
                readonly fulfillmentType: string;
                readonly pickupPointName: string | null;
                readonly pickupAddress: string | null;
                readonly pickupCode: string;
                readonly minimumAge: number | null;
                readonly openLines: {
                    label: string;
                    quantity: number;
                }[];
                readonly eventName: string | null;
                readonly eventStartsAt: string | null;
                readonly orderUrl: string;
                readonly ordersUrl: string;
                readonly qrContentId: string | null;
            };
            export type PosOrderData = {
                readonly id: string;
                readonly reference: string;
                readonly buyerName: string | null;
                readonly buyerUsername: string | null;
                readonly email: string | null;
                readonly currency: string;
                readonly totalGross: string;
                readonly reversed: boolean;
            };
            export type PosStatusData = {
                readonly paid: boolean;
                readonly expected: number;
                readonly tickets: Konventix.Commerce.Data.PosTicketData[];
                readonly ready: boolean;
            };
            export type PosTicketData = {
                readonly reference: string;
                readonly issuedAt: string;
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
            export type ProductCategoryOptionData = {
                readonly id: string;
                readonly name: string;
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
                readonly depositGross: string | null;
                readonly fulfillmentType: Konventix.Commerce.Enums.FulfillmentType;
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
                readonly depositGross: string | null;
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
                readonly depositGross: string | null;
                readonly fulfillmentType: Konventix.Commerce.Enums.FulfillmentType;
            };
            export type SaveStripeSettingsData = {
                readonly secretKey: string;
                readonly webhookSecret: string;
                readonly publishableKey: string | null;
            };
            export type SettlementAccountCardData = {
                readonly id: string;
                readonly provider: string;
                readonly label: string | null;
                readonly checkoutLabel: string | null;
                readonly statementDescriptorSuffix: string | null;
                readonly providerAccountId: string | null;
                readonly connectedAt: string | null;
                readonly offered: boolean;
                readonly details:
                    | Konventix.Commerce.Data.BankTransferDetailsData
                    | Konventix.Commerce.Data.OnSiteDetailsData
                    | null;
            };
            export type SettlementBrandCardData = {
                readonly id: string;
                readonly name: string;
                readonly accounts: Konventix.Commerce.Data.SettlementAccountCardData[];
                readonly connectableProviders: Array<
                    'stripe' | 'mollie' | 'unzer' | 'bank_transfer' | 'on_site'
                >;
                readonly takesNoPayment: boolean;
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
                readonly fulfillmentType: Konventix.Commerce.Enums.FulfillmentType;
                readonly pickupPointName: string | null;
                readonly pickupPointMissing: boolean;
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
            export type SlotContributionData = {
                readonly module: string;
                readonly component: string;
                readonly props: Record<string, any>;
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
            export type UncollectedOrderData = {
                readonly id: string;
                readonly reference: string;
                readonly payerName: string | null;
                readonly payerUsername: string | null;
                readonly currency: string;
                readonly totalGross: string;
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
            export type FulfillmentRefusal =
                | 'mixed'
                | 'other_event'
                | 'no_ticket'
                | 'no_pickup_point'
                | 'no_event'
                | 'not_available';
            export type FulfillmentStatus = 'paid' | 'prepared' | 'handed_over';
            export type FulfillmentType =
                'none' | 'pickup_at_event' | 'pickup' | 'shipping';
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
                | 'deferred-order-placed'
                | 'checkout-abandoned';
            export type OrderStatus =
                | 'pending'
                | 'paid'
                | 'cancelled'
                | 'refunded'
                | 'payment_reversed'
                | 'abandoned';
            export type PaymentMethod =
                'bank_transfer' | 'cash' | 'card_terminal' | 'other';
            export type PaymentStatus =
                | 'pending'
                | 'succeeded'
                | 'failed'
                | 'expired'
                | 'reversed'
                | 'superseded';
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
            export type PickupListFilter =
                'open' | 'paid' | 'prepared' | 'partial' | 'done' | 'all';
            export type PickupProgress =
                'paid' | 'prepared' | 'partial' | 'done';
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
}
