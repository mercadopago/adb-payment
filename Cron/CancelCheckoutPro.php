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
use Magento\Sales\Model\Order;
use Magento\Sales\Model\ResourceModel\Order\Collection;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory;
use MercadoPago\AdbPayment\Gateway\Config\ConfigCheckoutPro;
use MercadoPago\AdbPayment\Model\Console\Command\Notification\FetchStatus;
use MercadoPago\AdbPayment\Model\Order\Cancellation\CancellationDecision;
use MercadoPago\AdbPayment\Model\Order\Cancellation\ExpiredOrderCanceller;
use Psr\Log\LoggerInterface;

/**
 * CronTab for cancel Checkout Pro.
 *
 * Expired orders are cancelled only after Mercado Pago confirms that no payment was approved
 * and none is still open (see ExpiredOrderCanceller).
 *
 * The orders are evaluated in rounds. A round starts from the oldest order and goes up to a ceiling,
 * the highest sales_order.entity_id when the round starts; orders created after it wait for the next
 * round. So a round always ends, even when new orders keep arriving, and an order preserved by a
 * timeout or an open payment is evaluated again in the next round.
 *
 * Each execution drains successive batches after a cursor, kept with the ceiling in the flag table as
 * {"last_id": cursor, "max_id": ceiling} (same format as the Magento 2.3 module), and stops when:
 * - no eligible order is left up to the ceiling (no_more_orders): the round is over, the cursor goes
 *   back to 0 and the next execution starts a new round with a new ceiling;
 * - the time budget is over (time_budget_reached);
 * - Mercado Pago lookups failed for several orders in a row (consecutive_lookup_failures); or
 * - reading a batch failed (query_failed).
 * In the last three cases the cursor stays after the last order evaluated and the next execution
 * continues from there. Same stop reasons and limits as the Magento 2.3 module.
 *
 * The payment Logger writes only with the module debug on. So that failures leave a trace with it off, a
 * failed query or cursor save, and the summary of an execution with orders kept by a failure or stopped by
 * consecutive_lookup_failures or query_failed, also go to the system log as a warning (exception class in
 * 'exception_class', never 'exception', which Magento's handler sends to exception.log).
 */
class CancelCheckoutPro
{
    /**
     * Default number of orders read in each batch.
     */
    public const BATCH_SIZE = 100;

    /**
     * Default time budget of one execution, in seconds. No batch or order is started after it.
     */
    public const TIME_BUDGET_SECONDS = 900;

    /**
     * Default number of orders in a row whose Mercado Pago lookup failed before the execution stops.
     */
    public const MAX_CONSECUTIVE_LOOKUP_FAILURES = 10;

    public const STOP_NO_MORE_ORDERS = 'no_more_orders';
    public const STOP_TIME_BUDGET_REACHED = 'time_budget_reached';
    public const STOP_CONSECUTIVE_LOOKUP_FAILURES = 'consecutive_lookup_failures';
    public const STOP_QUERY_FAILED = 'query_failed';

    /**
     * Flag data key with the last order evaluated in the round.
     */
    public const CURSOR_LAST_ID = 'last_id';

    /**
     * Flag data key with the ceiling of the round: the highest sales_order.entity_id when it started.
     */
    public const CURSOR_MAX_ID = 'max_id';

    /**
     * Stop reasons that also write the summary to the system log.
     */
    public const FAILURE_STOPS = [self::STOP_CONSECUTIVE_LOOKUP_FAILURES, self::STOP_QUERY_FAILED];

    /**
     * Decisions that count as a failed Mercado Pago lookup for the circuit breaker.
     */
    public const LOOKUP_FAILURES = [
        CancellationDecision::PREFERENCE_LOOKUP_FAILED,
        CancellationDecision::PAYMENT_LOOKUP_FAILED,
    ];

    /**
     * @var Logger
     */
    protected $logger;

    /**
     * @var FetchStatus
     */
    protected $fetchStatus;

    /**
     * @var ConfigCheckoutPro
     */
    protected $configCheckoutPro;

    /**
     * @var CollectionFactory
     */
    protected $collectionFactory;

    /**
     * @var ResourceConnection
     */
    protected $resource;

    /**
     * @var ExpiredOrderCanceller
     */
    protected $canceller;

    /**
     * @var FlagManager
     */
    protected $flagManager;

