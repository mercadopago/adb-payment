<?php
/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */
 declare (strict_types=1);

namespace MercadoPago\AdbPayment\Plugin;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Payment\Model\Checks\TotalMinMax;
use Magento\Quote\Model\Quote;
use Magento\Payment\Model\MethodInterface;
use Magento\Store\Model\ScopeInterface;
use MercadoPago\AdbPayment\Model\Quote\FinanceCostApplicability;
use MercadoPago\AdbPayment\Model\Ui\ConfigProviderCc;

/**
 * Plugin to change the order total limits validation of the payment methods.
 *
 * The quote grand total includes the installment finance cost, which is not part of the order
 * amount. Whenever the totals collector applied a finance cost, the minimum and maximum order total
 * check is evaluated again on the amount without it, whatever the original result was, so the cost
 * can neither push an order inside nor outside the limits. The limits are read from the payment
 * method configuration, as TotalMinMax does. Every other check keeps its result.
 *
 * The stored card method (vault) has no limits of its own: Vault::getConfigData() reads the vault
 * code configuration, which the admin does not expose. Its check is always evaluated with the limits
 * of the card method it stores cards for, with or without a finance cost.
 */
class MaximumAmountOrderValidation
{
    /**
     * Payment methods whose limits are read from another method configuration.
     */
    private const LIMITS_SOURCE = [
        ConfigProviderCc::VAULT_CODE => ConfigProviderCc::CODE,
    ];

    /** @var FinanceCostApplicability $applicability */
    protected $applicability;

    /** @var ScopeConfigInterface $scopeConfig */
    private $scopeConfig;

    /**
     * Class constructor
     *
     * @param FinanceCostApplicability $applicability
     * @param ScopeConfigInterface $scopeConfig
     */
    public function __construct(
        FinanceCostApplicability $applicability,
        ScopeConfigInterface $scopeConfig
    ) {
        $this->applicability = $applicability;
        $this->scopeConfig = $scopeConfig;
    }

    /**
     * After is applicable method
     *
     * @param TotalMinMax $subject
     * @param boolean $result
     * @param MethodInterface $method
     * @param Quote $quote
     * @return boolean
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function afterIsApplicable(
        TotalMinMax $subject,
        bool $result,
        MethodInterface $method,
        Quote $quote
    ): bool {
        $limitsSource = self::LIMITS_SOURCE[$method->getCode()] ?? null;
        [, $baseFinanceCost] = $this->applicability->getAppliedFinanceCost($quote);

        if (!$baseFinanceCost && $limitsSource === null) {
            return $result;
        }

        $totalWithoutFinanceCost = (float) $quote->getBaseGrandTotal() - (float) $baseFinanceCost;
        $minOrderLimit = (float) $this->getLimit($method, $limitsSource, TotalMinMax::MIN_ORDER_TOTAL, $quote);
        $maxOrderLimit = (float) $this->getLimit($method, $limitsSource, TotalMinMax::MAX_ORDER_TOTAL, $quote);

        if ($minOrderLimit && $totalWithoutFinanceCost < $minOrderLimit) {
            return false;
        }

        return !$maxOrderLimit || $totalWithoutFinanceCost <= $maxOrderLimit;
    }

    /**
     * Read an order total limit from the method configuration or from the configuration of its source.
     *
     * @param MethodInterface $method
     * @param string|null $limitsSource
     * @param string $field
     * @param Quote $quote
     * @return mixed
     */
    private function getLimit(MethodInterface $method, ?string $limitsSource, string $field, Quote $quote)
    {
        if ($limitsSource === null) {
            return $method->getConfigData($field);
        }

        return $this->scopeConfig->getValue(
            'payment/' . $limitsSource . '/' . $field,
            ScopeInterface::SCOPE_STORE,
            $quote->getStoreId()
        );
    }
}
