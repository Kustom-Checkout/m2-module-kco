<?php
/**
 * Copyright © Kustom AB
 *
 * For the full copyright and license information, please view the NOTICE
 * and LICENSE files that were distributed with this source code.
 */
declare(strict_types=1);

namespace Klarna\Kco\Model\Cart\UpdateCart;

/**
 * One requested change of a cart line: the target quantity (0 = remove) of a quote item,
 * or, without a quote item id, a product (by SKU) that has to be added again
 *
 * @internal
 */
class ItemChange
{
    /**
     * @var string
     */
    private string $reference;

    /**
     * @var int
     */
    private int $targetQty;

    /**
     * @var int|null
     */
    private ?int $quoteItemId;

    /**
     * @param string $reference The SKU as sent to Kustom
     * @param int $targetQty
     * @param int|null $quoteItemId null if the line is not in the quote and the product must be added
     * @throws \InvalidArgumentException
     */
    public function __construct(string $reference, int $targetQty, ?int $quoteItemId = null)
    {
        if ($targetQty < 0) {
            throw new \InvalidArgumentException('The target quantity must not be negative.');
        }

        $this->reference = $reference;
        $this->targetQty = $targetQty;
        $this->quoteItemId = $quoteItemId;
    }

    /**
     * Getting the line reference
     *
     * @return string
     */
    public function getReference(): string
    {
        return $this->reference;
    }

    /**
     * Getting the requested quantity (0 means remove)
     *
     * @return int
     */
    public function getTargetQty(): int
    {
        return $this->targetQty;
    }

    /**
     * Getting the id of the quote item to change, null for an addition
     *
     * @return int|null
     */
    public function getQuoteItemId(): ?int
    {
        return $this->quoteItemId;
    }

    /**
     * Returns true when the product of the line is not in the quote and must be added (e.g. Undo of a removal)
     *
     * @return bool
     */
    public function isAddition(): bool
    {
        return $this->quoteItemId === null;
    }
}
