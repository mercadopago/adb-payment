<?php

/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Model\Order\Cancellation;

/**
 * Result of the payment check that runs before an expired order is cancelled.
 */
class CancellationDecision
{
    public const MISSING_IDENTIFIER = 'missing_identifier';
    public const PREFERENCE_WITHOUT_PAYMENT = 'preference_without_payment';
    public const APPROVED_PAYMENT_FOUND = 'approved_payment_found';
    public const PAYMENT_STILL_OPEN = 'payment_still_open';
    public const ALL_KNOWN_PAYMENTS_TERMINAL = 'all_known_payments_terminal';
    public const PREFERENCE_LOOKUP_FAILED = 'preference_lookup_failed';
    public const PAYMENT_LOOKUP_FAILED = 'payment_lookup_failed';
    public const PREFERENCE_LOOKUP_INCOMPLETE = 'preference_lookup_incomplete';
    public const PAYMENT_RESPONSE_INCOMPLETE = 'payment_response_incomplete';
    public const PAYMENT_STATUS_UNKNOWN = 'payment_status_unknown';
    public const PAYMENT_LINK_MISMATCH = 'payment_link_mismatch';
    public const PAYMENT_CREDENTIALS_UNAVAILABLE = 'payment_credentials_unavailable';

    /**
     * The order changed while Mercado Pago was being queried.
     */
    public const ORDER_CHANGED_DURING_EVALUATION = 'order_changed_during_evaluation';

    /**
     * Magento does not allow the cancellation (Order::canCancel() is false or the state did not change).
     */
    public const ORDER_NOT_CANCELLABLE = 'order_not_cancellable';

    /**
     * The order could not be checked or saved for another reason.
     */
    public const EVALUATION_FAILED = 'evaluation_failed';

    /**
     * Reasons that keep the order because something failed (Mercado Pago or the store), not because of the
     * payments. They are written to the system log as a warning, also with the payment debug off.
     */
    public const FAILURE_REASONS = [
        self::PREFERENCE_LOOKUP_FAILED,
        self::PAYMENT_LOOKUP_FAILED,
        self::PREFERENCE_LOOKUP_INCOMPLETE,
        self::PAYMENT_RESPONSE_INCOMPLETE,
        self::PAYMENT_CREDENTIALS_UNAVAILABLE,
        self::EVALUATION_FAILED,
    ];

    /**
     * Reason of the warning when the preference could not be expired after the cancellation.
     */
    public const PREFERENCE_EXPIRATION_FAILED = 'preference_expiration_failed';

    /**
     * @var bool
     */
    private $allowed;

    /**
     * @var string
     */
    private $reason;

    /**
     * @param bool   $allowed
     * @param string $reason
     */
    public function __construct(bool $allowed, string $reason)
    {
        $this->allowed = $allowed;
        $this->reason = $reason;
    }

    /**
     * Whether the order can be cancelled.
     *
     * @return bool
     */
    public function isAllowed(): bool
    {
        return $this->allowed;
    }

    /**
     * Reason sent as the metric message.
     *
     * @return string
     */
    public function getReason(): string
    {
        return $this->reason;
    }

    /**
     * Whether the order was kept because something failed (FAILURE_REASONS).
     *
     * @return bool
     */
    public function isFailure(): bool
    {
        return !$this->allowed && in_array($this->reason, self::FAILURE_REASONS, true);
    }
}
