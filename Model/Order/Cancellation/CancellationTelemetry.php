<?php

/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Model\Order\Cancellation;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\DuplicateException;
use Magento\Payment\Model\Method\Logger;
use Magento\Sales\Model\Order;
use MercadoPago\AdbPayment\Gateway\Config\Config;
use MercadoPago\AdbPayment\Gateway\Config\ConfigCheckoutCredits;
use MercadoPago\AdbPayment\Gateway\Config\ConfigCheckoutPro;
use MercadoPago\AdbPayment\Helper\OrderApiHeadersBuilder;
use MercadoPago\AdbPayment\Model\Metrics\MetricsClient;
use MercadoPago\AdbPayment\Model\MPApi\PaymentStatusLookup;

/**
 * Metrics for expired order cancellation, with the names and tags used by the WooCommerce plugin.
 *
 * Tags carry no ids, amounts or buyer data. A metric failure never changes a decision.
 */
class CancellationTelemetry
{
    public const EVALUATION = 'mp_order_cancellation_evaluation';
    public const APPLIED = 'mp_order_cancellation_applied';
    public const VERIFICATION = 'mp_order_cancellation_verification';

    public const VALUE_ALLOWED = 'allowed';
    public const VALUE_PRESERVED = 'preserved';
    public const VALUE_CANCELLED = 'cancelled';
    public const VALUE_WRONGFUL_CONFIRMED = 'wrongful_confirmed';
    public const VALUE_APPROVAL_AFTER_CANCELLATION = 'approval_after_cancellation';
    public const VALUE_INCONCLUSIVE = 'inconclusive';

    public const ORIGIN_CRON = 'cron';
    public const ORIGIN_OTHER = 'other';

    /**
     * Payment additional information written when the cron cancels the order.
     */
    public const CANCELLATION_MARKER = 'mp_cancellation';

    /**
     * Table with one row per order whose verification metric was claimed (primary key order_id).
     *
     * Kept out of the payment additional information, which a concurrent refund can save again with an
     * older copy.
     */
    public const VERIFICATION_TABLE = 'mercadopago_cancellation_verification';

    /**
     * Priority of the classification when the notification has several approved payments: the evidence
     * of an approval before the cancellation wins, and a doubt wins over an approval after it.
     */
    public const VERIFICATION_PRIORITY = [
        self::VALUE_WRONGFUL_CONFIRMED,
        self::VALUE_INCONCLUSIVE,
        self::VALUE_APPROVAL_AFTER_CANCELLATION,
    ];

    /**
     * Priority of the reason between inconclusive approvals, so that the list order does not change it: an
     * approval close to the cancellation first, then one without a usable date, then one of another order,
     * and last a cancellation without its time.
     */
    public const INCONCLUSIVE_REASON_PRIORITY = [
        'approval_time_ambiguous',
        'approval_date_missing',
        CancellationDecision::PAYMENT_LINK_MISMATCH,
        'cancellation_time_missing',
    ];

    /**
     * Metric tag for each payment method.
     */
    public const METHODS = [
        ConfigCheckoutPro::METHOD     => 'checkout_pro',
        ConfigCheckoutCredits::METHOD => 'checkout_credits',
    ];

    /**
     * Order statuses accepted as tag values. Any other status is sent as "other".
     */
    public const STATUSES = [
        'pending', 'pending_payment', 'processing', 'complete', 'closed',
        'canceled', 'holded', 'payment_review', 'fraud',
    ];

    /**
     * Decision origins accepted as tag values.
     */
    public const ORIGINS = ['cron', 'webhook', 'other'];

    /**
     * @var MetricsClient
     */
    protected $metricsClient;

    /**
     * @var PaymentStatusLookup
     */
    protected $lookup;

    /**
     * @var OrderApiHeadersBuilder
     */
    protected $headersBuilder;

    /**
     * @var ResourceConnection
     */
    protected $resource;

    /**
     * @var Logger
     */
    protected $logger;

    /**
     * @param MetricsClient                   $metricsClient
     * @param PaymentStatusLookup             $lookup
     * @param OrderApiHeadersBuilder          $headersBuilder
     * @param ResourceConnection              $resource
     * @param Logger                          $logger
     */
    public function __construct(
        MetricsClient $metricsClient,
        PaymentStatusLookup $lookup,
        OrderApiHeadersBuilder $headersBuilder,
        ResourceConnection $resource,
        Logger $logger
    ) {
        $this->metricsClient = $metricsClient;
        $this->lookup = $lookup;
        $this->headersBuilder = $headersBuilder;
        $this->resource = $resource;
        $this->logger = $logger;
    }

