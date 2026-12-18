<?php

/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Gateway\Http\Client;

use Exception;
use InvalidArgumentException;
use Magento\Checkout\Model\Session;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Payment\Gateway\Http\ClientInterface;
use Magento\Payment\Gateway\Http\TransferInterface;
use Magento\Payment\Gateway\Http\TransferBuilder;
use Magento\Payment\Model\Method\Logger;
use MercadoPago\AdbPayment\Api\QuoteMpPaymentRepositoryInterface;
use MercadoPago\AdbPayment\Gateway\Config\Config;
use MercadoPago\AdbPayment\Gateway\Request\CaptureAmountRequest;
use MercadoPago\AdbPayment\Gateway\Request\CcPaymentDataRequest;
use MercadoPago\AdbPayment\Gateway\Request\DocumentIdentificationDataRequest;
use MercadoPago\AdbPayment\Gateway\Request\MpDeviceSessionId;
use MercadoPago\AdbPayment\Model\QuoteMpPaymentFactory;
use MercadoPago\AdbPayment\Model\QuoteMpPaymentRepository;
use MercadoPago\PP\Sdk\Common\Constants;
use MercadoPago\AdbPayment\Model\MPApi\PaymentGet;
use Magento\Quote\Api\CartRepositoryInterface;
use MercadoPago\AdbPayment\Helper\ApiErrorCategoryMapper;
use MercadoPago\AdbPayment\Helper\HttpErrorCodeExtractor;
use MercadoPago\AdbPayment\Model\Metrics\MetricsClient;

/**
 * Communication with the Gateway to create a payment by custom (Card, Pix, Ticket, Pec).
 */
class CreateOrderPaymentCustomClient implements ClientInterface
{
    /**
     * Result Code - Block name.
     */
    public const RESULT_CODE = 'RESULT_CODE';

    /**
     * Store Id - Block name.
     */
    public const STORE_ID = 'store_id';

    /**
     * External Order Id - Block name.
     */
    public const EXT_ORD_ID = 'EXT_ORD_ID';

    /**
     * External Status - Block name.
     */
    public const STATUS = 'status';

    /**
     * External Status Detail - Block name.
     */
    public const STATUS_DETAIL = 'status_detail';

    /**
     * External Status Rejected - Block name.
     */
    public const STATUS_REJECTED = 'rejected';

    /**
     * External Status Pending - Block name.
     */
    public const STATUS_PENDING = 'pending';

    /**
     * External Status Pending Challenge - Block name.
     */
    public const STATUS_PENDING_CHALLENGE = 'pending_challenge';

    /**
     * External Payment Id - Block name.
     */
    public const PAYMENT_ID = 'id';

    /**
     * External Three DS Info - Block name.
     */
    public const THREE_DS_INFO = 'three_ds_info';

    /**
     * Sentinel message used when throwing a LocalizedException to signal a 3DS challenge redirect.
     * Referenced at both the throw site and the catch guard to prevent silent coupling breakage.
     */
    public const THREE_DS_REDIRECT_MESSAGE = '3DS';

    /**
     * Substring present in the MP SDK original_message when the API rejects a payment due to an
     * invalid payer identification number (HTTP 400 / ApiException). Centralised here so that the
     * stripos check and its unit test share a single source of truth; a future SDK string change
     * will require updating only this constant, and the test will break immediately.
     */
    public const INVALID_IDENTIFICATION_SDK_MESSAGE = 'Invalid user identification number';

    /**
     * Substring present in the MP SDK original_message when the API refuses a payment because the
     * payer identification is missing, e.g. a registered boleto:
     * 400 BAD_REQUEST "To generate a registered boleto the following parameters are required:
     * payer.identification.type , payer.identification.number". Without this mapping the buyer
     * sees the SDK's generic "communication error" text and keeps retrying.
     */
    public const MISSING_IDENTIFICATION_SDK_MESSAGE = 'parameters are required: payer.identification';

    /**
     * External Resource Url - Block name.
     */
    public const EXTERNAL_RESOURCE_URL = 'external_resource_url';

