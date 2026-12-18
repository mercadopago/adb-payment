<?php

/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Model\Order\Cancellation;

use Magento\Sales\Model\Order;
use MercadoPago\AdbPayment\Gateway\Config\Config;
use MercadoPago\AdbPayment\Helper\OrderApiHeadersBuilder;
use MercadoPago\AdbPayment\Model\MPApi\PaymentStatusLookup;

/**
 * Checks in Mercado Pago whether an expired Checkout Pro or Checkout Credits order can be cancelled.
 *
 * The payments are found through the order's current preference (`sales_order.ext_order_id`).
 * Only payments whose `external_reference` matches the order increment id are considered.
 * Any doubt keeps the order: the next cron run evaluates it again.
 */
class PaymentStatusVerifier
{
    /**
     * Statuses that keep the order because the payment can still be approved.
     */
    public const OPEN_STATUSES = ['pending', 'in_process', 'authorized', 'in_mediation'];

    /**
     * Statuses that do not move money to the seller.
     */
    public const TERMINAL_STATUSES = ['cancelled', 'rejected', 'refunded', 'charged_back'];

    /**
     * Approved status.
     */
    public const APPROVED = 'approved';

    /**
     * Reason reported when the payments of the order disagree, from the most to the least relevant.
     *
     * Every payment is read before deciding; an approved payment is reported as soon as it is found.
     * Same order as the Magento 2.3 module.
     */
    public const PRESERVE_PRIORITY = [
        CancellationDecision::PAYMENT_STILL_OPEN,
        CancellationDecision::PAYMENT_LINK_MISMATCH,
        CancellationDecision::PAYMENT_LOOKUP_FAILED,
        CancellationDecision::PAYMENT_RESPONSE_INCOMPLETE,
        CancellationDecision::PAYMENT_STATUS_UNKNOWN,
    ];

    /**
     * @var PaymentStatusLookup
     */
    protected $lookup;

    /**
     * @var OrderApiHeadersBuilder
     */
    protected $headersBuilder;

    /**
     * @var Config
     */
    protected $config;

    /**
     * @param PaymentStatusLookup    $lookup
     * @param OrderApiHeadersBuilder $headersBuilder
     * @param Config                 $config
     */
    public function __construct(
        PaymentStatusLookup $lookup,
        OrderApiHeadersBuilder $headersBuilder,
        Config $config
    ) {
        $this->lookup = $lookup;
        $this->headersBuilder = $headersBuilder;
        $this->config = $config;
    }

    /**
     * Decide whether the order can be cancelled.
     *
     * @param Order $order
     *
     * @return CancellationDecision
     */
    public function verify(Order $order): CancellationDecision
    {
        $preferenceId = trim((string) $order->getExtOrderId());
        if ($preferenceId === '') {
            return new CancellationDecision(false, CancellationDecision::MISSING_IDENTIFIER);
        }

        $headers = $this->buildHeaders($order);
        if ($headers === null) {
            return new CancellationDecision(false, CancellationDecision::PAYMENT_CREDENTIALS_UNAVAILABLE);
        }

        $reference = (string) $order->getIncrementId();
        $paymentIds = [];
        $decision = $this->findPaymentIds($preferenceId, $reference, $headers, $paymentIds);
        if ($decision !== null) {
            return $decision;
        }

        if (empty($paymentIds)) {
            return new CancellationDecision(true, CancellationDecision::PREFERENCE_WITHOUT_PAYMENT);
        }

        $preserveReasons = [];
        foreach ($paymentIds as $paymentId) {
            $status = null;
            $decision = $this->readPaymentStatus($paymentId, $reference, $headers, $status);
            if ($decision !== null) {
                // Keep reading: an approved payment found later is the reason that matters most.
                $preserveReasons[$decision->getReason()] = true;
                continue;
            }

            if ($status === self::APPROVED) {
                return new CancellationDecision(false, CancellationDecision::APPROVED_PAYMENT_FOUND);
            }

            if (in_array($status, self::OPEN_STATUSES, true)) {
                $preserveReasons[CancellationDecision::PAYMENT_STILL_OPEN] = true;
            }
        }

        foreach (self::PRESERVE_PRIORITY as $reason) {
            if (isset($preserveReasons[$reason])) {
                return new CancellationDecision(false, $reason);
            }
        }

        if (!empty($preserveReasons)) {
            // Any other doubt still keeps the order.
            return new CancellationDecision(false, (string) array_key_first($preserveReasons));
        }

        return new CancellationDecision(true, CancellationDecision::ALL_KNOWN_PAYMENTS_TERMINAL);
    }

    /**
     * Build the query headers with the credential of the environment the order was paid in.
     *
     * @param Order $order
     *
     * @return string[]|null Null when no credential matches that environment.
     */
    protected function buildHeaders(Order $order): ?array
    {
        try {
            return $this->getQueryHeaders($order);
        } catch (\Throwable $exception) {
            return null;
        }
    }

    /**
     * Headers of the Mercado Pago requests about the order, with the credential of the environment (test or
     * production) the preference was created in: Config::PAYMENT_IS_TEST on the payment. An order created
     * before it was saved uses the store's current credential. Used by the lookups and by the expiration
     * made by the cron after the cancellation (same rule as the Magento 2.3 module).
     *
     * @param Order $order
     *
     * @throws \Magento\Framework\Exception\LocalizedException When no credential matches the environment.
     * @throws \RuntimeException When the store has no credential.
     *
     * @return string[] Headers in the "Name: value" format.
     */
    public function getQueryHeaders(Order $order): array
    {
        $payment = $order->getPayment();
        $isTest = $payment ? $payment->getAdditionalInformation(Config::PAYMENT_IS_TEST) : null;
        $isTest = $isTest === null ? null : (bool) $isTest;
        $storeId = (int) $order->getStoreId();

        $token = $this->config->getPaymentQueryClientSecret($storeId, $isTest);
        if ($token === null || trim($token) === '') {
            // phpcs:ignore Magento2.Exceptions.DirectThrow
            throw new \RuntimeException('No Mercado Pago credential is configured for the store.');
        }

        return $this->headersBuilder->buildPaymentHeaders((string) $storeId, $isTest);
    }