    /**
     * Send the evaluation of one order by the cron.
     *
     * @param string               $methodCode
     * @param CancellationDecision $decision
     * @param string               $statusBefore
     * @param string               $statusAfter
     *
     * @return void
     */
    public function sendEvaluation(
        string $methodCode,
        CancellationDecision $decision,
        string $statusBefore,
        string $statusAfter
    ): void {
        $this->send(
            self::EVALUATION,
            $decision->isAllowed() ? self::VALUE_ALLOWED : self::VALUE_PRESERVED,
            $decision->getReason(),
            $this->tags($methodCode, self::ORIGIN_CRON, $statusBefore, $statusAfter)
        );
    }

    /**
     * Send one cancellation saved by the cron.
     *
     * @param string $methodCode
     * @param string $reason
     * @param string $statusBefore
     * @param string $statusAfter
     *
     * @return void
     */
    public function sendApplied(string $methodCode, string $reason, string $statusBefore, string $statusAfter): void
    {
        $this->send(
            self::APPLIED,
            self::VALUE_CANCELLED,
            $reason,
            $this->tags($methodCode, self::ORIGIN_CRON, $statusBefore, $statusAfter)
        );
    }

    /**
     * Marker saved with the cancellation, read later by the verification.
     *
     * The cancellation is a window, not an instant: it starts before Order::cancel() and ends when the order
     * reaches canceled. An approval inside it cannot be ordered against the cancellation and is inconclusive.
     *
     * @param string     $statusBefore
     * @param float      $startedAt   Time before Order::cancel().
     * @param float|null $cancelledAt Time the order reached canceled; null while it has not.
     *
     * @return array
     */
    public function buildCancellationMarker(string $statusBefore, float $startedAt, ?float $cancelledAt = null): array
    {
        return [
            'origin'        => self::ORIGIN_CRON,
            'status_before' => $statusBefore,
            'started_at'    => $startedAt,
            'cancelled_at'  => $cancelledAt ?? $startedAt,
        ];
    }

    /**
     * Verify a cancelled order against the approved payments delivered by a notification.
     *
     * Redeliveries retry pending metrics. Concurrent deliveries may both reach Core Monitor.
     *
     * @param Order $order
     * @param array $notificationData
     *
     * @return void
     */
    public function observeApprovedNotification(Order $order, array $notificationData): void
    {
        try {
            $payment = $order->getPayment();
            $orderId = (int) $order->getEntityId();
            if (!$payment || $orderId <= 0 || $order->getState() !== Order::STATE_CANCELED
                || !isset(self::METHODS[(string) $payment->getMethod()])
            ) {
                return;
            }

            $approvals = $this->findApprovedPayments($notificationData);
            if (empty($approvals)) {
                return;
            }

            $row = $this->getVerification($orderId);
            if ($row && $row['delivered']) {
                return;
            }

            if ($row && $row['event_details'] !== null) {
                $value = $row['verification'];
                $details = json_decode($row['event_details'], true, 512, JSON_THROW_ON_ERROR);
            } else {
                $marker = $payment->getAdditionalInformation(self::CANCELLATION_MARKER);
                $marker = is_array($marker) ? $marker : [];
                if ($row) {
                    // Earlier candidates stored only the classification.
                    $value = $row['verification'];
                    $reason = 'historical_details_unavailable';
                    $gap = 'unknown';
                } else {
                    [$value, $reason, $gap] = $this->classifyAll($order, $notificationData, $approvals, $marker);
                }
                $tags = $this->tags(
                    (string) $payment->getMethod(),
                    (string) ($marker['origin'] ?? self::ORIGIN_OTHER),
                    (string) ($marker['status_before'] ?? self::ORIGIN_OTHER),
                    (string) $order->getStatus()
                );
                $tags['approval_gap_bucket'] = $gap;
                $details = ['reason' => $reason, 'tags' => $tags];
                if (!$row && !$this->claimVerification($orderId, $value, $details)) {
                    return;
                }
            }

            if ($this->metricsClient->sendEvent(self::VERIFICATION, $value, $details['reason'], $details['tags'])) {
                $this->resource->getConnection('sales')->update(
                    $this->resource->getTableName(self::VERIFICATION_TABLE, 'sales'),
                    ['delivered' => 1],
                    ['order_id = ?' => $orderId]
                );
            }
        } catch (\Throwable $exception) {
            $this->logDebug([
                'action' => 'cancellation_verification_skipped',
                'order'  => $order->getIncrementId(),
                'error'  => get_class($exception),
            ]);
        }
    }