    /**
     * @var LoggerInterface
     */
    protected $systemLogger;

    /**
     * @var int
     */
    protected $batchSize = self::BATCH_SIZE;

    /**
     * @var int
     */
    protected $timeBudgetSeconds = self::TIME_BUDGET_SECONDS;

    /**
     * @var int
     */
    protected $maxConsecutiveLookupFailures = self::MAX_CONSECUTIVE_LOOKUP_FAILURES;

    /**
     * Constructor.
     *
     * @param Logger                $logger
     * @param FetchStatus           $fetchStatus
     * @param ConfigCheckoutPro     $configCheckoutPro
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
        ConfigCheckoutPro $configCheckoutPro,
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
        $this->configCheckoutPro = $configCheckoutPro;
        $this->collectionFactory = $collectionFactory;
        $this->resource = $resource;
        $this->canceller = $canceller;
        $this->flagManager = $flagManager;
        $this->systemLogger = $systemLogger;
        $this->setLimits($batchSize, $timeBudgetSeconds, $maxConsecutiveLookupFailures);
    }

    /**
     * Get sales_order_payment table name.
     *
     * @return string
     */
    public function getSalesOrderPaymentTableName()
    {
        return $this->resource->getTableName('sales_order_payment');
    }

    /**
     * Execute the cron.
     *
     * @return void
     */
    public function execute()
    {
        $methodCode = $this->getMethodCode();
        $startedAt = $this->now();

        try {
            [$cursor, $ceiling] = $this->readCursor();
            if ($ceiling <= 0) {
                $ceiling = $this->loadCeiling();
            }
        } catch (\Throwable $exception) {
            $this->logQueryError($methodCode, $exception);
            return;
        }

        $run = [
            'batches' => 0, 'evaluated' => 0, 'cancelled' => 0, 'failed' => 0, 'failures' => 0, 'last_id' => $cursor,
        ];
        $stopReason = null;

        while ($stopReason === null) {
            if ($this->isTimeBudgetOver($startedAt)) {
                $stopReason = self::STOP_TIME_BUDGET_REACHED;
                break;
            }

            try {
                $orders = $this->loadBatch($methodCode, $run['last_id'], $ceiling);
            } catch (\Throwable $exception) {
                $this->logQueryError($methodCode, $exception);
                $stopReason = self::STOP_QUERY_FAILED;
                break;
            }

            $run['batches']++;
            $stopReason = $this->processBatch($orders, $methodCode, $startedAt, $run);

            if ($stopReason === null && count($orders) < $this->batchSize) {
                $stopReason = self::STOP_NO_MORE_ORDERS;
            }
        }

        $roundOver = $stopReason === self::STOP_NO_MORE_ORDERS;
        $next = $roundOver ? 0 : $run['last_id'];
        $this->saveCursor($next, $roundOver ? null : $ceiling);

        $summary = [
            'method'          => $methodCode,
            'cursor'          => $cursor,
            'max_id'          => $ceiling,
            'batches'         => $run['batches'],
            'evaluated'       => $run['evaluated'],
            'cancelled'       => $run['cancelled'],
            'failed'          => $run['failed'],
            'next'            => $next,
            'stop_reason'     => $stopReason,
            'elapsed_seconds' => (int) round($this->now() - $startedAt),
        ];
        $this->logDebug(['action' => 'expired_order_cancellation_finished'] + $summary);

        if ($run['failed'] > 0 || in_array($stopReason, self::FAILURE_STOPS, true)) {
            // Also with the payment debug off: a general failure must leave a trace.
            $this->warn('Mercado Pago expired order cancellation: orders preserved after a failure', $summary);
        }
    }

    /**
     * Write to the payment log. Never throws: a log failure does not stop the execution or the next order.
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

    /**
     * Warning in the system log, written also with the payment debug off. Never throws.
     *
     * @param string $message Fixed message.
     * @param array  $context Ids, fixed reasons, counters and exception class only.
     *
     * @return void
     */
    protected function warn(string $message, array $context): void
    {
        try {
            $this->systemLogger->warning($message, $context);
        } catch (\Throwable $exception) {
            return;
        }
    }

