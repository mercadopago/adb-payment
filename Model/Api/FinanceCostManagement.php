<?php
/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Model\Api;

use Exception;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Payment\Model\Method\Logger;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\CartTotalRepositoryInterface;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Quote\Model\Quote;
use MercadoPago\AdbPayment\Api\Data\FinanceCostInterface;
use MercadoPago\AdbPayment\Api\Data\RulesForFinanceCostInterface;
use MercadoPago\AdbPayment\Api\FinanceCostManagementInterface;
use MercadoPago\AdbPayment\Gateway\Config\Config as MpConfig;
use MercadoPago\AdbPayment\Model\Metrics\MetricsClient;
use MercadoPago\AdbPayment\Model\Quote\FinanceCostApplicability;

/**
 * Model for application of Financing Cost in Order totals.
 */
class FinanceCostManagement implements FinanceCostManagementInterface
{
    /**
     * Highest finance cost accepted from the checkout, as a multiple of the amount it applies to.
     *
     * The installment total comes from the client, so only coherent values are stored: the finance
     * cost must be greater than minus the amount (a total above zero) and at most this multiple of it.
     * Anything else is discarded. The charged amount never depends on this value.
     */
    public const MAX_FINANCE_COST_RATIO = 3;

    /**
     * Tolerance used when comparing amounts that were rounded by the checkout.
     */
    public const AMOUNT_TOLERANCE = 0.01;

    /**
     * Metric sent when a finance cost is discarded for not being coherent with the amounts.
     */
    public const METRIC_FINANCE_COST_DISCARDED = 'mp_finance_cost_discarded';

    /**
     * @var CartRepositoryInterface
     */
    protected $quoteCartRepository;

    /**
     * @var CartTotalRepositoryInterface
     */
    protected $quoteTotalRepository;

    /**
     * @var MpConfig
     */
    protected $mpConfig;

    /**
     * @var Logger
     */
    protected $logger;

    /**
     * @var MetricsClient
     */
    protected $metricsClient;

    /**
     * @var FinanceCostApplicability
     */
    protected $applicability;

    /**
     * FinanceCostManagement constructor.
     *
     * @param CartRepositoryInterface      $quoteCartRepository
     * @param CartTotalRepositoryInterface $quoteTotalRepository
     * @param Logger                       $logger
     * @param MpConfig                     $mpConfig
     * @param MetricsClient           $metricsClient
     * @param FinanceCostApplicability $applicability
     */
    public function __construct(
        CartRepositoryInterface $quoteCartRepository,
        CartTotalRepositoryInterface $quoteTotalRepository,
        Logger $logger,
        MpConfig $mpConfig,
        MetricsClient $metricsClient,
        FinanceCostApplicability $applicability
    ) {
        $this->quoteCartRepository = $quoteCartRepository;
        $this->quoteTotalRepository = $quoteTotalRepository;
        $this->logger = $logger;
        $this->mpConfig = $mpConfig;
        $this->metricsClient = $metricsClient;
        $this->applicability = $applicability;
    }

    /**
     * Create Vault Card Id.
     *
     * @param int                          $cartId
     * @param FinanceCostInterface         $userSelect
     * @param RulesForFinanceCostInterface $rules
     *
     * @throws CouldNotSaveException
     * @throws NoSuchEntityException
     *
     * @return array
     */
    public function saveFinanceCost(
        $cartId,
        FinanceCostInterface $userSelect,
        RulesForFinanceCostInterface $rules
    ) {

        if ($rules->getPaymentMethod() === 'mercadopago_adbpayment_twocc'){
            return $this->saveFinanceCostTwoCc($cartId, $userSelect, $rules);
        }

        $calculate = [];
        $quoteCart = $this->quoteCartRepository->getActive($cartId);

        if (!$quoteCart->getItemsCount()) {
            throw new NoSuchEntityException(__('Cart %1 doesn\'t contain products', $cartId));
        }

        $quoteTotal = $this->quoteTotalRepository->get($cartId);
        $storeId = $quoteCart->getData(CartInterface::KEY_STORE_ID);

        $grandTotal = $this->mpConfig->formatPrice($quoteTotal->getBaseGrandTotal(), $storeId);
        $grandTotal -= $this->getAppliedBaseFinanceCost($quoteCart);
        $installment = $userSelect->getSelectedInstallment();
        $totalAmount = $this->mpConfig->formatPrice($rules->getTotalAmount(), $storeId);
        $financeCost = $totalAmount - $grandTotal;

        if ($installment <= 1) {
            $financeCost = null;
        } elseif (!$this->isCoherentFinanceCost($financeCost, $grandTotal)) {
            $this->reportDiscardedFinanceCost($cartId, (string) $rules->getPaymentMethod());
            $financeCost = null;
        }

        try {
            $this->syncPaymentMethod($quoteCart, $rules->getPaymentMethod());
            $this->setQuoteFinanceCost($quoteCart, $financeCost, $storeId);
            $this->quoteCartRepository->save($quoteCart);
        } catch (Exception $e) {
            $this->logger->debug(['Error to save finance cost' => $e->getMessage()]);
            throw new CouldNotSaveException(__('It was not possible to save on the installment cost amount'));
        }

        $calculate = [
            'finance_cost' => [
                'installment'   => $installment,
                'finance_cost'  => $financeCost,
                'grand_total'   => $grandTotal,
            ],
        ];

        return $calculate;
    }