    /**
     * External Creq - Block name.
     */
    public const CREQ = 'creq';

    /**
     * Payment Method Id - Block name.
     */
    public const PAYMENT_METHOD_ID = 'payment_method_id';

    /**
     * PP Multiple Payments - Block name.
     */
    public const PP_MULTIPLE_PAYMENTS = 'pp_multiple_payments';

    /**
     * Custom Header name to paymant with vault  - Payer Id.
     */
    public const HEADER_CUSTOMER_ID = 'x-customer-id: ';

    public const X_MELI_SESSION_ID = 'X-meli-session-id: ';

    /**
     * External Reference - Block name.
     */
    public const EXTERNAL_REFERENCE = 'external_reference';

    /**
     * Transaction Amount - Block name.
     */
    public const TRANSACTION_AMOUNT = 'transaction_amount';

    /**
     * Payment Type Id - Block name.
     */
    public const PAYMENT_TYPE_ID = 'payment_type_id';

    /**
     * External Status Cancelled - Block name.
     */
    public const STATUS_CANCELLED = 'cancelled';

    /**
     * Metric event emitted when a stored 3DS payment can neither be reused nor safely replaced.
     */
    public const METRIC_THREE_DS_STORED_PAYMENT_CONFLICT = 'mp_3ds_stored_payment_conflict';

    /**
     * @var Logger
     */
    protected $logger;

    /**
     * @var Config
     */
    protected $config;

    /**
     * @var Json
     */
    protected $json;

    /**
     * @var QuoteMpPaymentRepositoryInterface
     */
    protected $quoteMpPaymentRepository;

    /**
     * @var QuoteMpPaymentFactory
     */
    protected $quoteMpPaymentFactory;

    /**
     * @var Session
     */
    protected $checkoutSession;

    /**
     * @var PaymentGet
     */
    protected $paymentGet;

    /**
     * @var CartRepositoryInterface
     */
    protected $cartRepository;

    /**
     * @var MetricsClient
     */
    protected $metricsClient;

    /**
     * @var CancelPaymentClient
     */
    private $cancelPaymentClient;

    /**
     * @var TransferBuilder
     */
    private $transferBuilder;

    /**
     * @param Logger            $logger
     * @param Config            $config
     * @param Json              $json
     * @param QuoteMpPaymentRepository $quoteMpPaymentRepository
     * @param QuoteMpPaymentFactory    $quoteMpPaymentFactory
     * @param Session           $checkoutSession
     * @param PaymentGet        $paymentGet
     * @param CartRepositoryInterface $cartRepository
     * @param MetricsClient     $metricsClient
     * @param CancelPaymentClient $cancelPaymentClient
     * @param TransferBuilder   $transferBuilder
     */
    public function __construct(
        Logger $logger,
        Config $config,
        Json $json,
        QuoteMpPaymentRepository $quoteMpPaymentRepository,
        QuoteMpPaymentFactory $quoteMpPaymentFactory,
        Session $checkoutSession,
        PaymentGet $paymentGet,
        CartRepositoryInterface $cartRepository,
        MetricsClient $metricsClient,
        CancelPaymentClient $cancelPaymentClient,
        TransferBuilder $transferBuilder
    ) {
        $this->config = $config;
        $this->logger = $logger;
        $this->json = $json;
        $this->quoteMpPaymentRepository = $quoteMpPaymentRepository;
        $this->quoteMpPaymentFactory = $quoteMpPaymentFactory;
        $this->checkoutSession = $checkoutSession;
        $this->paymentGet = $paymentGet;
        $this->cartRepository = $cartRepository;
        $this->metricsClient = $metricsClient;
        $this->cancelPaymentClient = $cancelPaymentClient;
        $this->transferBuilder = $transferBuilder;
    }