    /**
     * Evaluate the orders of one batch, in order, updating the run counters.
     *
     * @param Order[] $orders
     * @param string  $methodCode
     * @param float   $startedAt
     * @param array   $run        batches, evaluated, cancelled, failures (lookups failed in a row) and last_id.
     *
     * @return string|null The stop reason, or null when the whole batch was evaluated.
     */
    protected function processBatch(array $orders, string $methodCode, float $startedAt, array &$run): ?string
    {
        foreach ($orders as $order) {
            if ($this->isTimeBudgetOver($startedAt)) {
                return self::STOP_TIME_BUDGET_REACHED;
            }

            $run['evaluated']++;
            $run['last_id'] = max($run['last_id'], (int) $order->getEntityId());
            $decision = $this->processOrder($order, $methodCode);
            $run['cancelled'] += $decision->isAllowed() ? 1 : 0;
            $run['failed'] += $decision->isFailure() ? 1 : 0;
            $failed = in_array($decision->getReason(), self::LOOKUP_FAILURES, true);
            $run['failures'] = $failed ? $run['failures'] + 1 : 0;

            if ($run['failures'] >= $this->maxConsecutiveLookupFailures) {
                return self::STOP_CONSECUTIVE_LOOKUP_FAILURES;
            }
        }

        return null;
    }

    /**
     * Whether the execution used up its time budget. Checked before each batch and each order.
     *
     * @param float $startedAt
     *
     * @return bool
     */
    protected function isTimeBudgetOver(float $startedAt): bool
    {
        return $this->now() - $startedAt >= $this->timeBudgetSeconds;
    }

    /**
     * Read one batch of expired orders after the cursor and up to the ceiling of the round.
     *
     * @param string $methodCode
     * @param int    $cursor
     * @param int    $ceiling
     *
     * @return Order[]
     */
    protected function loadBatch(string $methodCode, int $cursor, int $ceiling): array
    {
        $orders = [];
        foreach ($this->getExpiredOrders($methodCode, $cursor, $ceiling) as $order) {
            $orders[] = $order;
        }

        return $orders;
    }

    /**
     * Current time, in seconds.
     *
     * @return float
     */
    protected function now(): float
    {
        return microtime(true);
    }

    /**
     * Keep the configured limits, falling back to the defaults for invalid values.
     *
     * @param mixed $batchSize
     * @param mixed $timeBudgetSeconds
     * @param mixed $maxConsecutiveLookupFailures
     *
     * @return void
     */
    protected function setLimits($batchSize, $timeBudgetSeconds, $maxConsecutiveLookupFailures): void
    {
        $this->batchSize = $this->positiveInt($batchSize, self::BATCH_SIZE);
        $this->timeBudgetSeconds = $this->positiveInt($timeBudgetSeconds, self::TIME_BUDGET_SECONDS);
        $this->maxConsecutiveLookupFailures = $this->positiveInt(
            $maxConsecutiveLookupFailures,
            self::MAX_CONSECUTIVE_LOOKUP_FAILURES
        );
    }

    /**
     * A positive integer, or the default.
     *
     * @param mixed $value
     * @param int   $default
     *
     * @return int
     */
    private function positiveInt($value, int $default): int
    {
        $value = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $value === false ? $default : $value;
    }

    /**
     * Log a failure reading the orders or the cursor.
     *
     * @param string     $methodCode
     * @param \Throwable $exception
     *
     * @return void
     */
    protected function logQueryError(string $methodCode, \Throwable $exception): void
    {
        $this->logDebug([
            'action' => 'expired_order_cancellation_query_error',
            'method' => $methodCode,
            'error'  => get_class($exception),
        ]);
        $this->warn(
            'Mercado Pago expired order cancellation query failed',
            ['method' => $methodCode, 'exception_class' => get_class($exception)]
        );
    }

    /**
     * Payment method handled by this cron.
     *
     * @return string
     */
    protected function getMethodCode(): string
    {
        return ConfigCheckoutPro::METHOD;
    }

    /**
     * Flag that keeps the last evaluated order and the ceiling of the round between executions.
     *
     * @return string
     */
    protected function getCursorFlagCode(): string
    {
        return 'mercadopago_cancel_checkout_pro_cursor';
    }

