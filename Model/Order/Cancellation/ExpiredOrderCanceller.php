<?php

/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Model\Order\Cancellation;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Payment\Model\Method\Logger;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use MercadoPago\AdbPayment\Model\MPApi\PreferenceExpiration;
use MercadoPago\AdbPayment\Observer\OrderCancelAfterObserver;
use Psr\Log\LoggerInterface;

/**
 * Cancels one expired Checkout Pro or Checkout Credits order only after Mercado Pago confirms it.
 *
 * Shared by the two expiration crons. The order and its payment are read before the Mercado Pago
 * lookup and again, under a row lock, after it: if a notification changed the order status or the
 * payment (ids, statuses, transactions) in the meantime, the order is kept for the next run. The
 * order is cancelled only when Magento accepts the cancellation, and the preference is expired in
 * Mercado Pago only after the local cancellation is committed.
 *
 * After the commit the preference is expired first; logs and metrics come after it and are best effort: a
 * failure to write them never prevents the PUT, undoes the cancellation or stops the cron.
 *
 * Failures (CancellationDecision::FAILURE_REASONS and a preference not expired) also go to the system log
 * as a warning, so they leave a trace with the payment debug off. The entry carries only the order id, a
 * fixed reason and the exception class, in 'exception_class': with the key 'exception', Magento's handler
 * sends the record to exception.log.
 */
class ExpiredOrderCanceller
{
    /**
     * Payment additional information with the expiration of the preference.
     */
    public const DATE_OF_EXPIRATION = 'date_of_expiration';

    /**
     * @var PaymentStatusVerifier
     */
    protected $verifier;

    /**
     * @var CancellationTelemetry
     */
    protected $telemetry;

    /**
     * @var ResourceConnection
     */
    protected $resource;

    /**
     * @var OrderFactory
     */
    protected $orderFactory;

    /**
     * @var OrderResource
     */
    protected $orderResource;

    /**
     * @var OrderRepositoryInterface
     */
    protected $orderRepository;

    /**
     * @var PreferenceExpiration
     */
    protected $preferenceExpiration;

    /**
     * @var Logger
     */
    protected $logger;

    /**
     * @var LoggerInterface
     */
    protected $systemLogger;

    /**
     * @param PaymentStatusVerifier    $verifier
     * @param CancellationTelemetry    $telemetry
     * @param ResourceConnection       $resource
     * @param OrderFactory             $orderFactory
     * @param OrderResource            $orderResource
     * @param OrderRepositoryInterface $orderRepository
     * @param PreferenceExpiration     $preferenceExpiration
     * @param Logger                   $logger
     * @param LoggerInterface          $systemLogger
     */
    public function __construct(
        PaymentStatusVerifier $verifier,
        CancellationTelemetry $telemetry,
        ResourceConnection $resource,
        OrderFactory $orderFactory,
        OrderResource $orderResource,
        OrderRepositoryInterface $orderRepository,
        PreferenceExpiration $preferenceExpiration,
        Logger $logger,
        LoggerInterface $systemLogger
    ) {
        $this->verifier = $verifier;
        $this->telemetry = $telemetry;
        $this->resource = $resource;
        $this->orderFactory = $orderFactory;
        $this->orderResource = $orderResource;
        $this->orderRepository = $orderRepository;
        $this->preferenceExpiration = $preferenceExpiration;
        $this->logger = $logger;
        $this->systemLogger = $systemLogger;
    }

    /**
     * Evaluate one expired order and cancel it when Mercado Pago allows.
     *
     * Never throws: an error keeps the order and the cron moves on to the next one.
     *
     * @param Order  $candidate  Order selected by the cron.
     * @param string $methodCode Payment method the cron handles.
     *
     * @return CancellationDecision Decision applied. isAllowed() is true only when the order was cancelled.
     */
    public function process(Order $candidate, string $methodCode): CancellationDecision
    {
        $statusBefore = (string) $candidate->getStatus();
        $statusAfter = $statusBefore;

        try {
            $observed = $this->readSnapshot((int) $candidate->getEntityId(), false);
            $decision = $this->verifier->verify($candidate);
            if (!$decision->isAllowed()) {
                return $this->preserve($candidate, $methodCode, $decision, $statusBefore, $statusAfter);
            }

            $result = $this->cancelIfUnchanged($candidate, $methodCode, $statusBefore, $observed);
            $statusAfter = $result['status'];
            if ($result['reason'] !== null) {
                $kept = new CancellationDecision(false, $result['reason']);
                return $this->preserve($candidate, $methodCode, $kept, $statusBefore, $statusAfter);
            }
        } catch (\Throwable $exception) {
            $this->logDebug([
                'action' => 'expired_order_cancellation_error',
                'order'  => $candidate->getIncrementId(),
                'error'  => get_class($exception),
            ]);
            $failed = new CancellationDecision(false, CancellationDecision::EVALUATION_FAILED);
            return $this->preserve(
                $candidate,
                $methodCode,
                $failed,
                $statusBefore,
                $statusAfter,
                get_class($exception)
            );
        }

        // Right after the commit, before any log or metric: their failure must not prevent the PUT.
        $this->expirePreference($result['order']);
        $this->log($candidate, $methodCode, $decision);
        $this->report(function () use ($methodCode, $decision, $statusBefore, $statusAfter) {
            $this->telemetry->sendEvaluation($methodCode, $decision, $statusBefore, $statusAfter);
        });
        $this->report(function () use ($methodCode, $decision, $statusBefore, $statusAfter) {
            $this->telemetry->sendApplied($methodCode, $decision->getReason(), $statusBefore, $statusAfter);
        });

        return $decision;
    }

