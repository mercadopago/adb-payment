<?php

/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Model\Api;

use MercadoPago\AdbPayment\Api\QuoteMpPaymentRepositoryInterface;
use MercadoPago\AdbPayment\Api\QuoteMpPaymentManagementInterface;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Quote\Model\MaskedQuoteIdToQuoteIdInterface;
use Magento\Framework\Exception\NoSuchEntityException;

/**
 * Model for quote MPPayment details.
 */
class QuoteMpPaymentManagement implements QuoteMpPaymentManagementInterface
{

    /**
     * @var QuoteMpPaymentRepositoryInterface
     */
    protected $quoteMpPaymentRepository;

    /**
     * @var CustomerSession
     */
    protected $customerSession;

    /**
     * @var \Magento\Quote\Model\MaskedQuoteIdToQuoteIdInterface
     */
    private $maskedQuoteIdToQuoteId;

    /**
     * @var CheckoutOwnershipValidator
     */
    private $ownershipValidator;

    /**
     * QuoteMpPayment manager constructor.
     *
     * @param QuoteMpPaymentRepositoryInterface $quoteMpPaymentRepository
     * @param MaskedQuoteIdToQuoteIdInterface $maskedQuoteIdToQuoteId
     * @param CustomerSession $customerSession
     * @param CheckoutOwnershipValidator $ownershipValidator
     *
     */
    public function __construct(
        QuoteMpPaymentRepositoryInterface $quoteMpPaymentRepository,
        MaskedQuoteIdToQuoteIdInterface $maskedQuoteIdToQuoteId,
        CustomerSession $customerSession,
        CheckoutOwnershipValidator $ownershipValidator
    ) {
        $this->quoteMpPaymentRepository = $quoteMpPaymentRepository;
        $this->maskedQuoteIdToQuoteId = $maskedQuoteIdToQuoteId;
        $this->customerSession = $customerSession;
        $this->ownershipValidator = $ownershipValidator;
    }

    /**
     * Quote Mp Payment Information.
     *
     * Guests identify the quote by its masked id, which must resolve to the checkout session quote.
     * Logged-in customers (storefront session or customer token) use the quote id, which must be the
     * checkout session quote or a quote of the customer. An unknown masked id, any other quote and a
     * quote without a payment record are all reported with the same exception, without parameters.
     *
     * @param string $quoteId
     *
     * @throws NoSuchEntityException
     *
     * @return array
     */
    public function getQuoteMpPayment(
        $quoteId
    ) {
        if ($this->ownershipValidator->getLoggedInCustomerId() === null) {
            if (!is_string($quoteId) || $quoteId === '') {
                throw $this->recordNotFound();
            }

            try {
                $quoteId = $this->maskedQuoteIdToQuoteId->execute($quoteId);
            } catch (NoSuchEntityException $e) {
                throw $this->recordNotFound();
            }

            if (!$this->ownershipValidator->isSessionQuote($quoteId)) {
                throw $this->recordNotFound();
            }
        } elseif (!$this->ownershipValidator->canAccessQuote($quoteId)) {
            throw $this->recordNotFound();
        }

        $info = [];
        $quote = $this->quoteMpPaymentRepository->getByQuoteId($quoteId);

        if ($quote === null) {
            throw $this->recordNotFound();
        }

        $info['data'] = [
            'payment_id'                        => $quote->getPaymentId(),
            'three_ds_external_resource_url'    => $quote->getThreeDsExternalResourceUrl(),
            'three_ds_creq'                     => $quote->getThreeDsCreq(),
            'quote_id'                          => $quote->getQuoteId()
        ];

        return $info;
    }

    /**
     * Build the exception used for quotes without an accessible payment record.
     *
     * Same parameterless message as OrderRepositoryInterface::get() for a missing entity (and as the
     * other payment information routes), so the response reveals neither ids nor existence.
     *
     * @return NoSuchEntityException
     */
    private function recordNotFound(): NoSuchEntityException
    {
        return new NoSuchEntityException(
            __("The entity that was requested doesn't exist. Verify the entity and try again.")
        );
    }
}