    /**
     * Evaluate one order, isolating any error from the rest of the batch.
     *
     * @param Order  $order
     * @param string $methodCode
     *
     * @return CancellationDecision
     */
    protected function processOrder(Order $order, string $methodCode): CancellationDecision
    {
        try {
            return $this->canceller->process($order, $methodCode);
        } catch (\Throwable $exception) {
            $this->logDebug([
                'action' => 'expired_order_cancellation_error',
                'order'  => $order->getIncrementId(),
                'error'  => get_class($exception),
            ]);
            $this->warn('Mercado Pago expired order cancellation: order preserved after a failure', [
                'order_id'        => (int) $order->getEntityId(),
                'reason'          => CancellationDecision::EVALUATION_FAILED,
                'exception_class' => get_class($exception),
            ]);
            return new CancellationDecision(false, CancellationDecision::EVALUATION_FAILED);
        }
    }

    /**
     * Read the cursor and the ceiling of the current round.
     *
     * A number alone (the format before the ceiling) is a cursor without a ceiling: the round goes on from
     * it with a new ceiling. Without a ceiling, or with the cursor already on it, a new round starts.
     *
     * @return int[] Cursor and ceiling; a ceiling of 0 starts a new round.
     */
    protected function readCursor(): array
    {
        $data = $this->flagManager->getFlagData($this->getCursorFlagCode());
        if (!is_array($data)) {
            return [$this->nonNegativeInt($data), 0];
        }

        $cursor = $this->nonNegativeInt($data[self::CURSOR_LAST_ID] ?? 0);
        $ceiling = $this->nonNegativeInt($data[self::CURSOR_MAX_ID] ?? 0);
        if ($ceiling === 0 || $cursor >= $ceiling) {
            return [0, 0];
        }

        return [$cursor, $ceiling];
    }

    /**
     * Highest order id when a round starts: the round does not go past it.
     *
     * @return int
     */
    protected function loadCeiling(): int
    {
        $connection = $this->resource->getConnection('sales');
        $select = $connection->select()
            ->from($this->resource->getTableName('sales_order'), [new \Zend_Db_Expr('MAX(entity_id)')]);

        return $this->nonNegativeInt($connection->fetchOne($select));
    }

    /**
     * A non-negative integer, or 0.
     *
     * @param mixed $value
     *
     * @return int
     */
    private function nonNegativeInt($value): int
    {
        $value = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

        return $value === false ? 0 : $value;
    }

    /**
     * Save where the next execution starts. A null ceiling starts a new round.
     *
     * @param int      $cursor
     * @param int|null $ceiling
     *
     * @return void
     */
    protected function saveCursor(int $cursor, ?int $ceiling): void
    {
        try {
            $this->flagManager->saveFlag(
                $this->getCursorFlagCode(),
                [self::CURSOR_LAST_ID => $cursor, self::CURSOR_MAX_ID => $ceiling]
            );
        } catch (\Throwable $exception) {
            $this->logDebug([
                'action' => 'expired_order_cancellation_cursor_error',
                'error'  => get_class($exception),
            ]);
            $this->warn(
                'Mercado Pago expired order cancellation cursor not saved',
                ['method' => $this->getMethodCode(), 'exception_class' => get_class($exception)]
            );
        }
    }

    /**
     * Orders in state new whose preference expired, after the cursor, up to the ceiling and limited to one batch.
     *
     * @param string $methodCode
     * @param int    $cursor
     * @param int    $ceiling
     *
     * @return Collection
     */
    protected function getExpiredOrders(string $methodCode, int $cursor, int $ceiling)
    {
        $orders = $this->collectionFactory->create()
            ->addFieldToFilter('state', Order::STATE_NEW);

        $orders->getSelect()
            ->join(
                ['sop' => $this->getSalesOrderPaymentTableName()],
                'main_table.entity_id = sop.parent_id',
                ['method', 'additional_information']
            )
            ->where(new \Zend_Db_Expr(
                "sop.method = ?
                AND TIME_TO_SEC(
                    TIMEDIFF(CURRENT_TIMESTAMP(),
                        STR_TO_DATE(
                            REPLACE(
                                SUBSTRING_INDEX(
                                    JSON_UNQUOTE(JSON_EXTRACT(sop.additional_information, '$.date_of_expiration')),
                                    '.',
                                    1
                                ),
                                'T', ' '
                            ),
                            '%Y-%m-%d %H:%i:%s'
                        )
                    )
                ) >= 0"
            ), $methodCode)
            ->where('main_table.entity_id > ?', $cursor)
            ->where('main_table.entity_id <= ?', $ceiling)
            ->order('main_table.entity_id ASC')
            ->limit($this->batchSize);

        return $orders;
    }
}
