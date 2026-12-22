type SearchableProduct = {
    title?: string | null;
    barcode?: string | null;
    sku?: string | null;
};

const normalize = (value?: string | null) => (value ?? "").trim().toLowerCase();

/**
 * Búsqueda parcial del POS: nombre, EAN (barcode) o SKU,
 * sin distinguir mayúsculas ni espacios extremos.
 */
export function matchesProductSearch(
    product: SearchableProduct,
    query: string
): boolean {
    const needle = normalize(query);
    if (!needle) return true;

    return [product.title, product.barcode, product.sku].some((field) =>
        normalize(field).includes(needle)
    );
}

/**
 * Código exacto (Enter del escáner o tecleado): EAN o SKU.
 * Si un código coincide con el EAN de un producto y el SKU de otro,
 * gana el EAN, que es lo que lee el escáner.
 */
export function findProductByCode<T extends SearchableProduct>(
    products: T[],
    code: string
): T | undefined {
    const needle = normalize(code);
    if (!needle) return undefined;

    return (
        products.find((product) => normalize(product.barcode) === needle) ??
        products.find((product) => normalize(product.sku) === needle)
    );
}
