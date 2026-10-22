<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import Heading from '@/components/Heading.vue';
import { formatDateTime } from '@/lib/datetime';
import { resolveRegisteredComponent } from '@/lib/moduleComponents';
import { formatMoney } from '@/lib/money';
import { displayUnitAmount, taxNote } from '@/lib/purchaseTexts';
import { show as showProduct } from '@/routes/commerce/shop';
import AgeRestrictionBadge from '../../components/AgeRestrictionBadge.vue';
import { fulfillmentTypeLabel } from '../../lib/labels';
import { groupByCategory } from '../../lib/shopGroups';

/**
 * The brand's public shop listing (ADR-0047, Task 8) — every published
 * product, brand-scoped by `BelongsToBrand` like any other brand host page.
 * The variant select and quantity picker live one level down, on
 * `Show.vue`; this screen only ever links there.
 *
 * Goods are not all a brand sells (#240): Registration contributes its own
 * types through the `shop.index` slot and this page renders whatever comes
 * back without knowing what it is, the same way the event landing page
 * renders Commerce's card. The empty-shelf line is therefore about the
 * goods alone: a brand with no merchandise and a dozen ticket types is not
 * an empty shop.
 *
 * F5a (D-COM-33): the list arrives ordered by category and is cut into one
 * section per heading; products without a category sit under the default
 * heading at the end. A product shows its youth-protection mark, its
 * pre-order deadline and whether that deadline has passed.
 *
 * F5b (D-COM-21, D-COM-25, D-COM-28): a product to collect says so — at the
 * event (with its pickup point, or that it cannot be ordered yet) or at the
 * organiser, whose address the page names once.
 */
type SlotContribution = {
    module: string;
    component: string;
    props: Record<string, unknown>;
};

type Product = Konventix.Commerce.Data.ShopProductData;

const props = defineProps<{
    products: Product[];
    slots: SlotContribution[];
    /**
     * The brand's currency (#234): a public price names it rather than
     * assuming a symbol, the same way every order, cart and invoice line
     * on this instance already does.
     */
    currency: string;
    /** F5b: where `pickup` goods are collected; empty when none is listed. */
    pickupAddress: string[];
}>();

// Headings only when the brand uses categories at all: a shop whose products
// are all uncategorised keeps its plain list.
const groups = computed(() => groupByCategory(props.products));
const hasCategories = computed(() =>
    props.products.some((product) => product.category !== null),
);
</script>

