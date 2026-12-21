<?php

/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Model\Api;

use Magento\Framework\Exception\NoSuchEntityException;
use MercadoPago\AdbPayment\Api\PaymentStatusManagementInterface;
use MercadoPago\AdbPayment\Api\QuoteMpPaymentRepositoryInterface;
use MercadoPago\AdbPayment\Model\MPApi\PaymentGet;
use Magento\Quote\Api\CartRepositoryInterface;

/**
 * Model for get Payment Status.
 */
class PaymentStatusManagement implements PaymentStatusManagementInterface
{

    /**
     * @var PaymentGet
     */
    protected $paymentGet;

    /**
     * @var CartRepositoryInterface
     */
    protected $quoteRepository;

    /**
     * @var QuoteMpPaymentRepositoryInterface
     */
    protected $quoteMpPaymentRepository;

    /**
     * @var CheckoutOwnershipValidator
     */
    protected $ownershipValidator;

    /**
     * Mp Payment Id.
     */
    public const PAYMENT_ID = 'payment_id';

    /**
     * Mp Payment Id value.
     */
    public const ID = 'id';

    /**
     * Mp Payment Status.
     */
    public const STATUS = 'status';

    /**
     * Mp Payment Status detail.
     */
    public const STATUS_DETAIL = 'status_detail';

    /**
     * Mp Payment Data.
     */
    public const DATA = 'data';

    /**
     * @param PaymentGet                        $paymentGet
     * @param CartRepositoryInterface           $quoteRepository
     * @param QuoteMpPaymentRepositoryInterface $quoteMpPaymentRepository
     * @param CheckoutOwnershipValidator        $ownershipValidator
     */
    public function __construct(
        PaymentGet $paymentGet,
        CartRepositoryInterface $quoteRepository,
        QuoteMpPaymentRepositoryInterface $quoteMpPaymentRepository,
        CheckoutOwnershipValidator $ownershipValidator
    ) {
        $this->paymentGet = $paymentGet;
        $this->quoteRepository = $quoteRepository;
        $this->quoteMpPaymentRepository = $quoteMpPaymentRepository;
        $this->ownershipValidator = $ownershipValidator;
    }

    /**
     * Payment Status.
     *
     * Only the 3DS payment recorded for a quote of the current checkout session (or of the logged-in
     * customer) can be queried. Any other combination is reported as not found.
     *
     * @param string $paymentId
     * @param string $cartId
     *
     * @throws NoSuchEntityException
     *
     * @return array
     */
    public function getPaymentStatus(
        $paymentId,
        $cartId
    ) {
        $paymentId = $this->ownershipValidator->normalizeId($paymentId);
        $quoteId = $this->ownershipValidator->normalizeId($cartId);

        if ($paymentId === null || $quoteId === null || !$this->ownershipValidator->canAccessQuote($quoteId)) {
            throw $this->paymentNotFound();
        }

        $quoteMpPayment = $this->quoteMpPaymentRepository->getByQuoteId($quoteId);

        if ($quoteMpPayment === null
            || $this->ownershipValidator->normalizeId((string) $quoteMpPayment->getPaymentId()) !== $paymentId
        ) {
            throw $this->paymentNotFound();
        }

        try {
            $quote = $this->quoteRepository->getActive($quoteId);
        } catch (NoSuchEntityException $e) {
            throw $this->paymentNotFound();
        }
        $storeId = $quote->getStoreId();
        $payment = $this->paymentGet->get((string) $paymentId, (string) $storeId);

        $paymentInfo[self::DATA] = [
            self::PAYMENT_ID    => $payment[self::ID],
            self::STATUS        => $payment[self::STATUS],
            self::STATUS_DETAIL   => $payment[self::STATUS_DETAIL],
        ];

        return $paymentInfo;
    }

    /**
     * Build the exception used when the payment cannot be queried by the current session.
     *
     * @return NoSuchEntityException
     */
    private function paymentNotFound(): NoSuchEntityException
    {
        return new NoSuchEntityException(
            __("The entity that was requested doesn't exist. Verify the entity and try again.")
        );
    }
}
