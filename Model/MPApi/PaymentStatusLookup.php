<?php

/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Model\MPApi;

use Magento\Framework\HTTP\ClientFactory;
use Magento\Framework\HTTP\ClientInterface;
use MercadoPago\AdbPayment\Gateway\Config\Config;

/**
 * Mercado Pago requests of the expiration crons: the read-only lookups made before an expired order is
 * cancelled, and the PUT that expires a preference (PreferenceExpiration).
 *
 * The only place that builds their HTTP client: a new client from the framework ClientFactory
 * (HTTP\Client\Curl) per request, with a total limit and a connection limit, never following redirects.
 * The module's default client, the SDK HttpClient with CurlRequester, sets no time limit and cannot take a
 * connection limit, so these calls use Curl (documented exception, see AGENTS.md). Responses are returned
 * to the caller and are never logged here: they carry payment and buyer data.
 */
class PaymentStatusLookup
{
    /**
     * Maximum time, in seconds, for one request.
     */
    public const REQUEST_TIMEOUT = 10;

    /**
     * Maximum time, in seconds, to open the connection.
     */
    public const CONNECT_TIMEOUT = 5;

    /**
     * Limits of the lookups and of the cron's preference expiration, in seconds.
     */
    public const DEFAULT_LIMITS = ['timeout' => self::REQUEST_TIMEOUT, 'connect_timeout' => self::CONNECT_TIMEOUT];

    /**
     * Merchant order search by preference.
     */
    public const MERCHANT_ORDERS_SEARCH_PATH = '/merchant_orders/search?preference_id=';

    /**
     * Payment read.
     */
    public const PAYMENTS_PATH = '/v1/payments/';

    /**
     * @var ClientFactory
     */
    protected $httpClientFactory;

    /**
     * @var Config
     */
    protected $config;

    /**
     * @param ClientFactory $httpClientFactory
     * @param Config        $config
     */
    public function __construct(ClientFactory $httpClientFactory, Config $config)
    {
        $this->httpClientFactory = $httpClientFactory;
        $this->config = $config;
    }

    /**
     * Search the merchant orders of a preference.
     *
     * @param string   $preferenceId
     * @param string[] $headers Headers in the "Name: value" format.
     *
     * @throws \RuntimeException         When the request fails or does not return HTTP 200.
     * @throws \UnexpectedValueException When the body is not a JSON object, or `elements` or the `payments`
     *                                   of a merchant order is not a JSON list.
     *
     * @return array
     */
    public function searchMerchantOrders(string $preferenceId, array $headers): array
    {
        $body = $this->get(self::MERCHANT_ORDERS_SEARCH_PATH . rawurlencode($preferenceId), $headers);
        $this->assertLists($body);

        return $this->decode($body);
    }

    /**
     * Read the current preference with the same credential used for the merchant order search.
     *
     * @param string $preferenceId
     * @param string[] $headers
     * @return array
     */
    public function getPreference(string $preferenceId, array $headers): array
    {
        $path = PreferenceExpiration::PREFERENCES_PATH . rawurlencode($preferenceId);

        return $this->decode($this->get($path, $headers));
    }

    /**
     * Read one payment.
     *
     * @param string   $paymentId Numeric payment id.
     * @param string[] $headers   Headers in the "Name: value" format.
     *
     * @throws \InvalidArgumentException When the payment id is not numeric.
     * @throws \RuntimeException         When the request fails or does not return HTTP 200.
     * @throws \UnexpectedValueException When the body is not a JSON object.
     *
     * @return array
     */
    public function getPayment(string $paymentId, array $headers): array
    {
        if (!ctype_digit($paymentId)) {
            throw new \InvalidArgumentException('Invalid Mercado Pago payment id.');
        }

        return $this->decode($this->get(self::PAYMENTS_PATH . $paymentId, $headers));
    }