<template>
    <Head :title="$t('Shop')" />

    <div
        class="mx-auto flex w-full max-w-3xl flex-col gap-8 p-6 text-text lg:p-8"
    >
        <Heading
            as="h1"
            :title="$t('Shop')"
            :description="$t('Merchandise for this brand')"
        />

        <!--
            #240: "nothing here" is now only about the goods — a brand with
            no merchandise and a dozen ticket types is not an empty shop, and
            the contributions below say so themselves.
        -->
        <p v-if="props.products.length === 0" class="text-sm text-text-muted">
            {{ $t('No merchandise yet.') }}
        </p>

        <p
            v-if="props.pickupAddress.length > 0"
            class="text-sm text-text-muted"
            data-test="pickup-address"
        >
            {{
                $t(
                    'Goods to collect at the organiser are collected at: :address.',
                    {
                        address: props.pickupAddress.join(', '),
                    },
                )
            }}
        </p>

        <section
            v-for="group in groups"
            :key="group.category?.id ?? 'uncategorised'"
            class="flex flex-col gap-4"
            :aria-labelledby="`shop-group-${group.category?.id ?? 'uncategorised'}`"
            data-test="shop-group"
        >
            <div v-if="hasCategories" class="flex flex-col gap-1">
                <h2
                    :id="`shop-group-${group.category?.id ?? 'uncategorised'}`"
                    class="text-lg font-medium text-text"
                >
                    {{ group.category?.name ?? $t('Other') }}
                </h2>
                <p
                    v-if="group.category?.description"
                    class="max-w-prose text-sm text-text-muted"
                >
                    {{ group.category.description }}
                </p>
            </div>

            <ul class="grid gap-4 sm:grid-cols-2">
                <li v-for="product in group.products" :key="product.id">
                    <Link
                        :href="showProduct(product.slug).url"
                        class="flex h-full flex-col gap-3 rounded-surfaces edge-surfaces border-border bg-surface-raised p-4 shadow-surfaces-flat transition hover:border-accent"
                    >
                        <img
                            v-if="product.imageUrl"
                            :src="product.imageUrl"
                            :alt="product.name"
                            class="aspect-square w-full rounded-surfaces-panel object-cover"
                        />

                        <div class="flex items-start justify-between gap-2">
                            <span
                                class="min-w-0 font-medium break-words text-text"
                            >
                                {{ product.name }}
                            </span>
                            <span
                                class="flex shrink-0 flex-wrap justify-end gap-1"
                            >
                                <AgeRestrictionBadge
                                    :restriction="product.ageRestriction"
                                />
                                <span
                                    v-if="product.soldOut"
                                    class="rounded-controls-pill edge-controls-flat bg-danger/15 px-2 py-0.5 text-xs font-medium text-danger shadow-controls-flat"
                                >
                                    {{ $t('Sold out') }}
                                </span>
                            </span>
                        </div>

                        <p
                            v-if="product.description"
                            class="line-clamp-2 text-sm text-text-muted"
                        >
                            {{ product.description }}
                        </p>

                        <span class="mt-auto text-sm font-medium text-text">
                            {{
                                formatMoney(
                                    displayUnitAmount(product),
                                    props.currency,
                                )
                            }}
                            <span class="font-normal text-text-muted">
                                {{
                                    taxNote(
                                        product.priceDisplay,
                                        product.smallBusinessScheme,
                                    )
                                }}
                            </span>
                        </span>

                        <span
                            v-if="product.depositNet"
                            class="text-xs text-text-muted"
                            data-test="deposit-note"
                        >
                            {{
                                $t('plus :amount deposit', {
                                    amount: formatMoney(
                                        product.priceDisplay === 'gross'
                                            ? (product.depositGross ??
                                                  product.depositNet)
                                            : product.depositNet,
                                        props.currency,
                                    ),
                                })
                            }}
                        </span>

                        <span
                            v-if="product.fulfillmentType !== 'none'"
                            class="text-xs"
                            :class="
                                product.pickupPointMissing
                                    ? 'font-medium text-danger'
                                    : 'text-text-muted'
                            "
                            data-test="fulfillment"
                        >
                            <template v-if="product.pickupPointMissing">
                                {{
                                    $t(
                                        'Cannot be ordered yet: the event has no pickup point.',
                                    )
                                }}
                            </template>
                            <template v-else-if="product.pickupPointName">
                                {{
                                    $t(':type, at “:point”', {
                                        type: fulfillmentTypeLabel(
                                            product.fulfillmentType,
                                        ),
                                        point: product.pickupPointName,
                                    })
                                }}
                            </template>
                            <template v-else>
                                {{
                                    fulfillmentTypeLabel(
                                        product.fulfillmentType,
                                    )
                                }}
                            </template>
                        </span>

                        <span
                            v-if="product.preOrderDeadlineAt"
                            class="text-xs"
                            :class="
                                product.preOrderClosed
                                    ? 'font-medium text-danger'
                                    : 'text-text-muted'
                            "
                            data-test="pre-order-deadline"
                        >
                            <template v-if="product.preOrderClosed">
                                {{ $t('Pre-order closed') }}
                            </template>
                            <template v-else>
                                {{
                                    $t('Pre-order until :deadline', {
                                        deadline: formatDateTime(
                                            product.preOrderDeadlineAt,
                                        ),
                                    })
                                }}
                            </template>
                        </span>
                    </Link>
                </li>
            </ul>
        </section>

        <template v-for="slot in props.slots" :key="slot.component">
            <component
                :is="resolveRegisteredComponent(slot.component)"
                v-if="resolveRegisteredComponent(slot.component)"
                v-bind="slot.props"
            />
        </template>
    </div>
</template>