    /**
     * Read the order again under a row lock and cancel it if nothing changed.
     *
     * @param Order      $candidate
     * @param string     $methodCode
     * @param string     $statusBefore
     * @param array|null $observed Snapshot read before the Mercado Pago lookup.
     *
     * @return array{reason: string|null, status: string, order: Order|null} reason is null only when the
     *         order was cancelled; status is the order status read under the lock (or after the cancellation).
     */
    protected function cancelIfUnchanged(
        Order $candidate,
        string $methodCode,
        string $statusBefore,
        ?array $observed
    ): array {
        $connection = $this->resource->getConnection('sales');
        $connection->beginTransaction();
        $result = ['reason' => CancellationDecision::ORDER_CHANGED_DURING_EVALUATION, 'status' => $statusBefore];

        try {
            $locked = $this->readSnapshot((int) $candidate->getEntityId(), true, $connection);
            if ($locked !== null) {
                $result['status'] = (string) $locked['status'];
            }

            /** @var Order $order */
            $order = $this->orderFactory->create();
            $this->orderResource->load($order, (int) $candidate->getEntityId());

            if ($locked === null || $locked !== $observed
                || !$this->isStillCancellable($order, $candidate, $methodCode)
            ) {
                $connection->rollBack();
                return $result + ['order' => null];
            }

            if (!$order->canCancel()) {
                $connection->rollBack();
                $result['reason'] = CancellationDecision::ORDER_NOT_CANCELLABLE;
                return $result + ['order' => null];
            }

            $startedAt = microtime(true);
            $order->getPayment()->setAdditionalInformation(
                CancellationTelemetry::CANCELLATION_MARKER,
                $this->telemetry->buildCancellationMarker($statusBefore, $startedAt)
            );
            $order->setData(OrderCancelAfterObserver::DEFER_PREFERENCE_EXPIRATION, true);
            $this->cancel($order);

            if ($order->getState() !== Order::STATE_CANCELED) {
                // Magento refused the transition without an error: nothing is saved.
                $connection->rollBack();
                $result['reason'] = CancellationDecision::ORDER_NOT_CANCELLABLE;
                return $result + ['order' => null];
            }

            // The time the order reached canceled closes the window read by the verification metric.
            $order->getPayment()->setAdditionalInformation(
                CancellationTelemetry::CANCELLATION_MARKER,
                $this->telemetry->buildCancellationMarker($statusBefore, $startedAt, microtime(true))
            );

            $this->orderRepository->save($order);
            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();
            throw $exception;
        }

        return ['reason' => null, 'status' => (string) $order->getStatus(), 'order' => $order];
    }

    /**
     * Order status and payment fields that a notification changes: transactions, payment ids or statuses and
     * the notification data (additional_data). Same fields as the Magento 2.3 module.
     *
     * @param int                   $orderId
     * @param bool                  $lock       Lock the order and payment rows until the end of the transaction.
     * @param AdapterInterface|null $connection
     *
     * @return array|null Null when the order or its payment no longer exists.
     */
    protected function readSnapshot(int $orderId, bool $lock, ?AdapterInterface $connection = null): ?array
    {
        $connection = $connection ?? $this->resource->getConnection('sales');
        $select = $connection->select()
            ->from(['so' => $this->resource->getTableName('sales_order')], ['status'])
            ->join(
                ['sop' => $this->resource->getTableName('sales_order_payment')],
                'sop.parent_id = so.entity_id',
                ['last_trans_id', 'additional_information', 'additional_data']
            )
            ->where('so.entity_id = ?', $orderId)
            ->forUpdate($lock);
        $row = $connection->fetchRow($select);

        return is_array($row) ? $row : null;
    }

    /**
     * Confirm that the order is still new, uses the same method and preference, and is expired.
     *
     * @param Order  $order
     * @param Order  $candidate
     * @param string $methodCode
     *
     * @return bool
     */
    protected function isStillCancellable(Order $order, Order $candidate, string $methodCode): bool
    {
        $payment = $order->getPayment();
        if (!$order->getEntityId() || !$payment
            || $order->getState() !== Order::STATE_NEW
            || (string) $payment->getMethod() !== $methodCode
            || (string) $order->getExtOrderId() !== (string) $candidate->getExtOrderId()
        ) {
            return false;
        }

        return $this->isExpired($payment->getAdditionalInformation(self::DATE_OF_EXPIRATION));
    }

