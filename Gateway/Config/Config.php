<?php
/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Gateway\Config;

use Exception;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Module\ModuleListInterface;
use Magento\Framework\Module\ResourceInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Payment\Gateway\Config\Config as PaymentConfig;
use Magento\Payment\Model\Method\Logger;
use Magento\Store\Model\ScopeInterface;
use MercadoPago\AdbPayment\Gateway\Data\Order\OrderAdapterFactory;
use MercadoPago\PP\Sdk\Sdk;
use MercadoPago\PP\Sdk\HttpClient\HttpClient;
use MercadoPago\PP\Sdk\HttpClient\Requester\CurlRequester;

/**
 * Gateway setting for the payment method.
 */
class Config extends PaymentConfig
{
    /**
     * Method Name.
     */
    public const METHOD = 'mercadopago_adbpayment';

    /**
     * Product Id.
     */
    public const PRODUCT_ID = 'BC32CANTRPP001U8NHO0';

    /**
     * Plataform Id.
     */
    public const PLATAFORM_ID = 'BP1EF6QIC4P001KBGQ10';

    /**
     * Endpoint API.
     */
    public const ENDPOINT_API = 'https://api.mercadopago.com';

    /**
     * Enviroment Production.
     */
    public const ENVIRONMENT_PRODUCTION = 'production';

    /**
     * Enviroment Sandbox.
     */
    public const ENVIRONMENT_SANDBOX = 'sandbox';

    /**
     * Payment creation environment stored in additional information.
     */
    public const PAYMENT_IS_TEST = 'mp_is_test';

    /**
     * Client.
     */
    public const CLIENT = 'AdbPayment';

    /**
     * @var Logger
     */
    protected $logger;

    /**
     * @var ProductMetadataInterface
     */
    protected $productMetadata;

    /**
     * @var ResourceInterface
     */
    protected $resourceModule;

    /**
     * @var ScopeConfigInterface
     */
    protected $scopeConfig;

    /**
     * @var Json
     */
    protected $json;

    /**
     * @var ModuleListInterface
     */
    protected $moduleList;

    /**
     * @param ProductMetadataInterface $productMetadata
     * @param ResourceInterface        $resourceModule
     * @param ScopeConfigInterface     $scopeConfig
     * @param Logger                   $logger
     * @param Json                     $json
     * @param ModuleListInterface      $moduleList
     * @param string                   $methodCode
     */
    public function __construct(
        ProductMetadataInterface $productMetadata,
        ResourceInterface $resourceModule,
        ScopeConfigInterface $scopeConfig,
        Logger $logger,
        Json $json,
        ModuleListInterface $moduleList,
        $methodCode = self::METHOD
    ) {
        parent::__construct($scopeConfig, $methodCode);
        $this->productMetadata = $productMetadata;
        $this->resourceModule = $resourceModule;
        $this->scopeConfig = $scopeConfig;
        $this->logger = $logger;
        $this->json = $json;
        $this->moduleList = $moduleList;
    }

    /**
     * Get SDK instance
     *
     * @param int|null $storeId
     * @param bool|null $isTest
     *
     * @return Sdk
     */
    public function getSdkInstance(?int $storeId = null, ?bool $isTest = null): Sdk
    {
        $oauth = $this->getPaymentQueryClientSecret($storeId, $isTest);
        $integratorId = $this->getMerchantGatewayIntegratorId($storeId) ?? '';

        try {
            $sdk = new Sdk($oauth, self::PLATAFORM_ID, self::PRODUCT_ID, $integratorId);
        } catch (\Throwable $e) {
            // phpcs:ignore Magento2.Exceptions.DirectThrow
            throw new Exception($e->getMessage());
        }
        return $sdk;
    }

    /**
     * Formant Price.
     *
     * @param string|int|float $amount
     * @param int|null         $storeId
     *
     * @return float
     */
    public function formatPrice($amount, ?int $storeId = null): float
    {
        if ($this->getMpSiteId($storeId) === 'MCO') {
            return round((float) $amount, 0);
        }

        if ($this->getMpSiteId($storeId) === 'MLC') {
            return round((float) $amount, 0);
        }

        return round((float) $amount, 2);
    }

