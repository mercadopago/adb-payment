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
use Magento\Payment\Model\Method\Logger;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address\Total;
use MercadoPago\AdbPayment\Api\Data\FinanceCostInterface;
use MercadoPago\AdbPayment\Model\Api\FinanceCostManagement;
use MercadoPago\AdbPayment\Model\Metrics\MetricsClient;
use MercadoPago\AdbPayment\Model\Quote\FinanceCostApplicability;

/**
 * Keeps the quote grand total above zero after the finance cost was added to it.
 *
 * Runs on sales_quote_address_collect_totals_after, when all collectors (grand_total included)
 * already ran. When the finance cost is not coherent with the amount collected without it, or
 * leaves the grand total below the smallest currency unit, it is removed from the address total
 * and from the quote, so the order conversion only removes what was really added.
 */
class FinanceCostGrandTotalGuardObserver implements ObserverInterface
{
    /**
     * Metric sent when the finance cost is removed from the quote totals.
     */
    public const METRIC_FINANCE_COST_REMOVED_FROM_TOTALS = 'mp_finance_cost_removed_from_totals';

    /**
     * @var MetricsClient
     */
    private $metricsClient;

    /**
     * @var Logger
     */
    private $logger;

    /**
     * @param MetricsClient $metricsClient
     * @param Logger        $logger
     */
    public function __construct(
        MetricsClient $metricsClient,
        Logger $logger
    ) {
        $this->metricsClient = $metricsClient;
        $this->logger = $logger;
    }

    /**
     * Remove a finance cost that would leave the grand total without a coherent positive amount.
     *
     * @param Observer $observer
     *
     * @return void
     */
    public function execute(Observer $observer)
    {
        $event = $observer->getEvent();
        $total = $event->getData('total');
        $quote = $event->getData('quote');

        if (!$total instanceof Total || !$total->getData(FinanceCostInterface::FINANCE_COST_AMOUNT)) {
            return;
        }

        $financeCost = (float) $total->getData(FinanceCostInterface::FINANCE_COST_AMOUNT);
        $baseFinanceCost = (float) $total->getData(FinanceCostInterface::BASE_FINANCE_COST_AMOUNT);
        $grandTotal = (float) $total->getGrandTotal();
        $baseGrandTotal = (float) $total->getBaseGrandTotal();

        if ($this->isCoherent($financeCost, $grandTotal) && $this->isCoherent($baseFinanceCost, $baseGrandTotal)) {
            return;
        }

        $total->setGrandTotal($grandTotal - $financeCost);
        $total->setBaseGrandTotal($baseGrandTotal - $baseFinanceCost);
        $total->setTotalAmount(FinanceCostInterface::FINANCE_COST_AMOUNT, 0);
        $total->setBaseTotalAmount(FinanceCostInterface::BASE_FINANCE_COST_AMOUNT, 0);
        $total->setData(FinanceCostInterface::FINANCE_COST_AMOUNT, null);
        $total->setData(FinanceCostInterface::BASE_FINANCE_COST_AMOUNT, null);

        if ($quote instanceof Quote) {
            $quote->setData(FinanceCostInterface::FINANCE_COST_AMOUNT, null);
            $quote->setData(FinanceCostInterface::BASE_FINANCE_COST_AMOUNT, null);
            $quote->setData(FinanceCostInterface::FIRST_CARD_AMOUNT, null);
            $quote->setData(FinanceCostInterface::SECOND_CARD_AMOUNT, null);
        }

        $this->report($quote);
    }

    /**
     * Whether the finance cost included in a grand total is coherent with the amount without it.
     *
     * @param float $financeCost
     * @param float $grandTotal
     *
     * @return bool
     */
    private function isCoherent(float $financeCost, float $grandTotal): bool
    {
        $amount = $grandTotal - $financeCost;

        return is_finite($financeCost)
            && is_finite($grandTotal)
            && $grandTotal >= FinanceCostApplicability::MIN_GRAND_TOTAL
            && $financeCost <= $amount * FinanceCostManagement::MAX_FINANCE_COST_RATIO;
    }

    /**
     * Log and count the removal of the finance cost.
     *
     * @param mixed $quote
     *
     * @return void
     */
    private function report($quote): void
    {
        $method = null;

        if ($quote instanceof Quote && $quote->getPayment()) {
            $method = (string) $quote->getPayment()->getMethod();
        }

        $this->logger->debug([
            'Finance cost removed from quote totals' => [
                'quote_id' => $quote instanceof Quote ? $quote->getId() : null,
            ],
        ]);

        try {
            $this->metricsClient->sendEvent(
                self::METRIC_FINANCE_COST_REMOVED_FROM_TOTALS,
                $method ?: 'unknown'
            );
        } catch (\Throwable $e) {
            $this->logger->debug(['metric_error' => $e->getMessage()]);
        }
    }
}
