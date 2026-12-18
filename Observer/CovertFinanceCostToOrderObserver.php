<?php
/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use MercadoPago\AdbPayment\Api\Data\FinanceCostInterface;
use MercadoPago\AdbPayment\Model\Quote\FinanceCostApplicability;

/**
 * Observer Class from Covert Finance Cost To Order.
 */
class CovertFinanceCostToOrderObserver implements ObserverInterface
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
     * Excecute convert finance cost.
     *
     * The quote grand total includes the finance cost, while the order amount must not (Mercado Pago
     * applies the installment cost itself), so the amount the totals collector added is removed from
     * the order grand total. The finance cost is only recorded on the order for Mercado Pago card
     * payments in more than one installment.
     *
     * @param Observer $observer
     *
     * @return void
     */
    public function execute(Observer $observer)
    {
        /* @var \Magento\Sales\Model\Order $order */
        $order = $observer->getEvent()->getData('order');
        /* @var \Magento\Quote\Model\Quote $quote */
        $quote = $observer->getEvent()->getData('quote');

        [$financeCost, $baseFinanceCost] = $this->applicability->getAppliedFinanceCost($quote);

        $order->setBaseGrandTotal($order->getBaseGrandTotal() - $baseFinanceCost);
        $order->setGrandTotal($order->getGrandTotal() - $financeCost);

        $payment = $order->getPayment();

        if (!$financeCost || !$payment || !$this->applicability->hasInstallments($payment)) {
            $financeCost = null;
            $baseFinanceCost = null;
        }

        $order->setData(FinanceCostInterface::FINANCE_COST_AMOUNT, $financeCost);
        $order->setData(FinanceCostInterface::BASE_FINANCE_COST_AMOUNT, $baseFinanceCost);
    }
}