    /**
     * Gets the API endpoint URL.
     *
     * @return string
     */
    public function getApiUrl(): string
    {
        return self::ENDPOINT_API;
    }

    /**
     * Gets the Environment Mode.
     *
     * @param int|null $storeId
     * @param string   $scope
     *
     * @return string
     */
    public function getEnvironmentMode(?int $storeId = null, $scope = ScopeInterface::SCOPE_STORES): ?string
    {
        $environment = $this->getAddtionalValue('environment', $storeId, $scope);

        if ($environment === 'sandbox') {
            return self::ENVIRONMENT_SANDBOX;
        }

        return self::ENVIRONMENT_PRODUCTION;
    }

    /**
     * Gets the Merchant Public Key for the current environment.
     *
     * Stored under the legacy `client_id_production` / `client_id_sandbox` config paths,
     * labelled "Public Key" in the admin panel.
     *
     * @param int|null $storeId
     * @param string $scope
     *
     * @return string|null
     */
    public function getMerchantPublicKey(?int $storeId = null, $scope = ScopeInterface::SCOPE_STORES): ?string
    {
        $environment = $this->getEnvironmentMode($storeId, $scope);

        return $this->getAddtionalValue('client_id_' . $environment, $storeId, $scope);
    }

    /**
     * Gets the Merchant Gateway Client Id.
     *
     * @deprecated since 1.16.0 Use Config::getMerchantPublicKey() instead.
     *             The stored value is the Merchant Public Key, not an OAuth client id.
     * @see Config::getMerchantPublicKey()
     *
     * @param int|null $storeId
     * @param string $scope
     *
     * @return string|null
     */
    public function getMerchantGatewayClientId(?int $storeId = null, $scope = ScopeInterface::SCOPE_STORES): ?string
    {
        return $this->getMerchantPublicKey($storeId, $scope);
    }

    /**
     * Gets the Merchant Gateway Client Secret.
     *
     * @param int|null $storeId
     * @param string $scope
     *
     * @return string|null
     */
    public function getMerchantGatewayClientSecret(?int $storeId = null, $scope = ScopeInterface::SCOPE_STORES): ?string
    {
        $environment = $this->getEnvironmentMode($storeId, $scope);

        return $this->getAddtionalValue('client_secret_' . $environment, $storeId, $scope);
    }

    /**
     * Resolve a configured credential matching the payment's creation environment.
     *
     * @param int|null $storeId
     * @param bool|null $isTest
     * @return string|null
     * @throws LocalizedException
     */
    public function getPaymentQueryClientSecret(?int $storeId = null, ?bool $isTest = null): ?string
    {
        $currentToken = $this->getMerchantGatewayClientSecret($storeId);
        if ($isTest === null) {
            return $currentToken;
        }

        $prefix = $isTest ? 'TEST-' : 'APP_USR-';
        $tokens = [
            $currentToken,
            $this->getAddtionalValue('client_secret_production', $storeId),
            $this->getAddtionalValue('client_secret_sandbox', $storeId),
        ];
        foreach ($tokens as $token) {
            if (strpos((string) $token, $prefix) === 0) {
                return $token;
            }
        }

        throw new LocalizedException(__(
            'No Mercado Pago credential matches the payment environment. Check the store credentials.'
        ));
    }

    /**
     * Gets the Merchant Gateway OAuth.
     *
     * @param int|null $storeId
     *
     * @return string|null
     */
    public function getMerchantGatewayOauth(?int $storeId = null): ?string
    {
        $environment = $this->getEnvironmentMode($storeId);

        return $this->getAddtionalValue('access_token_' . $environment, $storeId);
    }

    /**
     * Gets the Merchant Gateway Integrator Id.
     *
     * @param int|null $storeId
     * @param string   $scope
     *
     * @return string|null
     */
    public function getMerchantGatewayIntegratorId($storeId = null, $scope = ScopeInterface::SCOPE_STORES): ?string
    {
        return $this->getAddtionalValue('integrator_id', $storeId, $scope);
    }