    /**
     * Whether the preference expiration date has passed.
     *
     * @param mixed $dateOfExpiration
     *
     * @return bool
     */
    protected function isExpired($dateOfExpiration): bool
    {
        if (!is_string($dateOfExpiration) || trim($dateOfExpiration) === '') {
            return false;
        }

        try {
            $expiration = new \DateTimeImmutable($dateOfExpiration);
        } catch (\Exception $exception) {
            return false;
        }

        return $expiration->getTimestamp() <= time();
    }

    /**
     * Register the cancellation, as the crons always did.
     *
     * @param Order $order
     *
     * @return void
     */
    protected function cancel(Order $order): void
    {
        $amount = $order->getTotalDue();
        $baseAmount = $order->getBaseTotalDue();
        $payment = $order->getPayment();
        $payment->setPreparedMessage(__('Order Canceled.'));
        $payment->registerVoidNotification($amount);
        $payment->setIsTransactionApproved(false);
        $payment->setIsTransactionDenied(true);
        $payment->setIsTransactionPending(false);
        $payment->setIsInProcess(true);
        $payment->setIsTransactionClosed(true);
        $payment->setShouldCloseParentTransaction(true);
        $payment->setAmountCanceled($amount);
        $payment->setBaseAmountCanceled($baseAmount);
        $order->cancel();
    }

    /**
     * Keep the order and report why.
     *
     * @param Order                $candidate
     * @param string               $methodCode
     * @param CancellationDecision $decision
     * @param string               $statusBefore
     * @param string               $statusAfter    Status read under the lock, or the initial one.
     * @param string|null          $exceptionClass Class of the error that kept the order, when there was one.
     *
     * @return CancellationDecision The preserving decision.
     */
    protected function preserve(
        Order $candidate,
        string $methodCode,
        CancellationDecision $decision,
        string $statusBefore,
        string $statusAfter,
        ?string $exceptionClass = null
    ): CancellationDecision {
        $this->log($candidate, $methodCode, $decision);
        if ($decision->isFailure()) {
            $this->warn(
                'Mercado Pago expired order cancellation: order preserved after a failure',
                $candidate,
                $decision->getReason(),
                $exceptionClass
            );
        }
        $this->report(function () use ($methodCode, $decision, $statusBefore, $statusAfter) {
            $this->telemetry->sendEvaluation($methodCode, $decision, $statusBefore, $statusAfter);
        });

        return $decision;
    }

    /**
     * Expire the preference in Mercado Pago, after the cancellation was committed.
     *
     * With the credential of the environment the preference was created in
     * (PaymentStatusVerifier::getQueryHeaders(): Config::PAYMENT_IS_TEST on the payment, the current
     * credential for orders created before it was saved) and PaymentStatusLookup::DEFAULT_LIMITS. A failure,
     * including no credential for that environment, is only logged: the order stays cancelled and a later
     * approval is reported by the verification metric.
     *
     * @param Order|null $order
     *
     * @return void
     */
    protected function expirePreference(?Order $order): void
    {
        $preferenceId = $order ? (string) $order->getExtOrderId() : '';
        if ($preferenceId === '') {
            return;
        }

        try {
            $this->preferenceExpiration->expire($preferenceId, $this->verifier->getQueryHeaders($order));
        } catch (\Throwable $exception) {
            $this->logDebug([
                'action' => 'expired_order_preference_expiration_failed',
                'order'  => $order->getIncrementId(),
                'error'  => get_class($exception),
            ]);
            $this->warn(
                'Mercado Pago expired order cancellation: preference not expired',
                $order,
                CancellationDecision::PREFERENCE_EXPIRATION_FAILED,
                get_class($exception)
            );
        }
    }

    /**
     * Warning in the system log, written also with the payment debug off.
     *
     * @param string      $message        Fixed message.
     * @param Order       $order
     * @param string      $reason         Fixed reason.
     * @param string|null $exceptionClass
     *
     * @return void
     */
    protected function warn(string $message, Order $order, string $reason, ?string $exceptionClass): void
    {
        $context = ['order_id' => (int) $order->getEntityId(), 'reason' => $reason];
        if ($exceptionClass !== null) {
            $context['exception_class'] = $exceptionClass;
        }

        try {
            $this->systemLogger->warning($message, $context);
        } catch (\Throwable $exception) {
            // A logging failure never changes the decision.
            return;
        }
    }

    /**
     * Log the decision without payment or buyer data.
     *
     * @param Order                $order
     * @param string               $methodCode
     * @param CancellationDecision $decision
     *
     * @return void
     */
    protected function log(Order $order, string $methodCode, CancellationDecision $decision): void
    {
        $this->logDebug([
            'action'   => 'expired_order_cancellation',
            'order'    => $order->getIncrementId(),
            'method'   => $methodCode,
            'decision' => $decision->isAllowed() ? 'cancelled' : 'preserved',
            'reason'   => $decision->getReason(),
        ]);
    }

    /**
     * Write to the payment log. Never throws: a log failure does not change the decision.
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
     * Send a metric. Never throws: a metric failure does not change the decision.
     *
     * @param callable $send
     *
     * @return void
     */
    protected function report(callable $send): void
    {
        try {
            $send();
        } catch (\Throwable $exception) {
            return;
        }
    }
}