    public function saveFinanceCostTwoCc(
        $cartId,
        FinanceCostInterface $userSelect,
        RulesForFinanceCostInterface $rules
    ) {

        if(!$userSelect->getSelectedInstallment()){
            return;
        }

        $calculate = [];
        $quoteCart = $this->quoteCartRepository->getActive($cartId);

        if (!$quoteCart->getItemsCount()) {
            throw new NoSuchEntityException(__('Cart %1 doesn\'t contain products', $cartId));
        }

        $quoteTotal = $this->quoteTotalRepository->get($cartId);
        $storeId = $quoteCart->getData(CartInterface::KEY_STORE_ID);

        $grandTotal = $this->mpConfig->formatPrice($quoteTotal->getBaseGrandTotal(), $storeId);
        $cardAmount = $this->mpConfig->formatPrice($rules->getCardAmount(), $storeId);
        $installment = $userSelect->getSelectedInstallment();
        $totalAmount = $this->mpConfig->formatPrice($rules->getTotalAmount(), $storeId);
        $orderAmount = $grandTotal - $this->getAppliedBaseFinanceCost($quoteCart);
        $cardFinanceCost = $totalAmount - $cardAmount;

        if ($cardAmount > $orderAmount + self::AMOUNT_TOLERANCE
            || !$this->isCoherentFinanceCost($cardFinanceCost, $cardAmount)
        ) {
            $this->reportDiscardedFinanceCost($cartId, (string) $rules->getPaymentMethod());
            $cardFinanceCost = 0.0;
        }

        $firstCardFinanceCost = $rules->getCardIndex() !== 0
            ? (float) $quoteCart->getData(FinanceCostInterface::FIRST_CARD_AMOUNT)
            : 0.0;
        $financeCost = $cardFinanceCost + $firstCardFinanceCost;

        // Each card cost is bounded by its own amount; the cost applied to the order must also be
        // coherent with the order amount, so the grand total always stays above zero. When it is
        // not, this card cost is discarded and, if still needed, the first card cost too.
        if (!$this->isCoherentFinanceCost($financeCost, $orderAmount)) {
            $this->reportDiscardedFinanceCost($cartId, (string) $rules->getPaymentMethod());
            $financeCost = $firstCardFinanceCost;

            if (!$this->isCoherentFinanceCost($financeCost, $orderAmount)) {
                $financeCost = 0.0;
            }
        }

        try {
            $quoteCart->setData(
                $rules->getCardIndex() === 0 ? FinanceCostInterface::FIRST_CARD_AMOUNT : FinanceCostInterface::SECOND_CARD_AMOUNT, $financeCost
            );
            $this->syncPaymentMethod($quoteCart, $rules->getPaymentMethod());
            $this->setQuoteFinanceCost($quoteCart, $financeCost, $storeId);
            $this->quoteCartRepository->save($quoteCart);
        } catch (Exception $e) {
            $this->logger->debug(['Error to save finance cost' => $e->getMessage()]);
            throw new CouldNotSaveException(__('It was not possible to save on the installment cost amount'));
        }

        $calculate = [
            'finance_cost' => [
                'installment'   => $installment,
                'finance_cost'  => $financeCost,
                'grand_total'   => $grandTotal,
            ],
        ];

        return $calculate;
    }

