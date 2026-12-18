<?php
/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Model\FinanceCost;

use Magento\Payment\Model\InfoInterface;
use Magento\Quote\Model\Quote;
use MercadoPago\AdbPayment\Api\Data\FinanceCostInterface;
use MercadoPago\AdbPayment\Model\Api\FinanceCostManagement;

/**
 * Keeps the card finance cost shown in the payment information consistent with the quote.
 *
 * The card finance cost is displayed on the success page, order emails and order view (in base
 * currency). It is taken from the quote finance cost, which FinanceCostManagement validated and the
 * totals collector applied, never from the checkout payload as is.
 */
class CardFinanceCost
{
    /**
     * Set the single card finance cost from the quote, or remove it when there is none.
     *
     * @param InfoInterface   $payment
     * @param string          $costKey         Additional information key of the card finance cost.
     * @param string|string[] $installmentsKey Additional information key(s) of the card installments.
     *
     * @return void
     */
    public function assignFromQuote(InfoInterface $payment, string $costKey, $installmentsKey): void
    {
        $financeCost = $this->getQuoteBaseFinanceCost($payment);
        $installments = 0;

        foreach ((array) $installmentsKey as $key) {
            $installments = max($installments, (int) $payment->getAdditionalInformation($key));
        }

        if ($financeCost === null || $installments <= 1) {
            $payment->unsAdditionalInformation($costKey);

            return;
        }

        $payment->setAdditionalInformation($costKey, $financeCost);
    }

    /**
     * Keep the two-card finance costs only when they are consistent with the quote finance cost.
     *
     * Each card cost must be coherent with the card amount and both together must match the quote
     * base finance cost; otherwise every card cost is removed. As on the order, a card cost is only
     * kept for a card paid in more than one installment.
     *
     * @param InfoInterface $payment
     * @param array         $cards   List of [cost key, amount key, installments key] for each card.
     *
     * @return void
     */
    public function keepConsistentWithQuote(InfoInterface $payment, array $cards): void
    {
        $financeCost = $this->getQuoteBaseFinanceCost($payment);
        $isConsistent = $financeCost !== null;
        $cardsCost = 0.0;

        foreach ($cards as [$costKey, $amountKey]) {
            $cardCost = $payment->getAdditionalInformation($costKey);

            if ($cardCost === null || $cardCost === '') {
                continue;
            }

            if (!$this->isCoherent($cardCost, $payment->getAdditionalInformation($amountKey))) {
                $isConsistent = false;
                break;
            }

            $cardsCost += (float) $cardCost;
        }

        $isConsistent = $isConsistent
            && abs($cardsCost - $financeCost) <= FinanceCostManagement::AMOUNT_TOLERANCE;

        foreach ($cards as $card) {
            $installmentsKey = $card[2] ?? null;
            $installments = $installmentsKey !== null
                ? (int) $payment->getAdditionalInformation($installmentsKey)
                : 2;

            if (!$isConsistent || $installments <= 1) {
                $payment->unsAdditionalInformation($card[0]);
            }
        }
    }

    /**
     * Whether a card finance cost is coherent with the card amount (same rule as FinanceCostManagement).
     *
     * @param mixed $financeCost
     * @param mixed $amount
     *
     * @return bool
     */
    public function isCoherent($financeCost, $amount): bool
    {
        if (!is_numeric($financeCost) || !is_numeric($amount)) {
            return false;
        }

        $financeCost = (float) $financeCost;
        $amount = (float) $amount;

        if (!is_finite($financeCost) || !is_finite($amount) || $amount <= 0) {
            return false;
        }

        return $financeCost > -$amount
            && $financeCost <= $amount * FinanceCostManagement::MAX_FINANCE_COST_RATIO;
    }

    /**
     * Get the non-zero base finance cost stored on the payment quote.
     *
     * @param InfoInterface $payment
     *
     * @return float|null
     */
    private function getQuoteBaseFinanceCost(InfoInterface $payment): ?float
    {
        $quote = method_exists($payment, 'getQuote') ? $payment->getQuote() : null;

        if (!$quote instanceof Quote) {
            return null;
        }

        $financeCost = $quote->getData(FinanceCostInterface::BASE_FINANCE_COST_AMOUNT);

        if (!is_numeric($financeCost) || (float) $financeCost === 0.0 || !is_finite((float) $financeCost)) {
            return null;
        }

        return (float) $financeCost;
    }
}
