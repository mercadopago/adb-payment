<?php

/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Model\Api;

use Magento\Authorization\Model\UserContextInterface;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Sales\Api\Data\OrderInterface;

/**
 * Checks whether the current storefront session may read data of a quote or an order.
 *
 * Used by the anonymous Web API routes of the module, which are called from the checkout with the
 * storefront session cookie. Access is granted when the entity belongs to the current checkout
 * session, or when it belongs to the logged-in customer: the storefront session customer, or the
 * customer authenticated by a customer token. Admin and integration tokens are not customers.
 */
class CheckoutOwnershipValidator
{
    /**
     * @var CheckoutSession
     */
    private $checkoutSession;

    /**
     * @var CustomerSession
     */
    private $customerSession;

    /**
     * @var CartRepositoryInterface
     */
    private $cartRepository;

    /**
     * @var UserContextInterface
     */
    private $userContext;

    /**
     * @param CheckoutSession           $checkoutSession
     * @param CustomerSession           $customerSession
     * @param CartRepositoryInterface   $cartRepository
     * @param UserContextInterface $userContext
     */
    public function __construct(
        CheckoutSession $checkoutSession,
        CustomerSession $customerSession,
        CartRepositoryInterface $cartRepository,
        UserContextInterface $userContext
    ) {
        $this->checkoutSession = $checkoutSession;
        $this->customerSession = $customerSession;
        $this->cartRepository = $cartRepository;
        $this->userContext = $userContext;
    }

    /**
     * Whether the quote is the checkout session quote.
     *
     * @param mixed $quoteId
     * @return bool
     */
    public function isSessionQuote($quoteId): bool
    {
        $quoteId = $this->normalizeId($quoteId);
        $sessionQuoteId = $this->normalizeId($this->checkoutSession->getQuoteId());

        return $quoteId !== null && $sessionQuoteId !== null && $quoteId === $sessionQuoteId;
    }

    /**
     * Whether the quote is the checkout session quote or belongs to the logged-in customer.
     *
     * @param mixed $quoteId
     * @return bool
     */
    public function canAccessQuote($quoteId): bool
    {
        $quoteId = $this->normalizeId($quoteId);

        if ($quoteId === null) {
            return false;
        }

        if ($this->isSessionQuote($quoteId)) {
            return true;
        }

        $customerId = $this->getLoggedInCustomerId();

        if ($customerId === null) {
            return false;
        }

        try {
            $quote = $this->cartRepository->get($quoteId);
        } catch (NoSuchEntityException $e) {
            return false;
        }

        return $this->normalizeId($quote->getCustomerId()) === $customerId;
    }

    /**
     * Whether the order is the last order placed in this checkout session or belongs to the logged-in customer.
     *
     * @param OrderInterface $order
     * @return bool
     */
    public function canAccessOrder(OrderInterface $order): bool
    {
        $orderId = $this->normalizeId($order->getEntityId());

        if ($orderId === null) {
            return false;
        }

        if ($this->isSessionLastOrder($orderId)) {
            return true;
        }

        $customerId = $this->getLoggedInCustomerId();

        return $customerId !== null && $this->normalizeId($order->getCustomerId()) === $customerId;
    }

    /**
     * Whether the order id is the last order placed in this checkout session.
     *
     * @param mixed $orderId
     * @return bool
     */
    public function isSessionLastOrder($orderId): bool
    {
        $orderId = $this->normalizeId($orderId);
        $lastOrderId = $this->normalizeId($this->checkoutSession->getLastOrderId());

        return $orderId !== null && $lastOrderId !== null && $orderId === $lastOrderId;
    }

    /**
     * Get the logged-in customer id, or null for guests.
     *
     * The storefront session customer comes first; otherwise the customer authenticated by the
     * request (customer token). Other user types (admin, integration) are never returned.
     *
     * @return int|null
     */
    public function getLoggedInCustomerId(): ?int
    {
        if ($this->customerSession->isLoggedIn()) {
            return $this->normalizeId($this->customerSession->getCustomerId());
        }

        if ((int) $this->userContext->getUserType() !== UserContextInterface::USER_TYPE_CUSTOMER) {
            return null;
        }

        return $this->normalizeId($this->userContext->getUserId());
    }

    /**
     * Normalize an entity id, returning null for anything that is not a positive integer.
     *
     * @param mixed $id
     * @return int|null
     */
    public function normalizeId($id): ?int
    {
        if (is_int($id)) {
            return $id > 0 ? $id : null;
        }

        if (is_string($id) && ctype_digit($id)) {
            $id = (int) $id;

            return $id > 0 ? $id : null;
        }

        return null;
    }
}
