<?php
/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Model\Console\Command\Adminstrative;

use Exception;
use Magento\Config\Model\ResourceModel\Config;
use Magento\Framework\App\State;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Payment\Model\Method\Logger;
use Magento\Store\Model\StoreManagerInterface;
use MercadoPago\AdbPayment\Gateway\Config\Config as MercadoPagoConfig;
use MercadoPago\AdbPayment\Model\Console\Command\AbstractModel;
use MercadoPago\AdbPayment\Model\MPApi\PreferenceExpiration;

/**
 * Model Command Line for payment expiration in Mercado Pago.
 *
 * Used by the order_cancel_after observer (cancellations outside the expiration crons) and by the CLI
 * command. The request is made by PreferenceExpiration, the only implementation of the PUT, with the store's
 * current credential and the checkout time limit (Config::getClientConfigs(), 45 s), as in the Magento 2.3
 * module. The request is otherwise the one the SDK client sent.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
class PaymentExpiration extends AbstractModel
{

    /**
     * @var State
     */
    protected $state;

    /**
     * @var MercadoPagoConfig
     */
    protected $mercadopagoConfig;

    /**
     * @var Config
     */
    protected $config;

    /**
     * @var StoreManagerInterface
     */
    protected $storeManager;

    /**
     * @var Json
     */
    protected $json;

    /**
     * @var DateTime
     */
    protected $date;

    /**
     * @var PreferenceExpiration
     */
    protected $preferenceExpiration;

    /**
     * @param Logger               $logger
     * @param State                $state
     * @param MercadoPagoConfig    $mercadopagoConfig
     * @param Json                 $json
     * @param DateTime             $date
     * @param PreferenceExpiration $preferenceExpiration
     */
    public function __construct(
        Logger $logger,
        State $state,
        MercadoPagoConfig $mercadopagoConfig,
        Json $json,
        DateTime $date,
        PreferenceExpiration $preferenceExpiration
    ) {
        parent::__construct(
            $logger
        );
        $this->state = $state;
        $this->mercadopagoConfig = $mercadopagoConfig;
        $this->json = $json;
        $this->date = $date;
        $this->preferenceExpiration = $preferenceExpiration;
    }

    /**
     * Command Fetch.
     *
     * @param string   $paymentId
     * @param int|null $storeId
     *
     * @return void
     */
    public function expire($paymentId, $storeId = 0)
    {
        $this->writeln('Init Expire Payment');
        $expire = $this->setExpiration($paymentId, $storeId);

        if ($expire === true) {
            $this->writeln('The payment has expired');
        }

        if ($expire === false) {
            $this->writeln('The payment has not expired');
        }

        $this->writeln(__('Finished'));
    }

    /**
     * Limits of the request: the total timeout of Config::getClientConfigs() (45 s) and no connection limit of
     * its own (cURL default), as the Magento 2.3 module, whose checkout client takes no connection limit.
     *
     * @return array See PaymentStatusLookup::put().
     */
    public function getLimits(): array
    {
        $configs = $this->mercadopagoConfig->getClientConfigs();

        return ['timeout' => (int) ($configs['timeout'] ?? 0), 'connect_timeout' => 0];
    }

    /**
     * Expire the preference with the store's current credential.
     *
     * @param string   $paymentId Preference id.
     * @param int|null $storeId
     *
     * @return bool False when the request fails or Mercado Pago does not accept it (HTTP other than 2xx).
     */
    public function setExpiration($paymentId, $storeId): bool
    {
        $url = $this->mercadopagoConfig->getApiUrl() . PreferenceExpiration::PREFERENCES_PATH . $paymentId;

        try {
            $this->preferenceExpiration->expire(
                (string) $paymentId,
                $this->mercadopagoConfig->getClientHeadersMpPluginsPhpSdk($storeId),
                $this->getLimits()
            );
        } catch (Exception $exc) {
            $this->logDebug(['url' => $url, 'error' => get_class($exc) . ': ' . $exc->getMessage()]);

            return false;
        }

        // Outside the try: a log failure must not turn a PUT already sent into a failure.
        $this->logDebug(['url' => $url, 'result' => 'expired']);

        return true;
    }

    /**
     * Write to the payment log. Never throws: a log failure neither turns a sent PUT into a failure nor hides
     * the real error of a failed one.
     *
     * @param array $data
     *
     * @return void
     */
    protected function logDebug(array $data): void
    {
        try {
            $this->logger->debug($data);
        } catch (\Throwable $exception) {
            return;
        }
    }
}
