<?php
/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Gateway\Response;

use InvalidArgumentException;
use Magento\Payment\Gateway\Data\PaymentDataObjectInterface;
use Magento\Payment\Gateway\Response\HandlerInterface;
use MercadoPago\AdbPayment\Gateway\Config\Config;

/**
 * Gateway response for setting External Id.
 */
class ExtOrdIdHandler implements HandlerInterface
{
    /**
     * Response Pay Ticket block name.
     */
    public const ID = 'id';

    /**
     * @var Config
     */
    private $config;

    /**
     * @param Config $config
     */
    public function __construct(Config $config)
    {
        $this->config = $config;
    }

    /**
     * Handles.
     *
     * @param array $handlingSubject
     * @param array $response
     *
     * @return void
     */
    public function handle(array $handlingSubject, array $response)
    {
        if (!isset($handlingSubject['payment'])
            || !$handlingSubject['payment'] instanceof PaymentDataObjectInterface
        ) {
            throw new InvalidArgumentException('Payment data object should be provided');
        }

        $paymentDO = $handlingSubject['payment'];

        $payment = $paymentDO->getPayment();

        $order = $payment->getOrder();

        if ($payment->getAdditionalInformation(Config::PAYMENT_IS_TEST) === null) {
            $payment->setAdditionalInformation(
                Config::PAYMENT_IS_TEST,
                $this->config->isTestToken((int) $order->getStoreId())
            );
        }

        $order->setExtOrderId($response[self::ID]);
    }
}
