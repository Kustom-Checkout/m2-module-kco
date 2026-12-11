<?php
/**
 * Copyright © Kustom AB
 *
 * For the full copyright and license information, please view the NOTICE
 * and LICENSE files that were distributed with this source code.
 */
declare(strict_types=1);

namespace Klarna\Kco\Model\Cart\UpdateCart;

use Magento\Bundle\Model\Product\Price;
use Magento\Catalog\Model\Product\Type;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item;

/**
 * Turns the body of the update_cart callback into item changes
 *
 * Observed payload (not in the public Kustom docs, observed on the Playground in December 2026):
 * {"order_lines":[{"reference":"<sku>","quantity":<n>}]} lists the lines which remain, with their absolute quantity.
 * A removed line is simply missing, a line which is not in the quote anymore (Undo) is listed again, and removing
 * the last item sends an empty list. So the changes are the difference between the lines and the visible quote items.
 *
 * The lines are the ones the order lines of Kustom are made of: a bundle with a dynamic price is not sent itself,
 * its children are (child SKU, quantity of the bundle: the quantity of a selection goes into the unit price).
 * Everything else is one line per visible item (SKU as reference, cut to 64 bytes).
 * A line which is not in the quote with a reference of 64 bytes or more is refused (it may be a cut SKU).
 *
 * Matching: every visible item expects its lines. An item whose expected lines are all in the request is unchanged.
 * Of the other items, one with a single line gets the quantity of the one request line which has its reference, one
 * without any request line with its reference is removed. When a request line could belong to several items (same
 * SKU and same quantity on several items, or a partly changed dynamic bundle) the request is refused: guessing could
 * change the wrong item.
 *
 * @internal
 */
class RequestParser
{
    private const REFERENCE_MAX_LENGTH = 64;

    /**
     * Getting the item changes out of the request body
     *
     * @param mixed $body The decoded JSON body
     * @param CartInterface $quote
     * @return ItemChange[] empty if nothing changes
     * @throws UpdateRefusedException
     */
    public function parse($body, CartInterface $quote): array
    {
        $remaining = $this->getQuantitiesByReference($body);

        /** @var Quote $quote */
        $groups = [];
        foreach ($quote->getAllVisibleItems() as $item) {
            $lines = $this->getExpectedLines($item);
            $groups[] = ['item' => $item, 'lines' => $lines['lines'], 'bundle' => $lines['bundle']];
        }

        $this->assertNoAmbiguousLines($groups, $remaining);

        // Items which are completely in the request stay as they are, their lines are used up
        $unmatched = [];
        foreach ($groups as $index => $group) {
            if (!$this->consumeAll($group['lines'], $remaining)) {
                $unmatched[$index] = $group;
            }
        }

        $claims = [];
        foreach ($unmatched as $group) {
            foreach (array_unique(array_column($group['lines'], 0)) as $reference) {
                $claims[$reference] = ($claims[$reference] ?? 0) + 1;
            }
        }

        $changes = [];
        foreach ($unmatched as $group) {
            $changes[] = $this->getChangeOfUnmatchedItem($group, $remaining, $claims);
        }

        foreach ($remaining as $reference => $qtys) {
            $qty = array_sum($qtys);
            if ($qty > 0) {
                // A reference of the cut length can be the prefix of a longer SKU (the order lines cut in bytes):
                // looking it up could add a different product
                if (strlen((string) $reference) >= self::REFERENCE_MAX_LENGTH) {
                    throw new UpdateRefusedException(
                        __("This product can't be added back here. Please add it in the shop.")
                    );
                }
                $changes[] = new ItemChange((string) $reference, $qty);
            }
        }

        return $changes;
    }

    /**
     * Getting the lines Kustom has for the item, as [reference, quantity] pairs
     *
     * @param Item $item
     * @return array{lines: array<int, array{0: string, 1: int}>, bundle: bool} bundle: the lines are its children
     */
    private function getExpectedLines(Item $item): array
    {
        if ($this->isDynamicBundle($item)) {
            $lines = [];
            foreach ($item->getChildren() as $child) {
                // The order lines module sends the quantity of the parent for a child line, the selection quantity
                // is part of the unit price (Klarna\Orderlines Extraction\Container::setQty, line 318-329)
                $lines[] = [
                    $this->toReference((string) $child->getSku()),
                    (int) $item->getQty()
                ];
            }
            if ($lines !== []) {
                return ['lines' => $lines, 'bundle' => true];
            }
        }

        return [
            'lines' => [[$this->toReference((string) $item->getSku()), (int) $item->getQty()]],
            'bundle' => false
        ];
    }

