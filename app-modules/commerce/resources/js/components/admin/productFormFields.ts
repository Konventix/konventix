// local-type: form state of the product edit form, shared by its page and cards
export type ProductFormFields = {
    name: string;
    slug: string;
    description: string | null;
    eventId: string | null;
    imageMediaId: string | null;
    taxClass: Konventix.Commerce.Enums.TaxClass;
    unitAmountNet: string;
    priceDisplay: Konventix.Commerce.Enums.PriceDisplay;
    published: boolean;
    // F5a (D-COM-26, D-COM-33). The deadline is typed as the reader's wall
    // clock and sent as an instant (`toInstant`), like a sales window.
    categoryId: string | null;
    ageRestriction: Konventix.Commerce.Enums.AgeRestriction;
    preOrderDeadlineAt: string;
    // D-COM-34: entered gross, VAT included — the amount the buyer pays.
    depositGross: string | null;
    // F5b: how the goods reach the buyer; one type per order (D-COM-21).
    fulfillmentType: Konventix.Commerce.Enums.FulfillmentType;
    // Only read by the server when `variants` is empty — the capacity of
    // the single implicit variant a product with none still needs.
    stockCapacity: number;
    variants: Konventix.Commerce.Data.ProductVariantData[];
};
