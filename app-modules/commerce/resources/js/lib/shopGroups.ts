/**
 * The shop lists its products already ordered by category (D-COM-33): the
 * categories by position, the products without one last. The page only has
 * to cut that list into runs of one heading — so the order, the headings and
 * the products inside each stay the server's. The group of products without
 * a category carries `category: null`; the page gives it the default heading.
 */
export type ShopGroup<P extends { category: { id: string } | null }> = {
    category: P['category'];
    products: P[];
};

export function groupByCategory<P extends { category: { id: string } | null }>(
    products: P[],
): ShopGroup<P>[] {
    const groups: ShopGroup<P>[] = [];

    for (const product of products) {
        const last = groups[groups.length - 1];

        if (last !== undefined && last.category?.id === product.category?.id) {
            last.products.push(product);

            continue;
        }

        groups.push({ category: product.category, products: [product] });
    }

    return groups;
}