    /**
     * A bundle with a dynamic price is not an order line of its own, only its children are (the order lines module)
     *
     * @param Item $item
     * @return bool
     */
    private function isDynamicBundle(Item $item): bool
    {
        if ($item->getProductType() !== Type::TYPE_BUNDLE) {
            return false;
        }

        $product = $item->getProduct();

        return $product !== null && (string) $product->getPriceType() === (string) Price::PRICE_TYPE_DYNAMIC;
    }

    /**
     * Refusing when several items expect the same line but it is listed fewer times (not clear which item changed)
     *
     * @param array $groups the visible items with their expected lines
     * @param array $remaining quantities of the request lines per reference
     * @return void
     * @throws UpdateRefusedException
     */
    private function assertNoAmbiguousLines(array $groups, array $remaining): void
    {
        $demand = [];
        $groupCount = [];
        foreach ($groups as $index => $group) {
            foreach ($group['lines'] as [$reference, $qty]) {
                $key = $reference . "\0" . $qty;
                $demand[$key] = ($demand[$key] ?? 0) + 1;
                $groupCount[$key][$index] = true;
            }
        }

        foreach ($demand as $key => $count) {
            [$reference, $qty] = explode("\0", $key);
            $supply = count(array_keys($remaining[$reference] ?? [], (int) $qty, true));
            if ($supply > 0 && $supply < $count && count($groupCount[$key]) > 1) {
                throw new UpdateRefusedException(__('The cart update request is ambiguous.'));
            }
        }
    }

    /**
     * Removing the lines from the remaining request lines when all of them are there
     *
     * @param array $lines [reference, quantity] pairs
     * @param array $remaining quantities of the request lines per reference
     * @return bool false (and nothing removed) if one of the lines is missing
     */
    private function consumeAll(array $lines, array &$remaining): bool
    {
        $copy = $remaining;
        foreach ($lines as [$reference, $qty]) {
            $position = isset($copy[$reference]) ? array_search($qty, $copy[$reference], true) : false;
            if ($position === false) {
                return false;
            }
            unset($copy[$reference][$position]);
        }

        $remaining = array_map('array_values', $copy);

        return true;
    }

    /**
     * Quantity change or removal of an item whose lines are not (all) in the request
     *
     * @param array $group item, expected lines and the flag if the lines are the children of a dynamic bundle
     * @param array $remaining quantities of the request lines per reference
     * @param array $claims number of changed items which expect a line with the reference
     * @return ItemChange
     * @throws UpdateRefusedException
     */
    private function getChangeOfUnmatchedItem(array $group, array &$remaining, array $claims): ItemChange
    {
        $item = $group['item'];
        $lines = $group['lines'];
        $reference = $this->toReference((string) $item->getSku());
        $itemId = (int) $item->getItemId();

        $present = 0;
        foreach ($lines as [$lineReference]) {
            $present += count($remaining[$lineReference] ?? []);
        }

        if ($present === 0) {
            return new ItemChange($reference, 0, $itemId);
        }

        // A changed quantity is only clear for one single line which no other changed item could claim
        if ($group['bundle'] || count($lines) !== 1 || $present !== 1 || $claims[$lines[0][0]] !== 1) {
            throw new UpdateRefusedException(__('The cart update request is ambiguous.'));
        }

        $targetQty = (int) array_shift($remaining[$lines[0][0]]);

        return new ItemChange($reference, $targetQty, $itemId);
    }

    /**
     * Cutting the SKU to the reference length of the order lines
     *
     * @param string $sku
     * @return string
     */
    private function toReference(string $sku): string
    {
        return substr($sku, 0, self::REFERENCE_MAX_LENGTH);
    }

    /**
     * Validating the lines and collecting their quantities per reference (the same reference can be listed twice)
     *
     * @param mixed $body
     * @return array<string, int[]>
     * @throws UpdateRefusedException
     */
    private function getQuantitiesByReference($body): array
    {
        if (!is_array($body) || !isset($body['order_lines']) || !is_array($body['order_lines'])) {
            throw new UpdateRefusedException(__('The cart update request is not valid.'));
        }

        $lineQtys = [];
        foreach ($body['order_lines'] as $line) {
            if (!is_array($line)
                || !isset($line['reference'], $line['quantity'])
                || !is_string($line['reference'])
                || !is_int($line['quantity'])
                || $line['quantity'] < 0
            ) {
                throw new UpdateRefusedException(__('The cart update request is not valid.'));
            }
            $lineQtys[$line['reference']][] = $line['quantity'];
        }

        return $lineQtys;
    }
}