    /**
     * Places request to gateway.
     *
     * @param TransferInterface $transferObject
     *
     * @return array
     */
    public function placeRequest(TransferInterface $transferObject)
    {
        $request = $transferObject->getBody();
        $storeId = $request[self::STORE_ID];

        $data = [];
        $quoteId = $this->checkoutSession->getQuoteId();
        $reusedThreeDsPayment = $this->getReusableThreeDsPayment($quoteId, $request, $storeId);

        if ($reusedThreeDsPayment !== null) {
            $data = $reusedThreeDsPayment;
        } else {

            $uri = null;
            $baseUrl = null;
            $serializeRequest = null;

            try {
                $sdk = $this->config->getSdkInstance($storeId);

                if ($request[self::PAYMENT_METHOD_ID] == self::PP_MULTIPLE_PAYMENTS) {
                    $paymentInstance = $sdk->getMultipaymentV21Instance();
                } else {
                    $paymentInstance = $sdk->getPaymentV21Instance();
                }

                $customHeaders = [];

                if (isset($request[MpDeviceSessionId::MP_DEVICE_SESSION_ID])) {
                    $customHeaders[] = self::X_MELI_SESSION_ID . $request[MpDeviceSessionId::MP_DEVICE_SESSION_ID];
                    unset($request[MpDeviceSessionId::MP_DEVICE_SESSION_ID]);
                }

                unset($request[self::STORE_ID]);
                unset($request[CcPaymentDataRequest::MP_PAYMENT_ID]);
                unset($request[CaptureAmountRequest::AMOUNT_PAID]);
                unset($request[CaptureAmountRequest::AMOUNT_TO_CAPTURE]);

                $paymentInstance->setEntity($request);


                if(isset($paymentInstance->payer->id)) {
                    $customHeaders[] = self::HEADER_CUSTOMER_ID . $paymentInstance->payer->id;
                }

                $paymentInstance->setCustomHeaders($customHeaders);

                $clientHeaders = $paymentInstance->getLastHeaders();
                $serializeRequest = $this->json->serialize($paymentInstance);
                $uri = $paymentInstance->getUris()['post'];
                $baseUrl = Constants::BASEURL_MP;

                $data = $paymentInstance->save();

                if (
                    $data[self::STATUS] === self::STATUS_PENDING
                    && $data[self::STATUS_DETAIL] === self::STATUS_PENDING_CHALLENGE
                    && !empty($data[self::THREE_DS_INFO])
                ) {
                    // Without a session quote the record could not be found again: do not store it.
                    if (!empty($quoteId)) {
                        $quoteMpPayment = $this->quoteMpPaymentFactory->create();
                        $quoteMpPayment->setQuoteId($quoteId);
                        $quoteMpPayment->setPaymentId($data[self::PAYMENT_ID]);
                        $quoteMpPayment->setThreeDsExternalResourceUrl(
                            $data[self::THREE_DS_INFO][self::EXTERNAL_RESOURCE_URL]
                        );
                        $quoteMpPayment->setThreeDsCreq($data[self::THREE_DS_INFO][self::CREQ]);

                        $this->quoteMpPaymentRepository->save($quoteMpPayment);

                        if (isset($request['external_reference'])) {
                            $quote = $this->checkoutSession->getQuote();
                            $quote->setReservedOrderId($request['external_reference']);
                            $this->cartRepository->save($quote);
                        }
                    }

                    throw new LocalizedException(__(self::THREE_DS_REDIRECT_MESSAGE));
                }

                $this->logger->debug(
                    [
                        'url'      => $baseUrl . $uri,
                        'header'   => $this->json->serialize($clientHeaders),
                        'request'  => $serializeRequest,
                        'response' => $this->json->serialize($data),
                    ]
                );
            } catch (InvalidArgumentException $exc) {
                // phpcs:ignore Magento2.Exceptions.DirectThrow
                $this->logger->debug(
                    [
                        'url'      => $baseUrl . $uri,
                        'request'  => $serializeRequest,
                        'error'    => $exc->getMessage(),
                    ]
                );
                $this->sendCreateErrorMetric('400', ApiErrorCategoryMapper::CATEGORY_INTERNAL, (string) ($request[self::PAYMENT_METHOD_ID] ?? ''));
                throw new Exception('Invalid JSON was returned by the gateway');
            } catch (\Throwable $e) {
                $originalMessage = method_exists($e, 'getOriginalMessage') ? (string) $e->getOriginalMessage() : '';
                // phpcs:ignore Magento2.Exceptions.DirectThrow
                $this->logger->debug(
                    [
                        'url'              => $baseUrl . $uri,
                        'request'          => $serializeRequest,
                        'error'            => $e->getMessage(),
                        // The SDK replaces the API reason with a generic message; keep the real one.
                        'original_message' => $originalMessage,
                    ]
                );
                if (!($e instanceof LocalizedException && $e->getRawMessage() === self::THREE_DS_REDIRECT_MESSAGE)) {
                    $apiStatus = method_exists($e, 'getApiStatus') ? $e->getApiStatus() : null;
                    $value = ($apiStatus !== null && $apiStatus >= 100 && $apiStatus < 600)
                        ? (string) $apiStatus
                        : HttpErrorCodeExtractor::extract($e);
                    $category = $originalMessage !== ''
                        ? ApiErrorCategoryMapper::fromOriginalMessage($originalMessage)
                        : ApiErrorCategoryMapper::CATEGORY_INTERNAL;
                    $this->sendCreateErrorMetric($value, $category, (string) ($request[self::PAYMENT_METHOD_ID] ?? ''));
                }
                if (stripos($originalMessage, self::INVALID_IDENTIFICATION_SDK_MESSAGE) !== false) {
                    throw new LocalizedException(
                        __('The identification number entered is invalid. Please check it and try again.')
                    );
                }
                if (stripos($originalMessage, self::MISSING_IDENTIFICATION_SDK_MESSAGE) !== false
                    && $this->isBrazilianStore($storeId)
                ) {
                    throw new LocalizedException(
                        __('Please enter your CPF or CNPJ to complete the payment.')
                    );
                }
                throw new LocalizedException(__($e->getMessage()));
            }
        }

        if (
            ($data[self::STATUS] === self::STATUS_REJECTED) ||
            ($data[self::STATUS] === self::STATUS_PENDING && $data[self::STATUS_DETAIL] === self::STATUS_PENDING_CHALLENGE)
        ) {
            if ($reusedThreeDsPayment !== null) {
                $this->quoteMpPaymentRepository->deleteByQuoteId($quoteId);
            }
            if ($data[self::STATUS] === self::STATUS_REJECTED) {
                $this->sendCreateErrorMetric(
                    $data[self::STATUS],
                    ApiErrorCategoryMapper::fromResponse($data),
                    (string)($request[self::PAYMENT_METHOD_ID] ?? '')
                );
            }
            $data['id'] = null;
        }

        $response = array_merge(
            [
                self::RESULT_CODE  => isset($data['id']) ? 1 : 0,
                self::EXT_ORD_ID   => isset($data['id']) ? $data['id'] : null,
            ],
            $data
        );

        return $response;
    }

