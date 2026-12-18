<?php

/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Cron;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\FlagManager;
use Magento\Payment\Model\Method\Logger;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory;
use MercadoPago\AdbPayment\Gateway\Config\ConfigCheckoutCredits;
use MercadoPago\AdbPayment\Model\Console\Command\Notification\FetchStatus;
use MercadoPago\AdbPayment\Model\Order\Cancellation\ExpiredOrderCanceller;
use Psr\Log\LoggerInterface;

/**
 * CronTab for cancel Checkout Credits.
 *
 * Same flow as Checkout Pro, for the Checkout Credits method, with its own cursor and limits.
 */
class CancelCheckoutCredits extends CancelCheckoutPro
{
    /**
     * @var ConfigCheckoutCredits
     */
    protected $configCheckoutCredits;

    /**
     * Constructor.
     *
     * @param Logger                $logger
     * @param FetchStatus           $fetchStatus
     * @param ConfigCheckoutCredits $configCheckoutCredits
     * @param CollectionFactory     $collectionFactory
     * @param ResourceConnection    $resource
     * @param ExpiredOrderCanceller $canceller
     * @param FlagManager           $flagManager
     * @param LoggerInterface       $systemLogger                 System log, written also with the debug off.
     * @param int|string            $batchSize                    Orders read in each batch.
     * @param int|string            $timeBudgetSeconds            Seconds after which no batch or order starts.
     * @param int|string            $maxConsecutiveLookupFailures Failed lookups in a row that stop the execution.
     */
    public function __construct(
        Logger $logger,
        FetchStatus $fetchStatus,
        ConfigCheckoutCredits $configCheckoutCredits,
        CollectionFactory $collectionFactory,
        ResourceConnection $resource,
        ExpiredOrderCanceller $canceller,
        FlagManager $flagManager,
        LoggerInterface $systemLogger,
        $batchSize = self::BATCH_SIZE,
        $timeBudgetSeconds = self::TIME_BUDGET_SECONDS,
        $maxConsecutiveLookupFailures = self::MAX_CONSECUTIVE_LOOKUP_FAILURES
    ) {
        $this->logger = $logger;
        $this->fetchStatus = $fetchStatus;
        $this->configCheckoutCredits = $configCheckoutCredits;
        $this->collectionFactory = $collectionFactory;
        $this->resource = $resource;
        $this->canceller = $canceller;
        $this->flagManager = $flagManager;
        $this->systemLogger = $systemLogger;
        $this->setLimits($batchSize, $timeBudgetSeconds, $maxConsecutiveLookupFailures);
    }

    /**
     * Payment method handled by this cron.
     *
     * @return string
     */
    protected function getMethodCode(): string
    {
        return ConfigCheckoutCredits::METHOD;
    }

    /**
     * Flag that keeps the last evaluated order and the ceiling of the round between executions.
     *
     * @return string
     */
    protected function getCursorFlagCode(): string
    {
        return 'mercadopago_cancel_checkout_credits_cursor';
    }
}
