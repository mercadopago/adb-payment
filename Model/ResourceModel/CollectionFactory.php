<?php

/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Model\ResourceModel;

use Magento\Framework\ObjectManagerInterface;
use MercadoPago\AdbPayment\Model\ResourceModel\QuoteMpPayment\Collection;

class CollectionFactory
{
    /**
     * Object Manager instance
     *
     * @var ObjectManagerInterface
     */
    private $objectManager = null;

    /**
     * Instance name to create
     *
     * @var string
     */
    private $instanceName = null;

    /**
     * Factory constructor
     *
     * @param ObjectManagerInterface $objectManager
     * @param string $instanceName
     */
    public function __construct(
        ObjectManagerInterface $objectManager,
        $instanceName = Collection::class
    ) {
        $this->objectManager = $objectManager;
        $this->instanceName = $instanceName;
    }

    /**
     * Create a collection of quote MP payments scoped to a single quote.
     *
     * The collection is always filtered: when no valid quote id (a positive integer, or a string of
     * digits) is given, an impossible condition is applied so the collection never returns, and
     * callers such as deleteByQuoteId() never act on, records of other quotes.
     *
     * @param int|string|null $quoteId
     * @return Collection
     */
    public function create($quoteId = null)
    {
        /** @var Collection $collection */
        $collection = $this->objectManager->create($this->instanceName);
        $quoteId = $this->normalizeQuoteId($quoteId);

        if ($quoteId === null) {
            $collection->getSelect()->where('1 = 0');

            return $collection;
        }

        $collection->addFieldToFilter('quote_id', $quoteId);

        return $collection;
    }

    /**
     * Get the quote id as a positive integer, or null when it is not one.
     *
     * @param mixed $quoteId
     * @return int|null
     */
    private function normalizeQuoteId($quoteId): ?int
    {
        if (is_int($quoteId)) {
            return $quoteId > 0 ? $quoteId : null;
        }

        if (is_string($quoteId) && ctype_digit($quoteId) && (int) $quoteId > 0) {
            return (int) $quoteId;
        }

        return null;
    }
}