    /**
     * Whether the store sells through the Brazilian site (MLB).
     *
     * The message that asks for the document names CPF and CNPJ, so it is shown only on MLB. On
     * any other site the API refusal keeps the previous generic message. A failure to read the
     * configuration is treated as "not MLB", so it never replaces the exception being handled.
     *
     * @param mixed $storeId
     *
     * @return bool
     */
    private function isBrazilianStore($storeId): bool
    {
        try {
            return $this->config->getMpSiteId($storeId !== null ? (int) $storeId : null)
                === DocumentIdentificationDataRequest::SITE_ID_MLB;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Get the 3DS payment stored for the quote, when it can be reused for the current request.
     *
     * A payment is stored when the gateway asks for a 3DS challenge and is fetched again when the order
     * is resubmitted after the challenge. It is reused only when there is a session quote and the
     * fetched payment has the same external reference, transaction amount and payment method as the
     * current request. A matching payment still waiting for the challenge keeps its record and the same
     * challenge is asked for again. A payment that does not match is discarded (and a new one is
     * created) only when it can no longer be charged: rejected or cancelled. One still waiting for the
     * challenge is cancelled first and discarded only when the gateway then reports it rejected or
     * cancelled. A payment that does not match but may be charged is never replaced: the order is
     * refused instead, with a log entry that is always written. A stored id that is not a valid payment id, that the
     * gateway answers as not found (404 / "not_found") or that returns another payment is discarded;
     * any other answer (empty or non-JSON body, other 4xx, 5xx) is refused the same way.
     *
     * @param mixed $quoteId
     * @param array $request
     * @param mixed $storeId
     *
     * @throws LocalizedException When the stored payment does not match and may be charged, or when the
     *                            matching payment is still waiting for the challenge
     *
     * @return array|null Payment data fetched from the gateway, or null to create a new payment
     */
    private function getReusableThreeDsPayment($quoteId, array $request, $storeId): ?array
    {
        if (empty($quoteId)) {
            return null;
        }

        $mpPaymentQuote = $this->quoteMpPaymentRepository->getByQuoteId($quoteId);

        if ($mpPaymentQuote === null) {
            return null;
        }

        $mpPaymentIdQuote = (string) $mpPaymentQuote->getPaymentId();

        // A record without a valid payment id cannot point to a charged payment: it is discarded.
        if (ctype_digit($mpPaymentIdQuote) && (int) $mpPaymentIdQuote > 0) {
            $data = $this->paymentGet->get($mpPaymentIdQuote, (string) $storeId);

            $this->logger->debug(
                [
                    'action'    => '3DS',
                    'response' => $this->json->serialize($data),
                ]
            );

            if (is_array($data) && $this->isFetchedPayment($data, $mpPaymentIdQuote)) {
                if ($this->isSamePaymentRequest($data, $request)) {
                    if ($this->isOpenThreeDsChallenge($data)) {
                        // The challenge of this payment can still be completed: keep the record and ask
                        // for the same challenge again instead of creating another payment.
                        $this->logger->debug(
                            [
                                'action' => '3DS',
                                'error'  => 'Stored 3DS payment is still waiting for the challenge.',
                            ]
                        );

                        throw new LocalizedException(__(self::THREE_DS_REDIRECT_MESSAGE));
                    }

                    return $data;
                }

                if ($this->isOpenThreeDsChallenge($data)) {
                    $data = $this->cancelOpenThreeDsPayment(
                        $quoteId,
                        $mpPaymentIdQuote,
                        $storeId,
                        (string) ($request[self::PAYMENT_METHOD_ID] ?? '')
                    );
                }

                if (!$this->isDiscardableThreeDsPayment($data)) {
                    $this->refuseThreeDsConflict(
                        $quoteId,
                        $mpPaymentIdQuote,
                        (string) ($data[self::STATUS] ?? ''),
                        (string) ($data[self::STATUS_DETAIL] ?? ''),
                        (string) ($request[self::PAYMENT_METHOD_ID] ?? '')
                    );
                }
            } elseif (!is_array($data) || (!isset($data['id']) && !$this->isPaymentNotFoundResponse($data))) {
                // Only a payment with another id or an explicit "not found" answer shows the stored
                // payment is not there. Any other answer (empty or non-JSON body, 401, 403, 408, 429,
                // 5xx...) leaves unknown whether it was charged, so it is not replaced.
                $this->refuseThreeDsConflict(
                    $quoteId,
                    $mpPaymentIdQuote,
                    'unknown',
                    is_array($data) ? (string) ($data[self::STATUS] ?? '') : 'unreadable response',
                    (string) ($request[self::PAYMENT_METHOD_ID] ?? '')
                );
            }
        }

        $this->logger->debug(
            [
                'action' => '3DS',
                'error'  => 'Stored 3DS payment does not match the current request and was discarded.',
            ]
        );
        $this->quoteMpPaymentRepository->deleteByQuoteId($quoteId);

        return null;
    }

    /**
     * Whether the gateway response is the stored payment itself.
     *
     * @param array  $data
     * @param string $paymentId
     *
     * @return bool
     */
    private function isFetchedPayment(array $data, string $paymentId): bool
    {
        return isset($data['id']) && (string) $data['id'] === $paymentId;
    }

    /**
     * Whether the gateway answered that the stored payment does not exist.
     *
     * Only an explicit not found answer (HTTP 404 or error "not_found") counts: other client errors
     * (401, 403, 408, 429...) do not show that the payment is not there.
     *
     * @param array $data
     *
     * @return bool
     */
    private function isPaymentNotFoundResponse(array $data): bool
    {
        if (($data['error'] ?? null) === 'not_found') {
            return true;
        }

        $httpStatus = $data[self::STATUS] ?? null;

        return is_numeric($httpStatus) && (int) $httpStatus === 404;
    }

    /**
     * Log, count and refuse a stored 3DS payment that cannot be reused nor replaced.
     *
     * @param mixed  $quoteId
     * @param string $paymentId
     * @param string $status
     * @param string $statusDetail
     * @param string $paymentMethodId
     * @param Phrase|null $message Message shown to the customer
     * @param string $cancelError Error of a failed cancellation of the stored payment
     *
     * @throws LocalizedException
     *
     * @return void
     */
    private function refuseThreeDsConflict(
        $quoteId,
        string $paymentId,
        string $status,
        string $statusDetail,
        string $paymentMethodId,
        ?Phrase $message = null,
        string $cancelError = ''
    ): void {
        $entry = [
            'action'            => '3DS',
            'error'             => 'Stored 3DS payment does not match the current request and was not replaced.',
            'quote_id'          => $quoteId,
            'stored_payment_id' => $paymentId,
            'status'            => $status,
            'status_detail'     => $statusDetail,
        ];

        if ($cancelError !== '') {
            $entry['cancel_error'] = $cancelError;
        }

        // Always written, whatever the debug configuration: the order needs a manual follow-up.
        $this->logger->debug($entry, null, true);
        $this->sendThreeDsConflictMetric($status, $paymentMethodId);

        throw new LocalizedException(
            $message
            ?? __('We could not confirm the payment of this order. Please contact the store before trying again.')
        );
    }

    /**
     * Whether the fetched payment was created for the same external reference and amount as the request.
     *
     * @param array $payment
     * @param array $request
     *
     * @return bool
     */
    private function isSamePaymentRequest(array $payment, array $request): bool
    {
        if (!isset(
            $payment[self::EXTERNAL_REFERENCE],
            $payment[self::TRANSACTION_AMOUNT],
            $request[self::EXTERNAL_REFERENCE],
            $request[self::TRANSACTION_AMOUNT]
        )) {
            return false;
        }

        if (!is_numeric($payment[self::TRANSACTION_AMOUNT]) || !is_numeric($request[self::TRANSACTION_AMOUNT])) {
            return false;
        }

        if ((string) $payment[self::EXTERNAL_REFERENCE] !== (string) $request[self::EXTERNAL_REFERENCE]) {
            return false;
        }

        $paymentAmount = round((float) $payment[self::TRANSACTION_AMOUNT], 2);
        $requestAmount = round((float) $request[self::TRANSACTION_AMOUNT], 2);

        if ($paymentAmount !== $requestAmount) {
            return false;
        }

        if (!isset($payment[self::PAYMENT_METHOD_ID], $request[self::PAYMENT_METHOD_ID])
            || strtolower((string) $payment[self::PAYMENT_METHOD_ID])
                !== strtolower((string) $request[self::PAYMENT_METHOD_ID])
        ) {
            return false;
        }

        if (isset($request[self::PAYMENT_TYPE_ID])
            && (string) ($payment[self::PAYMENT_TYPE_ID] ?? '') !== (string) $request[self::PAYMENT_TYPE_ID]
        ) {
            return false;
        }

        return true;
    }

    /**
     * Whether a stored 3DS payment can be dropped because it can no longer be charged.
     *
     * @param array $payment
     *
     * @return bool
     */
    private function isDiscardableThreeDsPayment(array $payment): bool
    {
        $status = $payment[self::STATUS] ?? null;

        return $status === self::STATUS_REJECTED || $status === self::STATUS_CANCELLED;
    }

    /**
     * Whether the payment is still waiting for its 3DS challenge (which can still be completed).
     *
     * @param array $payment
     *
     * @return bool
     */
    private function isOpenThreeDsChallenge(array $payment): bool
    {
        return ($payment[self::STATUS] ?? null) === self::STATUS_PENDING
            && ($payment[self::STATUS_DETAIL] ?? null) === self::STATUS_PENDING_CHALLENGE;
    }

    /**
     * Cancel a stored payment still waiting for its challenge and fetch it again.
     *
     * The payment is returned as fetched after the cancellation, so the caller only discards it when the
     * gateway reports it rejected or cancelled. When the cancellation fails or the fetched payment is not
     * the stored one, the order is refused and the record kept.
     *
     * @param mixed  $quoteId
     * @param string $paymentId
     * @param mixed  $storeId
     * @param string $paymentMethodId
     *
     * @throws LocalizedException When the payment could not be confirmed as cancelled or rejected
     *
     * @return array
     */
    private function cancelOpenThreeDsPayment($quoteId, string $paymentId, $storeId, string $paymentMethodId): array
    {
        $cancelError = '';

        try {
            $this->cancelPaymentClient->placeRequest(
                $this->transferBuilder->setBody([
                    CancelPaymentClient::STORE_ID      => $storeId,
                    CancelPaymentClient::MP_PAYMENT_ID => $paymentId,
                ])->build()
            );
        } catch (\Throwable $e) {
            $cancelError = $e->getMessage();
        }

        $data = $this->paymentGet->get($paymentId, (string) $storeId);

        if (!is_array($data)
            || !$this->isFetchedPayment($data, $paymentId)
            || !$this->isDiscardableThreeDsPayment($data)
        ) {
            $this->refuseThreeDsConflict(
                $quoteId,
                $paymentId,
                is_array($data) ? (string) ($data[self::STATUS] ?? 'unknown') : 'unknown',
                is_array($data) ? (string) ($data[self::STATUS_DETAIL] ?? '') : 'unreadable response',
                $paymentMethodId,
                // phpcs:ignore Generic.Files.LineLength
                __('The bank authentication of a previous attempt for this order is still open. Please complete it or wait a few minutes before trying again. If the problem persists, contact the store.'),
                $cancelError
            );
        }

        return $data;
    }

    /**
     * Send the metric for a stored 3DS payment that could not be reused nor replaced.
     *
     * @param string $status
     * @param string $paymentMethodId
     *
     * @return void
     */
    private function sendThreeDsConflictMetric(string $status, string $paymentMethodId): void
    {
        try {
            $this->metricsClient->sendEvent(
                self::METRIC_THREE_DS_STORED_PAYMENT_CONFLICT,
                $status,
                $paymentMethodId !== '' ? $paymentMethodId : null
            );
        } catch (\Throwable $e) {
            $this->logger->debug(['metric_error' => $e->getMessage()]);
        }
    }

    /**
     * Send metric for a payment creation error.
     *
     * The event type encodes the error category so each cause is independently
     * queryable in Datadog: mp_api_error_{category} (e.g. mp_api_error_security_code).
     * Category is resolved from status_detail / cause[].code keyword / original_message
     * keyword via ApiErrorCategoryMapper; unknown inputs always map to 'internal'.
     * The payment_method_id is forwarded as $message so Datadog can split card vs.
     * non-card errors — this client is shared by Card, Pix, Ticket, and Yape flows.
     *
     * @param string $value           Passed as MetricsClient::sendEvent $value — HTTP code ('400', '422')
     *                                or payment status ('rejected'). Named $value to match sendEvent signature.
     * @param string $category        Error category from ApiErrorCategoryMapper (closed allowlist)
     * @param string $paymentMethodId Payment method identifier from the transfer body
     * @return void
     */
    private function sendCreateErrorMetric(string $value, string $category, string $paymentMethodId = ''): void
    {
        try {
            $this->metricsClient->sendEvent(
                'mp_api_error_' . $category,
                $value,
                $paymentMethodId !== '' ? $paymentMethodId : null
            );
        } catch (\Throwable $e) {
            $this->logger->debug([
                'metric_error'       => $e->getMessage(),
                'metric_error_class' => get_class($e),
                'metric_error_trace' => $e->getTraceAsString()
            ]);
        }
    }
}
