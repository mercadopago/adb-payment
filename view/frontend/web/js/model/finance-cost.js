/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

define([], function () {
    'use strict';

    /**
     * Read a numeric field of the quote totals.
     *
     * @param {Object} totals
     * @param {String} field
     * @returns {Number}
     */
    function getNumber(totals, field) {
        var value = parseFloat(totals[field]);

        return isFinite(value) ? value : 0;
    }

    /**
     * Rate from the base currency to the quote currency, derived from the totals.
     *
     * The subtotal is not affected by the finance cost, so it is preferred over the grand total.
     *
     * @param {Object} totals
     * @returns {Number}
     */
    function getBaseToQuoteRate(totals) {
        var baseSubtotal = getNumber(totals, 'base_subtotal'),
            subtotal = getNumber(totals, 'subtotal'),
            baseGrandTotal = getNumber(totals, 'base_grand_total'),
            grandTotal = getNumber(totals, 'grand_total');

        if (totals.base_currency_code && totals.base_currency_code === totals.quote_currency_code) {
            return 1;
        }

        if (baseSubtotal > 0 && subtotal > 0) {
            return subtotal / baseSubtotal;
        }

        if (baseGrandTotal > 0 && grandTotal > 0) {
            return grandTotal / baseGrandTotal;
        }

        return 1;
    }

    return {
        /**
         * Finance cost of the quote in base currency.
         *
         * The finance_cost_amount total segment is in quote currency, like the other segments; its base
         * currency value comes in the base_finance_cost_amount extension attribute.
         *
         * @param {Object} totals Quote totals (quote.totals()).
         * @returns {Number}
         */
        getBaseFinanceCost: function (totals) {
            var segments = totals && totals.total_segments ? totals.total_segments : [],
                financeCost = 0,
                baseFinanceCost = null,
                attributes,
                i;

            for (i = 0; i < segments.length; i++) {
                if (segments[i] && segments[i].code === 'finance_cost_amount') {
                    financeCost = parseFloat(segments[i].value);
                    attributes = segments[i].extension_attributes || {};
                    baseFinanceCost = parseFloat(attributes.base_finance_cost_amount);
                }
            }

            // Exact base value sent by the server (Plugin\FinanceCostTotalSegmentBaseAmount).
            if (baseFinanceCost !== null && isFinite(baseFinanceCost)) {
                return baseFinanceCost;
            }

            if (!financeCost || !isFinite(financeCost)) {
                return 0;
            }

            // Fallback: convert the rounded quote currency value with the rate derived from the totals.
            return Math.round(financeCost / getBaseToQuoteRate(totals) * 100) / 100;
        },

        /**
         * Base grand total without the finance cost: the amount the installments are calculated on.
         *
         * @param {Object} totals Quote totals (quote.totals()).
         * @returns {Number}
         */
        getBaseAmountWithoutFinanceCost: function (totals) {
            if (!totals) {
                return 0;
            }

            return Math.round((getNumber(totals, 'base_grand_total') - this.getBaseFinanceCost(totals)) * 100) / 100;
        }
    };
});
