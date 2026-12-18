<?php

/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Model\Quote;

use Magento\Payment\Model\InfoInterface;
use Magento\Quote\Model\Quote;
use MercadoPago\AdbPayment\Api\Data\FinanceCostInterface;
use MercadoPago\AdbPayment\Gateway\Config\ConfigCc;
use MercadoPago\AdbPayment\Gateway\Config\ConfigCcVault;
use MercadoPago\AdbPayment\Gateway\Config\ConfigTwoCc;

/**
 * Decides when the installment finance cost stored on a quote takes part in its totals.
 *
 * The finance cost is only meaningful for the Mercado Pago card methods paid in installments. The quote
 * totals collector, the order conversion observer and the order total validation plugin share these
 * rules, so the amount added to the quote grand total is exactly the amount removed from the order.
 */
class FinanceCostApplicability
{
    /**
     * Payment methods that support an installment finance cost.
     */
    public const ELIGIBLE_METHODS = [
        ConfigCc::METHOD,
        ConfigTwoCc::METHOD,
        ConfigCcVault::METHOD,
    ];

    /**
     * Additional information keys holding the installments of each eligible method.
     *
     * The saved card checkout sends card_installments and its data is assigned by the card method
     * observer (the vault method delegates assignData to the card method); cc_installments is kept
     * for the saved card observer.
     */
    public const INSTALLMENT_KEYS = [
        ConfigCc::METHOD      => ['card_installments'],
        ConfigCcVault::METHOD => ['card_installments', 'cc_installments'],
        ConfigTwoCc::METHOD   => ['card_0_installments', 'card_1_installments'],
    ];

    /**
     * Smallest grand total a finance cost may leave on the quote.
     */
    public const MIN_GRAND_TOTAL = 0.01;

    /**
     * Whether the finance cost can be applied for the quote payment method.
     *
     * A quote whose payment method is not chosen yet keeps the finance cost, so the checkout summary
     * shows it while the customer selects the installments; the method is always set before the
     * totals are collected for an order.
     *
     * @param string|null $method
     * @return bool
     */
    public function isEligibleMethod(?string $method): bool
    {
        if ($method === null || $method === '') {
            return true;
        }

        return in_array($method, self::ELIGIBLE_METHODS, true);
    }

    /**
     * Whether the finance cost can be applied to the quote.
     *
     * @param Quote $quote
     * @return bool
     */
    public function isEligibleQuote(Quote $quote): bool
    {
        $payment = $quote->getPayment();

        return $this->isEligibleMethod($payment ? (string) $payment->getMethod() : null);
    }

    /**
     * Get the finance cost that the totals collector added to the quote, in quote and base currency.
     *
     * @param Quote $quote
     * @return float[] [finance cost, base finance cost]
     */
    public function getAppliedFinanceCost(Quote $quote): array
    {
        $address = $quote->isVirtual() ? $quote->getBillingAddress() : $quote->getShippingAddress();

        if ($address && $address->hasData(FinanceCostInterface::FINANCE_COST_AMOUNT)) {
            return [
                (float) $address->getData(FinanceCostInterface::FINANCE_COST_AMOUNT),
                (float) $address->getData(FinanceCostInterface::BASE_FINANCE_COST_AMOUNT),
            ];
        }

        if (!$this->isEligibleQuote($quote)) {
            return [0.0, 0.0];
        }

        return [
            (float) $quote->getData(FinanceCostInterface::FINANCE_COST_AMOUNT),
            (float) $quote->getData(FinanceCostInterface::BASE_FINANCE_COST_AMOUNT),
        ];
    }

    /**
     * Remove the finance cost stored on the quote.
     *
     * @param Quote $quote
     * @return void
     */
    public function clearStoredFinanceCost(Quote $quote): void
    {
        foreach ([
            FinanceCostInterface::FINANCE_COST_AMOUNT,
            FinanceCostInterface::BASE_FINANCE_COST_AMOUNT,
            FinanceCostInterface::FIRST_CARD_AMOUNT,
            FinanceCostInterface::SECOND_CARD_AMOUNT,
        ] as $key) {
            if ($quote->getData($key) !== null) {
                $quote->setData($key, null);
            }
        }
    }

    /**
     * Whether the order payment was made with an eligible method in more than one installment.
     *
     * @param InfoInterface $payment Quote or order payment.
     * @return bool
     */
    public function hasInstallments(InfoInterface $payment): bool
    {
        $method = method_exists($payment, 'getMethod') ? (string) $payment->getMethod() : '';

        if (!isset(self::INSTALLMENT_KEYS[$method])) {
            return false;
        }

        foreach (self::INSTALLMENT_KEYS[$method] as $key) {
            if ((int) $payment->getAdditionalInformation($key) > 1) {
                return true;
            }
        }

        return false;
    }
}
