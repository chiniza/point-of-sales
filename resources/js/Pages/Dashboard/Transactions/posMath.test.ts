import { describe, expect, it } from 'vitest';
import {
    countCartItems,
    quickCashAmounts,
    pricingSignature,
    summarizePricing,
    manualDiscountError,
} from './posMath';

describe('posMath', () => {
    it('summarizes a pricing preview', () => {
        const totals = summarizePricing({
            summary: {
                base_subtotal: 100000,
                promo_discount_total: 5000,
                subtotal_after_promo: 95000,
                voucher_discount_total: 0,
                loyalty_discount_total: 0,
                tax_total: 10450,
                additional_tax_total: 0,
                grand_total: 105450,
            },
        });

        expect(totals.baseSubtotal).toBe(100000);
        expect(totals.payable).toBe(105450);
        expect(totals.additionalTaxTotal).toBe(0);
    });

    it('falls back to the cart total when the preview is empty', () => {
        expect(summarizePricing({}, 75000).baseSubtotal).toBe(75000);
        expect(summarizePricing(null, 75000).payable).toBe(0);
    });

    it('builds quick cash amounts around the payable total', () => {
        expect(quickCashAmounts(0)).toEqual([]);
        expect(quickCashAmounts(89)).toEqual([89, 100, 500]);
    });

    it('counts cart quantities and builds a pricing signature', () => {
        const carts = [
            { id: 3, qty: 2 },
            { id: 7, qty: 1 },
        ];

        expect(countCartItems(carts)).toBe(3);
        expect(pricingSignature(carts)).toBe('3:2|7:1');
    });
    it('blocks manual discount without reason, over subtotal, or to $0', () => {
        expect(manualDiscountError({ discount: 0, subtotal: 1000 })).toBeNull();
        expect(manualDiscountError({ discount: 100, subtotal: 1000, reason: '' })).toBe('reason');
        expect(manualDiscountError({ discount: 100, subtotal: 1000, reason: 'ok' })).toBe('reason');
        expect(manualDiscountError({ discount: 1500, subtotal: 1000, reason: 'Acordado' })).toBe('exceeds');
        expect(manualDiscountError({ discount: 1000, subtotal: 1000, reason: 'Acordado' })).toBe('zero');
        // Cupón ya cubre parte: el manual no puede llevar mercancía a $0.
        expect(manualDiscountError({ discount: 800, subtotal: 1000, voucherDiscount: 200, reason: 'Acordado' })).toBe('zero');
        expect(manualDiscountError({ discount: 100, subtotal: 1000, reason: 'Cliente frecuente' })).toBeNull();
    });
});