    /**
     * Collect the payment ids of the preference.
     *
     * @param string   $preferenceId
     * @param string   $reference
     * @param string[] $headers
     * @param string[] $paymentIds
     *
     * @return CancellationDecision|null Null when the search was read completely.
     */
    protected function findPaymentIds(
        string $preferenceId,
        string $reference,
        array $headers,
        array &$paymentIds
    ): ?CancellationDecision {
        try {
            $data = $this->lookup->searchMerchantOrders($preferenceId, $headers);
        } catch (\UnexpectedValueException $exception) {
            return new CancellationDecision(false, CancellationDecision::PREFERENCE_LOOKUP_INCOMPLETE);
        } catch (\Throwable $exception) {
            return new CancellationDecision(false, CancellationDecision::PREFERENCE_LOOKUP_FAILED);
        }

        $elements = $this->readCompleteElements($data);
        if ($elements === null) {
            return new CancellationDecision(false, CancellationDecision::PREFERENCE_LOOKUP_INCOMPLETE);
        }

        // A credential from another account can return a valid, empty search.
        if ($elements === []) {
            try {
                $preference = $this->lookup->getPreference($preferenceId, $headers);
            } catch (\UnexpectedValueException $exception) {
                return new CancellationDecision(false, CancellationDecision::PREFERENCE_LOOKUP_INCOMPLETE);
            } catch (\Throwable $exception) {
                return new CancellationDecision(false, CancellationDecision::PREFERENCE_LOOKUP_FAILED);
            }

            if ($reference === '' || ($preference['id'] ?? null) !== $preferenceId
                || ($preference['external_reference'] ?? null) !== $reference
            ) {
                return new CancellationDecision(false, CancellationDecision::PAYMENT_LINK_MISMATCH);
            }
        }

        foreach ($elements as $merchantOrder) {
            if (!is_array($merchantOrder) || !isset($merchantOrder['payments'])
                || !is_array($merchantOrder['payments'])
            ) {
                return new CancellationDecision(false, CancellationDecision::PREFERENCE_LOOKUP_INCOMPLETE);
            }

            if ((string) ($merchantOrder['preference_id'] ?? '') !== $preferenceId
                || (string) ($merchantOrder['external_reference'] ?? '') !== $reference
            ) {
                return new CancellationDecision(false, CancellationDecision::PAYMENT_LINK_MISMATCH);
            }

            foreach ($merchantOrder['payments'] as $payment) {
                $paymentId = is_array($payment) ? (string) ($payment['id'] ?? '') : '';
                if (!ctype_digit($paymentId)) {
                    return new CancellationDecision(false, CancellationDecision::PREFERENCE_LOOKUP_INCOMPLETE);
                }
                $paymentIds[$paymentId] = $paymentId;
            }
        }

        $paymentIds = array_values($paymentIds);

        return null;
    }

    /**
     * Return the merchant orders only when the search returned all of them.
     *
     * @param array $data
     *
     * @return array|null
     */
    protected function readCompleteElements(array $data): ?array
    {
        if (!array_key_exists('elements', $data) || !array_key_exists('total', $data)) {
            return null;
        }

        $total = filter_var($data['total'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($total === false || is_bool($data['total'])) {
            return null;
        }

        $elements = $data['elements'];
        if ($elements === null && $total === 0) {
            return [];
        }

        if (!is_array($elements) || count($elements) !== $total) {
            return null;
        }

        return $elements;
    }

    /**
     * Read the status of one payment that belongs to the order.
     *
     * @param string      $paymentId
     * @param string      $reference
     * @param string[]    $headers
     * @param string|null $status
     *
     * @return CancellationDecision|null Null when the status was read.
     */
    protected function readPaymentStatus(
        string $paymentId,
        string $reference,
        array $headers,
        ?string &$status
    ): ?CancellationDecision {
        try {
            $payment = $this->lookup->getPayment($paymentId, $headers);
        } catch (\UnexpectedValueException $exception) {
            return new CancellationDecision(false, CancellationDecision::PAYMENT_RESPONSE_INCOMPLETE);
        } catch (\Throwable $exception) {
            return new CancellationDecision(false, CancellationDecision::PAYMENT_LOOKUP_FAILED);
        }

        if (!isset($payment['id'], $payment['status']) || !is_string($payment['status'])
            || !array_key_exists('external_reference', $payment)
        ) {
            return new CancellationDecision(false, CancellationDecision::PAYMENT_RESPONSE_INCOMPLETE);
        }

        if ((string) $payment['id'] !== $paymentId || (string) $payment['external_reference'] !== $reference) {
            return new CancellationDecision(false, CancellationDecision::PAYMENT_LINK_MISMATCH);
        }

        $status = $payment['status'];
        if ($status !== self::APPROVED
            && !in_array($status, self::OPEN_STATUSES, true)
            && !in_array($status, self::TERMINAL_STATUSES, true)
        ) {
            return new CancellationDecision(false, CancellationDecision::PAYMENT_STATUS_UNKNOWN);
        }

        return null;
    }
}
