<?php

/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Model\Api;

use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Api\OrderRepositoryInterface;
use MercadoPago\AdbPayment\Api\PayInfoManagementInterface;

/**
 * Model for payment details.
 */
class PayInfoManagement implements PayInfoManagementInterface
{
    /**
     * @var OrderRepositoryInterface
     */
    protected $orderRepository;

    /**
     * @var CheckoutOwnershipValidator
     */
    protected $ownershipValidator;

    /**
     * PayInfoManagement constructor.
     *
     * @param OrderRepositoryInterface        $orderRepository
     * @param CheckoutOwnershipValidator $ownershipValidator
     */
    public function __construct(
        OrderRepositoryInterface $orderRepository,
        CheckoutOwnershipValidator $ownershipValidator
    ) {
        $this->orderRepository = $orderRepository;
        $this->ownershipValidator = $ownershipValidator;
    }

    /**
     * Payment Information.
     *
     * Only the order placed in the current checkout session, or an order of the logged-in customer,
     * can be read. Any other order is reported exactly like a missing one.
     *
     * @param int $orderId
     *
     * @throws NoSuchEntityException
     *
     * @return array
     */
    public function paymentInformation(
        $orderId
    ) {
        $info = [];

        if ($this->ownershipValidator->normalizeId($orderId) === null) {
            throw $this->orderNotFound();
        }

        // Guests can only read the order placed in their own checkout session: skip the lookup otherwise.
        if (!$this->ownershipValidator->isSessionLastOrder($orderId)
            && $this->ownershipValidator->getLoggedInCustomerId() === null
        ) {
            throw $this->orderNotFound();
        }

        // The core authorization plugin of webapi_rest raises its own NoSuchEntityException, which
        // includes the id only for orders that exist; answer every case with the same exception.
        try {
            $order = $this->orderRepository->get($orderId);
        } catch (NoSuchEntityException $e) {
            throw $this->orderNotFound();
        }

        if (!$this->ownershipValidator->canAccessOrder($order)) {
            throw $this->orderNotFound();
        }

        $payment = $order->getPayment();

        if ($payment->getMethod() === 'mercadopago_adbpayment_checkout_pro' || $payment->getMethod() === 'mercadopago_adbpayment_checkout_credits') {
            $info['data'] = [
                'id'            => $order->getPayment()->getAdditionalInformation('id'),
                'init_point'    => $order->getPayment()->getAdditionalInformation('init_point'),
            ];
        }

        return $info;
    }

    /**
     * Build the exception used for orders that are missing or not accessible.
     *
     * Same message as OrderRepositoryInterface::get() for a missing order, so the response does not
     * reveal whether an order exists.
     *
     * @return NoSuchEntityException
     */
    private function orderNotFound(): NoSuchEntityException
    {
        return new NoSuchEntityException(
            __("The entity that was requested doesn't exist. Verify the entity and try again.")
        );
    }
}
