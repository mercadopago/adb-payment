<?php
/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Gateway\Request;

use InvalidArgumentException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Payment\Gateway\Data\PaymentDataObjectInterface;
use Magento\Payment\Gateway\Request\BuilderInterface;
use Magento\Payment\Model\InfoInterface;
use MercadoPago\AdbPayment\Gateway\Config\Config;
use MercadoPago\AdbPayment\Gateway\Config\ConfigTwoCc;
use MercadoPago\AdbPayment\Gateway\Data\Order\OrderAdapterFactory;
use MercadoPago\AdbPayment\Gateway\SubjectReader;

/**
 * Gateway Requests Payment by Card Data.
 */
class TransactionInfoDataRequest implements BuilderInterface
{

    /**
     * Transaction Info block name.
     */
    public const TRANSACTION_INFO = 'transaction_info';

    /**
     * Transaction Amount block name.
     */
    public const TRANSACTION_AMOUNT = 'transaction_amount';

    /**
     * Payment Method Id name block name.
     */
    public const PAYMENT_METHOD_ID = 'payment_method_id';

    /**
     * Installments block name.
     */
    public const INSTALLMENTS = 'installments';

    /**
     * Cc Token block name.
     */
    public const TOKEN = 'token';

    /**
     * Num Cards.
     */
    public const NUM_CARDS = 2;

    /**
     * Tolerance when comparing the sum of the card amounts with the order total.
     */
    public const AMOUNT_TOLERANCE = 0.01;

    /**
     * Tolerance for sites whose amounts have no decimals (one currency unit).
     */
    public const AMOUNT_TOLERANCE_WITHOUT_DECIMALS = 1;

    /**
     * Sites whose amounts are formatted without decimals (see Config::formatPrice).
     */
    public const SITES_WITHOUT_DECIMALS = ['MCO', 'MLC'];

    /**
     * @var SubjectReader
     */
    protected $subjectReader;

    /**
     * @var Config
     */
    protected $config;

    /**
     * @var ConfigTwoCc
     */
    protected $configTwoCc;

    /**
     * @var OrderAdapterFactory
     */
    protected $orderAdapterFactory;

    /**
     * @param SubjectReader            $subjectReader
     * @param Config                   $config
     * @param ConfigTwoCc              $configTwoCc
     * @param OrderAdapterFactory $orderAdapterFactory
     */
    public function __construct(
        SubjectReader $subjectReader,
        Config $config,
        ConfigTwoCc $configTwoCc,
        OrderAdapterFactory $orderAdapterFactory
    ) {
        $this->subjectReader = $subjectReader;
        $this->config = $config;
        $this->configTwoCc = $configTwoCc;
        $this->orderAdapterFactory = $orderAdapterFactory;
    }

    /**
     * Build.
     *
     * @param array $buildSubject
     *
     * @throws LocalizedException
     */
    public function build(array $buildSubject)
    {
        if (!isset($buildSubject['payment'])
            || !$buildSubject['payment'] instanceof PaymentDataObjectInterface
        ) {
            throw new InvalidArgumentException('Payment data object should be provided');
        }

        $paymentDO = $buildSubject['payment'];
        $payment = $paymentDO->getPayment();
        $order = $paymentDO->getOrder();
        $result = [];

        $result = $this->getDataPaymetTwoCc($payment, $order);

        return $result;

    }

    /**
     * Data for CC.
     *
     * @param InfoInterface $payment
     * @param mixed         $order
     *
     * @throws LocalizedException
     *
     * @return array
     */
    public function getDataPaymetTwoCc($payment, $order)
    {
        $this->validateCardAmounts($payment, $order);

        $instruction = [];

        $instruction[self::TRANSACTION_INFO] = [];

        for ($i = 0; $i < self::NUM_CARDS; $i++):
            $cardInfo = [
                self::TRANSACTION_AMOUNT => $this->config->formatPrice((float) $payment->getAdditionalInformation('card_'.$i.'_amount'), $order->getStoreId()),
                self::INSTALLMENTS       => (int) $payment->getAdditionalInformation('card_'.$i.'_installments') ?: 1,
                self::TOKEN              => $payment->getAdditionalInformation('card_'.$i.'_number_token'),
                self::PAYMENT_METHOD_ID  => strtolower((string) $payment->getAdditionalInformation('card_'.$i.'_type')),
            ];

            array_push($instruction[self::TRANSACTION_INFO], $cardInfo);
        endfor;

        return $instruction;
    }

    /**
     * Refuse the payment when the card amounts do not add up to the order total.
     *
     * Each card amount must be positive and their sum must match the value sent as transaction_amount
     * (see getTransactionAmount()), within AMOUNT_TOLERANCE (one unit on sites without decimals).
     *
     * @param InfoInterface $payment
     * @param mixed         $order
     *
     * @throws LocalizedException
     *
     * @return void
     */
    protected function validateCardAmounts($payment, $order)
    {
        $storeId = $order->getStoreId();
        $grandTotal = $this->config->formatPrice($this->getTransactionAmount($payment), $storeId);
        $cardsTotal = 0.0;

        for ($i = 0; $i < self::NUM_CARDS; $i++) {
            $cardAmount = $payment->getAdditionalInformation('card_'.$i.'_amount');

            if (!is_numeric($cardAmount)) {
                throw $this->cardAmountsMismatch();
            }

            $cardAmount = $this->config->formatPrice($cardAmount, $storeId);

            if (!is_finite($cardAmount) || $cardAmount <= 0) {
                throw $this->cardAmountsMismatch();
            }

            $cardsTotal += $cardAmount;
        }

        $tolerance = in_array($this->config->getMpSiteId($storeId), self::SITES_WITHOUT_DECIMALS, true)
            ? self::AMOUNT_TOLERANCE_WITHOUT_DECIMALS
            : self::AMOUNT_TOLERANCE;

        if (round(abs($cardsTotal - $grandTotal), 2) > $tolerance) {
            throw $this->cardAmountsMismatch();
        }
    }

    /**
     * Get the amount sent as transaction_amount for the payment.
     *
     * Computed exactly as TransactionAmountDataRequest does: the module OrderAdapter built from the
     * payment order, whose getGrandTotalAmount() is the order grand total (order currency). The core
     * gateway OrderAdapter in the payment data object returns the base grand total instead, so it is
     * not used here.
     *
     * @param InfoInterface $payment
     *
     * @throws LocalizedException When the payment has no order.
     *
     * @return float
     */
    private function getTransactionAmount($payment): float
    {
        $order = method_exists($payment, 'getOrder') ? $payment->getOrder() : null;

        if (!$order) {
            throw $this->cardAmountsMismatch();
        }

        return (float) $this->orderAdapterFactory->create(['order' => $order])->getGrandTotalAmount();
    }

    /**
     * Build the exception used when the card amounts do not match the order total.
     *
     * @return LocalizedException
     */
    private function cardAmountsMismatch(): LocalizedException
    {
        return new LocalizedException(
            __('The card amounts do not match the order total. Please review the amounts and try again.')
        );
    }
}
