<?php
/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Helper;

use MercadoPago\AdbPayment\Gateway\Config\Config;

/**
 * Helper to build headers for payment and Order API queries.
 */
class OrderApiHeadersBuilder
{
    /**
     * Content-Type JSON header literal.
     */
    public const CONTENT_TYPE_JSON = 'Content-Type: application/json';

    /**
     * @var Config
     */
    protected $config;

    /**
     * @param Config $config
     */
    public function __construct(Config $config)
    {
        $this->config = $config;
    }

    /**
     * Build headers for Order API requests.
     *
     * @param string $storeId
     * @param bool|null $isTest
     * @return array
     */
    public function buildHeaders(string $storeId, ?bool $isTest = null): array
    {
        $baseHeaders = $this->buildPaymentHeaders($storeId, $isTest);

        return array_merge(
            $baseHeaders,
            [
                self::CONTENT_TYPE_JSON,
            ]
        );
    }

    /**
     * Build query headers using the payment's creation environment when available.
     *
     * @param string $storeId
     * @param bool|null $isTest
     * @return array
     */
    public function buildPaymentHeaders(string $storeId, ?bool $isTest = null): array
    {
        $token = $this->config->getPaymentQueryClientSecret((int) $storeId, $isTest);
        $headers = $this->config->getClientHeadersNoAuthMpPluginsPhpSdk((int) $storeId);
        $headers[] = 'Authorization: Bearer ' . $token;

        if (strpos((string) $token, 'TEST-') === 0) {
            $headers[] = 'x-test-token: true';
        }

        return $headers;
    }
}
