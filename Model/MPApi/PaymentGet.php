<?php

/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Model\MPApi;

use Magento\Framework\Serialize\Serializer\Json;
use Magento\Payment\Model\Method\Logger;
use MercadoPago\AdbPayment\Gateway\Config\Config;
use MercadoPago\AdbPayment\Helper\OrderApiHeadersBuilder;
use MercadoPago\PP\Sdk\HttpClient\HttpClient;
use MercadoPago\PP\Sdk\HttpClient\Requester\CurlRequester;

class PaymentGet {

    /**
     * @var Config
     */
    protected $config;

    /**
     * @var Json
     */
    protected $json;

    /**
     * @var Logger
     */
    protected $logger;

    /**
     * @var OrderApiHeadersBuilder
     */
    protected $headersBuilder;

    /**
     * @param Config $config
     * @param Json $json
     * @param Logger $logger
     * @param OrderApiHeadersBuilder $headersBuilder
     */
    public function __construct(
        Config $config,
        Json $json,
        Logger $logger,
        OrderApiHeadersBuilder $headersBuilder
    ) {
        $this->config = $config;
        $this->json = $json;
        $this->logger = $logger;
        $this->headersBuilder = $headersBuilder;
    }

    /**
     * Get a payment from the Mercado Pago Payments API.
     *
     * @param string    $paymentId Numeric Mercado Pago payment id
     * @param string    $storeId
     * @param bool|null $isTest
     *
     * @throws \InvalidArgumentException When the payment id is not numeric
     *
     * @return mixed
     */
    public function get(string $paymentId, string $storeId, ?bool $isTest = null)
    {
        if (!ctype_digit($paymentId)) {
            throw new \InvalidArgumentException('Invalid Mercado Pago payment id.');
        }

        $requester = new CurlRequester();
        $baseUrl = $this->config->getApiUrl();
        $client  = new HttpClient($baseUrl, $requester);

        $uri = '/v1/payments/'.$paymentId;
        $clientHeaders = $this->headersBuilder->buildPaymentHeaders($storeId, $isTest);

        $responseBody = null;
        try {
            $result = $client->get($uri, $clientHeaders);
            $responseBody = $result->getData();
        } catch (\Throwable $e) {
            // phpcs:ignore Magento2.Exceptions.DirectThrow
            $this->logger->debug(['Error in request to mp payments' => $e->getMessage()]);
            throw new \Exception("Invalid request to mp payments: " . $responseBody);
        }

        $this->logger->debug([
            'url'      => $baseUrl.$uri,
            'method'   => 'GET',
            'response' => $this->json->serialize($responseBody)
        ]);

        return $responseBody;
    }
}