    /**
     * Get Client Headers According to Mp Plugins PHP SDK format.
     *
     * @param int|null $storeId
     * @param string   $scope
     *
     * @return array
     */
    public function getClientHeadersMpPluginsPhpSdk($storeId = null, $scope = ScopeInterface::SCOPE_STORES): array
    {
        $oauth = $this->getMerchantGatewayClientSecret($storeId, $scope);

        $headers = $this->getClientHeadersNoAuthMpPluginsPhpSdk($storeId, $scope);

        $headers[] = 'Authorization: Bearer ' . $oauth;

        return $headers;
    }

    /**
     * Get Client Headers According to Mp Plugins PHP SDK format.
     *
     * @param int|null $storeId
     * @param string   $scope
     *
     * @return array
     */
    public function getClientHeadersNoAuthMpPluginsPhpSdk($storeId = null, $scope = ScopeInterface::SCOPE_STORES): array
    {
        $integratorId = $this->getMerchantGatewayIntegratorId($storeId, $scope);

        return [
            'x-product-id: '.self::PRODUCT_ID,
            'x-platform-id: '.self::PLATAFORM_ID,
            'x-integrator-id: '.$integratorId,
        ];
    }

    /**
     * Get Client Configs.
     *
     * @return array
     */
    public function getClientConfigs(): array
    {
        return [
            'maxredirects' => 0,
            'timeout'      => 45,
            'useragent'    => 'Magento 2',
        ];
    }

    /**
     * Get Statement Descriptor.
     *
     * @param int|null $storeId
     *
     * @return string|null
     */
    public function getStatementDescriptor(?int $storeId = null): ?string
    {
        return $this->getAddtionalValue('statement_descriptor', $storeId);
    }

    /**
     * Get Restrict Payment on MP Site Id.
     *
     * @param int|null $storeId
     *
     * @return array|null
     */
    public function getRestrictPaymentOnMpSiteId(?int $storeId = null): ?array
    {
        $restrict = $this->getAddtionalValue('restrict_payment_on_mp_site_id', $storeId);

        return $this->json->unserialize($restrict);
    }

    /**
     * Get Magento Version.
     *
     * @return string
     */
    public function getMagentoVersion(): string
    {
        return $this->productMetadata->getVersion();
    }

    /**
     * Get Module Version.
     *
     * @return string|null
     */
    public function getModuleVersion(): ?string
    {
        $version = $this->resourceModule->getDbVersion('MercadoPago_AdbPayment');

        if ($version === null) {
            $moduleInfo = $this->moduleList->getOne('MercadoPago_AdbPayment');
            $version = $moduleInfo['setup_version'] ?? null;
        }

        return $version;
    }

    /**
     * Is Test Mode.
     *
     * @param int|null $storeId
     *
     * @return bool
     */
    public function isTestMode(?int $storeId = null): bool
    {
        return $this->getEnvironmentMode($storeId) === self::ENVIRONMENT_SANDBOX;
    }

    /**
     * Determine the real environment of the credential used for API requests.
     *
     * @param int|null $storeId
     * @return bool
     */
    public function isTestToken(?int $storeId = null): bool
    {
        return strpos((string) $this->getMerchantGatewayClientSecret($storeId), 'TEST-') === 0;
    }

    /**
     * Get Mp Site Id.
     *
     * @param int|null $storeId
     *
     * @return string|null
     */
    public function getMpSiteId(?int $storeId = null): ?string
    {
        return $this->getAddtionalValue('site_id', $storeId);
    }

    /**
     * Get Mercado Pago Sponsor Id.
     *
     * @param string $siteId
     *
     * @return string|null
     */
    public function getMpSponsorId(string $siteId): ?string
    {
        $sponsorIds = [
            'MCO' => '222570694',
            'MLA' => '222568987',
            'MLB' => '222567845',
            'MLC' => '222570571',
            'MLM' => '222568246',
            'MLU' => '247030424',
            'MPE' => '222568315',
            'MLV' => '222569730',
        ];

        if (!isset($sponsorIds[$siteId])) {
            return null;
        }

        return $sponsorIds[$siteId];
    }

