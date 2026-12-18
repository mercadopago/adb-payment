<?php
/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Plugin;

use Magento\Payment\Model\Method\Free;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Quote\Model\Quote;
use MercadoPago\AdbPayment\Model\Quote\FinanceCostApplicability;

/**
 * Keeps the zero subtotal checkout unavailable while an installment finance cost is applied to the quote totals.
 *
 * A grand total of zero must never depend on the finance cost, which only applies to the
 * Mercado Pago card methods.
 */
class FreeMethodFinanceCostValidation
{
    /**
     * @var FinanceCostApplicability
     */
    private $applicability;

    /**
     * @param FinanceCostApplicability $applicability
     */
    public function __construct(FinanceCostApplicability $applicability)
    {
        $this->applicability = $applicability;
    }

    /**
     * Make the free method unavailable when the quote totals include a finance cost.
     *
     * @param Free               $subject
     * @param bool               $result
     * @param CartInterface|null $quote
     *
     * @return bool
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function afterIsAvailable(Free $subject, $result, $quote = null)
    {
        if (!$result || !$quote instanceof Quote) {
            return $result;
        }

        [$financeCost, $baseFinanceCost] = $this->applicability->getAppliedFinanceCost($quote);

        return $financeCost === 0.0 && $baseFinanceCost === 0.0;
    }
}