    /**
     * Send a PUT request with a JSON body.
     *
     * @param string     $path    Path after the API base URL.
     * @param string     $body    JSON body.
     * @param string[]   $headers Headers in the "Name: value" format.
     * @param array|null $limits  'timeout' and 'connect_timeout' in seconds (0: no limit of its own, the
     *                            cURL default); null uses DEFAULT_LIMITS.
     *
     * @throws \RuntimeException When the request fails or does not return HTTP 2xx.
     *
     * @return void
     */
    public function put(string $path, string $body, array $headers, ?array $limits = null): void
    {
        $client = $this->createClient($headers, $limits);
        $client->setOption(CURLOPT_CUSTOMREQUEST, 'PUT');

        try {
            // Curl sends the body with post(); CURLOPT_CUSTOMREQUEST turns the request into a PUT.
            $client->post($this->config->getApiUrl() . $path, $body);
        } catch (\Throwable $exception) {
            // phpcs:ignore Magento2.Exceptions.DirectThrow
            throw new \RuntimeException('Mercado Pago request failed.', 0, $exception);
        }

        $status = (int) $client->getStatus();
        if ($status < 200 || $status >= 300) {
            // phpcs:ignore Magento2.Exceptions.DirectThrow
            throw new \RuntimeException('Mercado Pago returned HTTP ' . $status . '.');
        }
    }

    /**
     * Build the HTTP client of one request: the only place where its limits are applied.
     *
     * @param string[]   $headers Headers in the "Name: value" format.
     * @param array|null $limits  See put().
     *
     * @return ClientInterface
     */
    protected function createClient(array $headers, ?array $limits = null): ClientInterface
    {
        $limits = $limits ?? self::DEFAULT_LIMITS;

        /** @var ClientInterface $client */
        $client = $this->httpClientFactory->create();
        $client->setTimeout((int) ($limits['timeout'] ?? self::REQUEST_TIMEOUT));
        $client->setOption(CURLOPT_CONNECTTIMEOUT, (int) ($limits['connect_timeout'] ?? self::CONNECT_TIMEOUT));
        $client->setOption(CURLOPT_FOLLOWLOCATION, false);
        $client->setHeaders($this->toHeaderMap($headers));

        return $client;
    }

    /**
     * Run a GET request with a time limit.
     *
     * @param string   $path
     * @param string[] $headers
     *
     * @return string Body of the HTTP 200 response.
     */
    protected function get(string $path, array $headers): string
    {
        $client = $this->createClient($headers);

        try {
            $client->get($this->config->getApiUrl() . $path);
        } catch (\Throwable $exception) {
            // phpcs:ignore Magento2.Exceptions.DirectThrow
            throw new \RuntimeException('Mercado Pago request failed.', 0, $exception);
        }

        if ((int) $client->getStatus() !== 200) {
            // phpcs:ignore Magento2.Exceptions.DirectThrow
            throw new \RuntimeException('Mercado Pago returned HTTP ' . (int) $client->getStatus() . '.');
        }

        return (string) $client->getBody();
    }

    /**
     * Decode a JSON object.
     *
     * @param string $body
     *
     * @return array
     */
    protected function decode(string $body): array
    {
        $data = json_decode($body, true);
        if (!is_array($data)) {
            // phpcs:ignore Magento2.Exceptions.DirectThrow
            throw new \UnexpectedValueException('Mercado Pago returned an invalid body.');
        }

        return $data;
    }

    /**
     * Require `elements` and the `payments` of each merchant order to be JSON lists when present.
     *
     * Decoded to arrays, `{}` and `[]` look the same; read as objects, only a list is a PHP array.
     * `elements: null` stays accepted (the search returns it with `total: 0`).
     *
     * @param string $body
     *
     * @return void
     */
    protected function assertLists(string $body): void
    {
        $data = json_decode($body);
        if (!is_object($data)) {
            return;
        }

        $elements = $data->elements ?? null;
        if ($elements !== null && !is_array($elements)) {
            // phpcs:ignore Magento2.Exceptions.DirectThrow
            throw new \UnexpectedValueException('Mercado Pago returned merchant orders that are not a list.');
        }

        foreach ($elements ?? [] as $merchantOrder) {
            if (is_object($merchantOrder) && property_exists($merchantOrder, 'payments')
                && !is_array($merchantOrder->payments)
            ) {
                // phpcs:ignore Magento2.Exceptions.DirectThrow
                throw new \UnexpectedValueException('Mercado Pago returned payments that are not a list.');
            }
        }
    }

    /**
     * Convert "Name: value" headers to the map used by the Magento client.
     *
     * @param string[] $headers
     *
     * @return array
     */
    protected function toHeaderMap(array $headers): array
    {
        $map = [];
        foreach ($headers as $header) {
            $parts = explode(':', (string) $header, 2);
            if (count($parts) === 2) {
                $map[trim($parts[0])] = trim($parts[1]);
            }
        }

        return $map;
    }
}