    /**
     * Keep the quote payment method in line with the card method the finance cost is for.
     *
     * The totals collector only applies the finance cost while the quote payment method is empty or a
     * Mercado Pago card method. A method saved earlier (e.g. after a failed Pix or Checkout Pro attempt)
     * would otherwise drop the cost just calculated. The method placed with the order still decides:
     * when it is not a card method, the collector drops the cost again.
     *
     * @param CartInterface $quoteCart
     * @param mixed         $method Payment method sent with the finance cost rules
     *
     * @return void
     */
    private function syncPaymentMethod(CartInterface $quoteCart, $method): void
    {
        if (!$quoteCart instanceof Quote) {
            return;
        }

        $payment = $quoteCart->getPayment();
        $currentMethod = $payment->getMethod();

        if (is_string($method) && in_array($method, FinanceCostApplicability::ELIGIBLE_METHODS, true)) {
            if ($currentMethod !== $method) {
                $payment->setMethod($method);
            }

            return;
        }

        // The saved card checkout sends no method: only clear a method that is not a card method.
        if (($method === null || $method === '')
            && !$this->applicability->isEligibleMethod($currentMethod === null ? null : (string) $currentMethod)
        ) {
            $payment->setMethod(null);
        }
    }

    /**
     * Get the base finance cost included in the quote base grand total.
     *
     * @param CartInterface $quoteCart
     *
     * @return float
     */
    private function getAppliedBaseFinanceCost(CartInterface $quoteCart): float
    {
        if ($quoteCart instanceof Quote) {
            return (float) $this->applicability->getAppliedFinanceCost($quoteCart)[1];
        }

        return (float) $quoteCart->getData(FinanceCostInterface::BASE_FINANCE_COST_AMOUNT);
    }

    /**
     * Store the finance cost, computed in base currency, in the quote base and quote currency fields.
     *
     * @param CartInterface $quoteCart
     * @param float|null    $baseFinanceCost
     * @param int|null      $storeId
     *
     * @return void
     */
    private function setQuoteFinanceCost(CartInterface $quoteCart, ?float $baseFinanceCost, $storeId): void
    {
        $financeCost = $baseFinanceCost;

        if ($baseFinanceCost !== null) {
            $rate = (float) $quoteCart->getData('base_to_quote_rate');
            $financeCost = $rate > 0
                ? $this->mpConfig->formatPrice($baseFinanceCost * $rate, $storeId)
                : $baseFinanceCost;
        }

        $quoteCart->setData(FinanceCostInterface::FINANCE_COST_AMOUNT, $financeCost);
        $quoteCart->setData(FinanceCostInterface::BASE_FINANCE_COST_AMOUNT, $baseFinanceCost);

        // The totals of a virtual quote were already collected while reading them: collect them
        // again on save so the new finance cost is applied.
        if ($quoteCart instanceof Quote) {
            $quoteCart->setTotalsCollectedFlag(false);
        }
    }

    /**
     * Log and count a finance cost discarded for not being coherent with the amounts.
     *
     * @param int|string $cartId
     * @param string     $paymentMethod
     *
     * @return void
     */
    private function reportDiscardedFinanceCost($cartId, string $paymentMethod): void
    {
        $this->logger->debug(['Discarded incoherent finance cost' => ['cart_id' => $cartId]]);

        try {
            $this->metricsClient->sendEvent(
                self::METRIC_FINANCE_COST_DISCARDED,
                $paymentMethod !== '' ? $paymentMethod : 'unknown'
            );
        } catch (\Throwable $e) {
            $this->logger->debug(['metric_error' => $e->getMessage()]);
        }
    }

    /**
     * Whether a finance cost computed from client data is coherent with the amount it applies to.
     *
     * @param float $financeCost
     * @param float $amount
     *
     * @return bool
     */
    private function isCoherentFinanceCost(float $financeCost, float $amount): bool
    {
        if (!is_finite($financeCost) || !is_finite($amount) || $amount <= 0) {
            return false;
        }

        return $financeCost > -$amount && $financeCost <= $amount * self::MAX_FINANCE_COST_RATIO;
    }
}