    /**
     * Read the first verification and its delivery state.
     *
     * @param int $orderId
     *
     * @return array|false
     */
    protected function getVerification(int $orderId)
    {
        $connection = $this->resource->getConnection('sales');
        $select = $connection->select()
            ->from($this->resource->getTableName(self::VERIFICATION_TABLE, 'sales'), ['verification', 'delivered', 'event_details'])
            ->where('order_id = ?', $orderId);

        return $connection->fetchRow($select);
    }

    /**
     * Claim the verification of the order: the primary key lets only one request insert it.
     *
     * @param int    $orderId
     * @param string $value
     * @param array $details
     *
     * @return bool True only for the request that inserted the row.
     */
    protected function claimVerification(int $orderId, string $value, array $details): bool
    {
        try {
            $this->resource->getConnection('sales')->insert(
                $this->resource->getTableName(self::VERIFICATION_TABLE, 'sales'),
                [
                    'order_id' => $orderId,
                    'verification' => $value,
                    'event_details' => json_encode($details, JSON_THROW_ON_ERROR),
                    'delivered' => 0,
                ]
            );
        } catch (DuplicateException $exception) {
            return false;
        }

        return true;
    }

    /**
     * Classify every approved payment and keep the most relevant result (VERIFICATION_PRIORITY).
     *
     * Between results of the same value, the earliest approval wins, so the list order does not matter.
     *
     * @param Order   $order
     * @param array   $notificationData
     * @param array[] $approvals
     * @param array   $marker
     *
     * @return array{0: string, 1: string, 2: string} Value, reason and approval gap bucket.
     */
    protected function classifyAll(Order $order, array $notificationData, array $approvals, array $marker): array
    {
        $best = null;
        foreach ($approvals as $approved) {
            $current = $this->classify($order, $notificationData, $approved, $marker);
            if ($best === null || $this->outranks($current, $best)) {
                $best = $current;
            }
        }

        return [$best[0], $best[1], $best[2]];
    }

    /**
     * Whether a classification is more relevant than another one.
     *
     * @param array $current
     * @param array $best
     *
     * @return bool
     */
    protected function outranks(array $current, array $best): bool
    {
        $currentRank = array_search($current[0], self::VERIFICATION_PRIORITY, true);
        $bestRank = array_search($best[0], self::VERIFICATION_PRIORITY, true);
        if ($currentRank !== $bestRank) {
            return $currentRank < $bestRank;
        }

        if ($current[0] === self::VALUE_INCONCLUSIVE) {
            $currentReason = $this->reasonRank($current[1]);
            $bestReason = $this->reasonRank($best[1]);
            if ($currentReason !== $bestReason) {
                return $currentReason < $bestReason;
            }
        }

        return $current[3] !== null && ($best[3] === null || $current[3] < $best[3]);
    }

    /**
     * Position of an inconclusive reason in INCONCLUSIVE_REASON_PRIORITY; unknown reasons go last.
     *
     * @param string $reason
     *
     * @return int
     */
    protected function reasonRank(string $reason): int
    {
        $rank = array_search($reason, self::INCONCLUSIVE_REASON_PRIORITY, true);

        return $rank === false ? count(self::INCONCLUSIVE_REASON_PRIORITY) : (int) $rank;
    }

    /**
     * Classify one approval against the time the cron cancelled the order.
     *
     * @param Order $order
     * @param array $notificationData
     * @param array $approved
     * @param array $marker
     *
     * @return array{0: string, 1: string, 2: string, 3: float|null} Value, reason, approval gap bucket and
     *         approval time.
     */
    protected function classify(Order $order, array $notificationData, array $approved, array $marker): array
    {
        $inconclusive = [self::VALUE_INCONCLUSIVE, '', 'unknown', null];
        $cancelledAt = $marker['cancelled_at'] ?? null;
        if (!is_numeric($cancelledAt)) {
            $inconclusive[1] = 'cancellation_time_missing';
            return $inconclusive;
        }

        $approvedAt = $this->parseDate($approved['date_approved'] ?? null);
        if ($approvedAt === null) {
            $details = $this->readPayment($order, (string) ($approved['id'] ?? ''));
            $reference = $details['external_reference'] ?? $notificationData['external_reference'] ?? null;
            if ($details !== null && (string) $reference !== (string) $order->getIncrementId()) {
                $inconclusive[1] = CancellationDecision::PAYMENT_LINK_MISMATCH;
                return $inconclusive;
            }
            $approvedAt = $this->parseDate($details['date_approved'] ?? null);
        }

        if ($approvedAt === null) {
            $inconclusive[1] = 'approval_date_missing';
            return $inconclusive;
        }

        $cancelledAt = (float) $cancelledAt;
        // Markers saved before the window existed only have cancelled_at.
        $startedAt = is_numeric($marker['started_at'] ?? null) ? (float) $marker['started_at'] : $cancelledAt;
        if (floor($approvedAt) >= floor(min($startedAt, $cancelledAt))
            && floor($approvedAt) <= floor(max($startedAt, $cancelledAt))
        ) {
            // Approved while the order was being cancelled, or in the same second as either end of it.
            $inconclusive[1] = 'approval_time_ambiguous';
            $inconclusive[3] = $approvedAt;
            return $inconclusive;
        }

        $gap = $this->gapBucket(abs($approvedAt - $cancelledAt));
        if ($approvedAt < $startedAt) {
            return [self::VALUE_WRONGFUL_CONFIRMED, 'payment_approved_before_cancellation', $gap, $approvedAt];
        }

        return [self::VALUE_APPROVAL_AFTER_CANCELLATION, 'payment_approved_after_cancellation', $gap, $approvedAt];
    }