    /**
     * Get Mercado Pago Web Site by Site Id.
     *
     * @param string|null $siteId
     *
     * @return string
     */
    public function getMpWebSiteBySiteId(?string $siteId = null): string
    {
        $webSite = [
            'MCO' => 'https://www.mercadopago.com.co/',
            'MLA' => 'https://www.mercadopago.com.ar/',
            'MLB' => 'https://www.mercadopago.com.br/',
            'MLC' => 'https://www.mercadopago.cl/',
            'MLM' => 'https://www.mercadopago.com.mx/',
            'MLU' => 'https://www.mercadopago.com.uy/',
            'MPE' => 'https://www.mercadopago.com.pe/',
        ];

        if (!isset($siteId)) {
            return 'https://www.mercadopago.com/';
        }

        return $webSite[$siteId];
    }

    /**
     * Get Mp Category.
     *
     * @param int|null $storeId
     *
     * @return string|null
     */
    public function getMpCategory(?int $storeId = null): ?string
    {
        return $this->getAddtionalValue('category', $storeId);
    }

    /**
     * Get Rewrite notification url.
     *
     * @param int|null $storeId
     *
     * @return string|null
     */
    public function getRewriteNotificationUrl(?int $storeId = null): ?string
    {
        $environment = $this->getEnvironmentMode($storeId);

        if ($environment === 'sandbox') {
            return $this->getAddtionalValue('sandbox_rewrite_notification_url', $storeId);
        }

        return null;
    }

    /**
     * Is Apply Refund.
     *
     * @param int|null $storeId
     *
     * @return bool
     */
    public function isApplyRefund(?int $storeId = null): ?bool
    {
        return $this->getAddtionalValue('receive_refund', $storeId);
    }

    /**
     * Value For Field Address.
     *
     * @param OrderAdapterFactory $adress
     * @param string              $field
     *
     * @return string|null
     */
    public function getValueForAddress($adress, $field): ?string
    {
        $value = (int) $this->getAddtionalValue($field);

        switch ($value) {
            case 0:
                return $adress->getStreetLine1();
            case 1:
                return $adress->getStreetLine2();
            case 2:
                return $adress->getStreetLine3() ?: '';
            case 3:
                return $adress->getStreetLine4() ?: '';
            default:
                return '';
        }
    }

    /**
     * Gets the AddtionalValues.
     *
     * @param string   $field
     * @param int|null $storeId
     * @param string   $scope
     *
     * @return string|null
     */
    public function getAddtionalValue($field, $storeId = null, $scope = ScopeInterface::SCOPE_STORES): ?string
    {
        $pathPattern = 'payment/%s/%s';

        return $this->scopeConfig->getValue(
            sprintf($pathPattern, self::METHOD, $field),
            $scope,
            $storeId
        );
    }

    /**
     * Get Mp Payment Methods.
     *
     * @param int|null $storeId
     *
     * @return array
     */
    public function getMpPaymentMethods(?int $storeId = null): array
    {
        $requester = new CurlRequester();
        $baseUrl = $this->getApiUrl();
        $client  = new HttpClient($baseUrl, $requester);

        $urisScope = $this->getEnvironmentMode($storeId) === self::ENVIRONMENT_SANDBOX ? 'beta' : 'prod';
        $uri = '/ppcore/' . $urisScope . '/payment-methods/v1/payment-methods';
        $clientHeaders = $this->getClientHeadersNoAuthMpPluginsPhpSdk($storeId);
        $clientHeaders[] = 'Authorization: ' . $this->getMerchantPublicKey($storeId);

        try {
            $result = $client->get($uri, $clientHeaders);
            $response = $result->getData();

            if ($result->getStatus() > 299) {
                $this->logger->debug(
                    [
                        'url'       => $baseUrl . $uri,
                        'status'    => $result->getStatus(),
                        'response'  => $response
                    ]
                );
            }
            return [
                'success'    => !isset($response['message']),
                'response'   => $response,
            ];
        } catch (\Exception $e) {
            $this->logger->debug(
                [
                    'url'       => $baseUrl . $uri,
                    'error'     => $e->getMessage(),
                ]
            );
            return ['success' => false, 'error' =>  $e->getMessage()];
        }
    }
}
