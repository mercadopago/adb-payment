<?php
/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Observer;

use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Api\TransactionRepositoryInterface;
use Magento\Sales\Model\Order\Payment\Transaction;
use MercadoPago\AdbPayment\Model\Console\Command\Adminstrative\PaymentExpiration;

/**
 * Observer Class from Order Cancel.
 */
class OrderCancelAfterObserver implements ObserverInterface
{
    /**
     * Order data set by the caller that expires the preference itself, after its own commit.
     *
     * The expiration crons cancel inside a transaction that holds the order row lock: the remote call
     * must not run there, because a rollback cannot undo it.
     */
    public const DEFER_PREFERENCE_EXPIRATION = 'mp_defer_preference_expiration';

    /**
     * @var SearchCriteriaBuilder
     */
    protected $searchCriteria;

    /**
     * @var TransactionRepositoryInterface
     */
    protected $transactions;

    /**
     * @var PaymentExpiration
     */
    protected $paymentExpiration;

    /**
     * @param SearchCriteriaBuilder          $searchCriteria
     * @param TransactionRepositoryInterface $transactions
     * @param PaymentExpiration              $paymentExpiration
     */
    public function __construct(
        SearchCriteriaBuilder $searchCriteria,
        TransactionRepositoryInterface $transactions,
        PaymentExpiration $paymentExpiration
    ) {
        $this->searchCriteria = $searchCriteria;
        $this->transactions = $transactions;
        $this->paymentExpiration = $paymentExpiration;
    }

    /**
     * Excecute convert finance cost.
     *
     * @param Observer $observer
     *
     * @return void
     */
    public function execute(Observer $observer)
    {
        /* @var \Magento\Sales\Model\Order $order */
        $order = $observer->getEvent()->getData('order');

        $payment = $order->getPayment();

        $amount = $order->getBaseGrandTotal();

        $orderId = $order->getId();
        $storeId = $order->getStoreId();

        $deferred = $order->getData(self::DEFER_PREFERENCE_EXPIRATION);
        if ($deferred) {
            $this->searchCriteria->addFilter('txn_id', $order->getExtOrderId());
        }

        $searchCriteria = $this->searchCriteria
            ->addFilter('order_id', $orderId)
            ->addFilter('txn_type', 'order')
            ->create();

        /** @var TransactionRepositoryInterface $transaction */
        $transaction = $this->transactions->getList($searchCriteria)->getFirstItem();

        $transactionId = $transaction->getTxnId();

        if ($transactionId) {
            if (!$deferred) {
                $this->paymentExpiration->expire($transactionId, $storeId);
            }

            $payment->setTransactionId($transactionId.'-expire');
            $payment->setPreparedMessage(__('Order Canceled.'));
            $payment->setIsTransactionPending(false);
            $payment->setIsTransactionDenied(true);
            $payment->setAmountCanceled($amount);
            $payment->setBaseAmountCanceled($amount);
            $payment->setShouldCloseParentTransaction(true);
            $payment->addTransaction(Transaction::TYPE_VOID);
            $payment->save();

            $comment = __('Order Canceled.');
            $order->addStatusHistoryComment($comment, $payment->getOrder()->getStatus());
            $order->save();
        }
    }
}