    /**
     * Approved payments of the notification.
     *
     * @param array $notificationData
     *
     * @return array[]
     */
    protected function findApprovedPayments(array $notificationData): array
    {
        $payments = $notificationData['payments_details'] ?? [];
        if (!is_array($payments)) {
            return [];
        }

        $approved = [];
        foreach ($payments as $payment) {
            if (is_array($payment) && ($payment['status'] ?? null) === PaymentStatusVerifier::APPROVED) {
                $approved[] = $payment;
            }
        }

        return $approved;
    }

    /**
     * Read the approved payment when the notification does not carry its approval date.
     *
     * @param Order  $order
     * @param string $paymentId
     *
     * @return array|null
     */
    protected function readPayment(Order $order, string $paymentId): ?array
    {
        if (!ctype_digit($paymentId)) {
            return null;
        }

        try {
            $isTest = $order->getPayment()->getAdditionalInformation(Config::PAYMENT_IS_TEST);
            $headers = $this->headersBuilder->buildPaymentHeaders(
                (string) $order->getStoreId(),
                $isTest === null ? null : (bool) $isTest
            );

            return $this->lookup->getPayment($paymentId, $headers);
        } catch (\Throwable $exception) {
            return null;
        }
    }

    /**
     * Parse a Mercado Pago date with time zone.
     *
     * @param mixed $value
     *
     * @return float|null
     */
    protected function parseDate($value): ?float
    {
        $pattern = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:?\d{2})$/D';
        if (!is_string($value) || !preg_match($pattern, $value)) {
            return null;
        }

        try {
            $date = new \DateTimeImmutable($value);
        } catch (\Exception $exception) {
            return null;
        }

        return (float) $date->format('U.u');
    }

    /**
     * Bucket of the time between approval and cancellation.
     *
     * @param float $seconds
     *
     * @return string
     */
    protected function gapBucket(float $seconds): string
    {
        if ($seconds <= 60) {
            return 'lte_1m';
        }

        return $seconds <= 300 ? 'gt_1m_lte_5m' : 'gt_5m';
    }

    /**
     * Build the low-cardinality tags.
     *
     * @param string $methodCode
     * @param string $origin
     * @param string $statusBefore
     * @param string $statusAfter
     *
     * @return array
     */
    protected function tags(string $methodCode, string $origin, string $statusBefore, string $statusAfter): array
    {
        return [
            'payment_method'      => self::METHODS[$methodCode] ?? 'other',
            'decision_origin'     => in_array($origin, self::ORIGINS, true) ? $origin : self::ORIGIN_OTHER,
            'order_status_before' => in_array($statusBefore, self::STATUSES, true) ? $statusBefore : 'other',
            'order_status_after'  => in_array($statusAfter, self::STATUSES, true) ? $statusAfter : 'other',
        ];
    }

    /**
     * Send the metric without letting a failure reach the caller.
     *
     * @param string $metric
     * @param string $value
     * @param string $reason
     * @param array  $tags
     *
     * @return void
     */
    protected function send(string $metric, string $value, string $reason, array $tags): void
    {
        try {
            $this->metricsClient->sendEvent($metric, $value, $reason, $tags);
        } catch (\Throwable $exception) {
            $this->logDebug(['action' => 'cancellation_metric_failed', 'metric' => $metric]);
        }
    }

    /**
     * Write to the payment log. Never throws: a log failure does not reach the caller.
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
