<?php
/**
 * Copyright © Kustom AB
 *
 * For the full copyright and license information, please view the NOTICE
 * and LICENSE files that were distributed with this source code.
 */
declare(strict_types=1);

namespace Klarna\Kco\Test\Unit\Model\Cart\UpdateCart;

use Klarna\Kco\Model\Cart\UpdateCart\ItemChange;
use Klarna\Kco\Model\Cart\UpdateCart\RequestParser;
use Klarna\Kco\Model\Cart\UpdateCart\UpdateRefusedException;
use Magento\Framework\DataObject;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Klarna\Kco\Model\Cart\UpdateCart\RequestParser
 */
class RequestParserTest extends TestCase
{
    /**
     * @var RequestParser
     */
    private RequestParser $parser;

    protected function setUp(): void
    {
        $this->parser = new RequestParser();
    }

    public function testUnchangedCartGivesNoChanges(): void
    {
        $quote = $this->quote(['A' => 2, 'B' => 1]);

        $this->assertSame([], $this->parser->parse($this->body(['A' => 2, 'B' => 1]), $quote));
    }

    public function testQuantityChange(): void
    {
        $quote = $this->quote(['A' => 2, 'B' => 1]);

        $changes = $this->parser->parse($this->body(['A' => 2, 'B' => 4]), $quote);

        $this->assertCount(1, $changes);
        $this->assertChange($changes[0], 'B', 4, 11, false);
    }

    public function testMissingLineIsARemoval(): void
    {
        $quote = $this->quote(['A' => 2, 'B' => 1]);

        $changes = $this->parser->parse($this->body(['A' => 2]), $quote);

        $this->assertCount(1, $changes);
        $this->assertChange($changes[0], 'B', 0, 11, false);
    }

    public function testEmptyListRemovesEveryItem(): void
    {
        $quote = $this->quote(['A' => 2, 'B' => 1]);

        $changes = $this->parser->parse(['order_lines' => []], $quote);

        $this->assertCount(2, $changes);
        $this->assertChange($changes[0], 'A', 0, 10, false);
        $this->assertChange($changes[1], 'B', 0, 11, false);
    }

    public function testUnknownReferenceIsAnAddition(): void
    {
        $quote = $this->quote(['A' => 2]);

        $changes = $this->parser->parse($this->body(['A' => 2, 'UNDO' => 3]), $quote);

        $this->assertCount(1, $changes);
        $this->assertChange($changes[0], 'UNDO', 3, null, true);
    }

    public function testRemovalAndAdditionInOneRequest(): void
    {
        $quote = $this->quote(['A' => 2]);

        $changes = $this->parser->parse($this->body(['UNDO' => 1]), $quote);

        $this->assertCount(2, $changes);
        $this->assertChange($changes[0], 'A', 0, 10, false);
        $this->assertChange($changes[1], 'UNDO', 1, null, true);
    }

    public function testDuplicateReferencesOfAnAdditionAreSummed(): void
    {
        $quote = $this->quote(['A' => 1]);
        $body = ['order_lines' => [
            ['reference' => 'A', 'quantity' => 1],
            ['reference' => 'UNDO', 'quantity' => 1],
            ['reference' => 'UNDO', 'quantity' => 2],
        ]];

        $changes = $this->parser->parse($body, $quote);

        $this->assertCount(1, $changes);
        $this->assertChange($changes[0], 'UNDO', 3, null, true);
    }

    /**
     * Same SKU on two quote items (e.g. different custom options): the first one is removed, the lines of the
     * second one (same quantity) are matched by quantity, not by position
     */
    public function testSameSkuOnTwoQuoteItemsRemovingTheFirstOne(): void
    {
        $quote = $this->quoteFromItems([[10, 'A', 1], [11, 'A', 2]]);

        $changes = $this->parser->parse($this->body(['A' => 2]), $quote);

        $this->assertCount(1, $changes);
        $this->assertChange($changes[0], 'A', 0, 10, false);
    }

    public function testSameSkuOnTwoQuoteItemsRemovingTheSecondOne(): void
    {
        $quote = $this->quoteFromItems([[10, 'A', 1], [11, 'A', 2]]);

        $changes = $this->parser->parse($this->body(['A' => 1]), $quote);

        $this->assertCount(1, $changes);
        $this->assertChange($changes[0], 'A', 0, 11, false);
    }

    public function testSameSkuOnTwoQuoteItemsRemovingBoth(): void
    {
        $quote = $this->quoteFromItems([[10, 'A', 1], [11, 'A', 1]]);

        $changes = $this->parser->parse(['order_lines' => []], $quote);

        $this->assertCount(2, $changes);
        $this->assertChange($changes[0], 'A', 0, 10, false);
        $this->assertChange($changes[1], 'A', 0, 11, false);
    }

    public function testSameSkuOnTwoQuoteItemsWithOneQuantityChange(): void
    {
        $quote = $this->quoteFromItems([[10, 'A', 1], [11, 'A', 2]]);
        $body = ['order_lines' => [
            ['reference' => 'A', 'quantity' => 1],
            ['reference' => 'A', 'quantity' => 5],
        ]];

        $changes = $this->parser->parse($body, $quote);

        $this->assertCount(1, $changes);
        $this->assertChange($changes[0], 'A', 5, 11, false);
    }

    public function testSameSkuOnTwoQuoteItemsWithBothLinesUnchanged(): void
    {
        $quote = $this->quoteFromItems([[10, 'A', 1], [11, 'A', 2]]);
        $body = ['order_lines' => [
            ['reference' => 'A', 'quantity' => 2],
            ['reference' => 'A', 'quantity' => 1],
        ]];

        $this->assertSame([], $this->parser->parse($body, $quote));
    }

    /**
     * Documented behaviour: two items with the same SKU and the same quantity and only one line left: it is not
     * possible to tell which item was removed, so the request is refused
     */
    public function testSameSkuAndSameQuantityOnTwoQuoteItemsWithOneLineIsRefused(): void
    {
        $quote = $this->quoteFromItems([[10, 'A', 1], [11, 'A', 1]]);

        $this->expectException(UpdateRefusedException::class);
        $this->parser->parse($this->body(['A' => 1]), $quote);
    }

    /**
     * Both items change their quantity: which line belongs to which item is not known, so it is refused
     */
    public function testSameSkuOnTwoQuoteItemsWithTwoQuantityChangesIsRefused(): void
    {
        $quote = $this->quoteFromItems([[10, 'A', 1], [11, 'A', 2]]);
        $body = ['order_lines' => [
            ['reference' => 'A', 'quantity' => 3],
            ['reference' => 'A', 'quantity' => 4],
        ]];

        $this->expectException(UpdateRefusedException::class);
        $this->parser->parse($body, $quote);
    }

    /**
     * The references of fees or discounts are not recognised specially: the product lookup refuses them later
     */
    public function testUnknownNonProductReferenceBecomesAnAddition(): void
    {
        $quote = $this->quote(['A' => 2]);

        $changes = $this->parser->parse($this->body(['A' => 2, 'shipping_fee' => 1]), $quote);

        $this->assertCount(1, $changes);
        $this->assertChange($changes[0], 'shipping_fee', 1, null, true);
    }

    /**
     * Dynamic bundle: only its children are order lines (each child with the quantity of the bundle)
     */
    public function testDynamicBundleWithUnchangedChildrenIsUntouched(): void
    {
        $quote = $this->quoteWithDynamicBundle();

        $this->assertSame([], $this->parser->parse($this->body(['S' => 1, 'C1' => 2, 'C2' => 2]), $quote));
    }

    public function testQuantityChangeOfASimpleProductLeavesTheDynamicBundleAlone(): void
    {
        $quote = $this->quoteWithDynamicBundle();

        $changes = $this->parser->parse($this->body(['S' => 3, 'C1' => 2, 'C2' => 2]), $quote);

        $this->assertCount(1, $changes);
        $this->assertChange($changes[0], 'S', 3, 10, false);
    }

    public function testRemovingTheSimpleProductLeavesTheDynamicBundleAlone(): void
    {
        $quote = $this->quoteWithDynamicBundle();

        $changes = $this->parser->parse($this->body(['C1' => 2, 'C2' => 2]), $quote);

        $this->assertCount(1, $changes);
        $this->assertChange($changes[0], 'S', 0, 10, false);
    }

    public function testRemovingTheDynamicBundleRemovesTheBundle(): void
    {
        $quote = $this->quoteWithDynamicBundle();

        $changes = $this->parser->parse($this->body(['S' => 1]), $quote);

        $this->assertCount(1, $changes);
        $this->assertChange($changes[0], 'B', 0, 11, false);
    }

    public function testRemovingEverythingRemovesTheDynamicBundleToo(): void
    {
        $quote = $this->quoteWithDynamicBundle();

        $changes = $this->parser->parse(['order_lines' => []], $quote);

        $this->assertCount(2, $changes);
        $this->assertChange($changes[0], 'S', 0, 10, false);
        $this->assertChange($changes[1], 'B', 0, 11, false);
    }

    /**
     * @param array<string, int> $lines
     *
     * @dataProvider partlyChangedDynamicBundleProvider
     */
    #[DataProvider('partlyChangedDynamicBundleProvider')]
    public function testPartlyChangedDynamicBundleIsRefused(array $lines): void
    {
        $quote = $this->quoteWithDynamicBundle();

        $this->expectException(UpdateRefusedException::class);
        $this->parser->parse($this->body($lines), $quote);
    }

    /**
     * @return array
     */
    public static function partlyChangedDynamicBundleProvider(): array
    {
        return [
            'one child quantity changed' => [['S' => 1, 'C1' => 8, 'C2' => 2]],
            'one child line missing' => [['S' => 1, 'C1' => 2]],
            'only the other child is left' => [['S' => 1, 'C2' => 2]],
        ];
    }

    /**
     * Fixed price bundles and configurables are one line with their own SKU
     */
    public function testBundleWithFixedPriceIsOneLine(): void
    {
        $quote = $this->quoteFromItems([[10, 'FIXED', 2, [['C1', 1]], '1']]);

        $this->assertSame([], $this->parser->parse($this->body(['FIXED' => 2]), $quote));

        $changes = $this->parser->parse($this->body(['FIXED' => 3]), $quote);
        $this->assertCount(1, $changes);
        $this->assertChange($changes[0], 'FIXED', 3, 10, false);
    }

    public function testOnlyReferencesOfAdditionsWithQuantityAreReturned(): void
    {
        $quote = $this->quote(['A' => 2]);

        $changes = $this->parser->parse($this->body(['A' => 2, 'UNDO' => 0]), $quote);

        $this->assertSame([], $changes);
    }

    public function testLongSkuIsMatchedWithTheTruncatedReference(): void
    {
        $sku = str_repeat('x', 70);
        $quote = $this->quote([$sku => 2]);

        $this->assertSame([], $this->parser->parse($this->body([substr($sku, 0, 64) => 2]), $quote));
    }

    public function testLongSkuQuantityChangeStillWorks(): void
    {
        $sku = str_repeat('x', 70);
        $quote = $this->quote([$sku => 2]);

        $changes = $this->parser->parse($this->body([substr($sku, 0, 64) => 5]), $quote);

        $this->assertCount(1, $changes);
        $this->assertFalse($changes[0]->isAddition());
        $this->assertSame(5, $changes[0]->getTargetQty());
    }

    public function testAdditionWithAReferenceOf63BytesIsAllowed(): void
    {
        $quote = $this->quote(['A' => 1]);

        $changes = $this->parser->parse($this->body(['A' => 1, str_repeat('y', 63) => 1]), $quote);

        $this->assertCount(1, $changes);
        $this->assertTrue($changes[0]->isAddition());
    }

    public function testAdditionWithAReferenceOf64BytesIsRefused(): void
    {
        $quote = $this->quote(['A' => 1]);

        $this->expectException(UpdateRefusedException::class);
        $this->expectExceptionMessage("This product can't be added back here. Please add it in the shop.");
        $this->parser->parse($this->body(['A' => 1, str_repeat('y', 64) => 1]), $quote);
    }

    public function testAdditionWithAMultibyteReferenceOf64BytesIsRefused(): void
    {
        $quote = $this->quote(['A' => 1]);
        $reference = str_repeat('å', 32);

        $this->expectException(UpdateRefusedException::class);
        $this->parser->parse($this->body(['A' => 1, $reference => 1]), $quote);
    }

    /**
     * @param mixed $body
     *
     * @dataProvider invalidBodyProvider
     */
    #[DataProvider('invalidBodyProvider')]
    public function testInvalidBodyIsRefused($body): void
    {
        $this->expectException(UpdateRefusedException::class);

        $this->parser->parse($body, $this->quote(['A' => 1]));
    }

    /**
     * @return array
     */
    public static function invalidBodyProvider(): array
    {
        return [
            'null (invalid JSON)' => [null],
            'string' => ['order_lines'],
            'empty array' => [[]],
            'order_lines missing' => [['lines' => []]],
            'order_lines is not an array' => [['order_lines' => 'A']],
            'order_lines null' => [['order_lines' => null]],
            'line is not an array' => [['order_lines' => ['A']]],
            'reference missing' => [['order_lines' => [['quantity' => 1]]]],
            'quantity missing' => [['order_lines' => [['reference' => 'A']]]],
            'reference not a string' => [['order_lines' => [['reference' => 5, 'quantity' => 1]]]],
            'quantity as string' => [['order_lines' => [['reference' => 'A', 'quantity' => '1']]]],
            'quantity as float' => [['order_lines' => [['reference' => 'A', 'quantity' => 1.5]]]],
            'quantity null' => [['order_lines' => [['reference' => 'A', 'quantity' => null]]]],
            'negative quantity' => [['order_lines' => [['reference' => 'A', 'quantity' => -1]]]],
            'one valid and one invalid line' => [
                ['order_lines' => [['reference' => 'A', 'quantity' => 1], ['reference' => 'B']]]
            ],
        ];
    }

    /**
     * @param ItemChange $change
     * @param string $reference
     * @param int $qty
     * @param int|null $itemId
     * @param bool $addition
     * @return void
     */
    private function assertChange(ItemChange $change, string $reference, int $qty, ?int $itemId, bool $addition): void
    {
        $this->assertSame($reference, $change->getReference());
        $this->assertSame($qty, $change->getTargetQty());
        $this->assertSame($itemId, $change->getQuoteItemId());
        $this->assertSame($addition, $change->isAddition());
    }

    /**
     * @param array<string, int> $quantities
     * @return array
     */
    private function body(array $quantities): array
    {
        $lines = [];
        foreach ($quantities as $reference => $qty) {
            $lines[] = ['reference' => (string) $reference, 'quantity' => $qty];
        }

        return ['order_lines' => $lines];
    }

    /**
     * Quote with items 10, 11, ... for the given SKU => qty pairs
     *
     * @param array<string, int> $quantities
     * @return Quote
     */
    private function quote(array $quantities): Quote
    {
        $items = [];
        $id = 10;
        foreach ($quantities as $sku => $qty) {
            $items[] = [$id++, (string) $sku, $qty];
        }

        return $this->quoteFromItems($items);
    }

    /**
     * Simple (S, qty 1) and a dynamic bundle (B, qty 2)
     *
     * Bundle quantity 2: C1 per bundle 2, C2 per bundle 1. The order lines carry the bundle quantity (2) for both,
     * the selection quantity is in the unit price.
     *
     * @return Quote
     */
    private function quoteWithDynamicBundle(): Quote
    {
        return $this->quoteFromItems([
            [10, 'S', 1],
            [11, 'B', 2, [['C1', 2], ['C2', 1]], '0']
        ]);
    }

    /**
     * @param array $items list of [item id, sku, qty] or [item id, sku, qty, [[child sku, child qty]], price type]:
     *                     the latter is a bundle product with the price type (0 dynamic, 1 fixed)
     * @return Quote
     */
    private function quoteFromItems(array $items): Quote
    {
        $quoteItems = [];
        foreach ($items as $data) {
            [$id, $sku, $qty] = $data;
            $item = $this->createStub(Item::class);
            $item->method('getItemId')->willReturn($id);
            $item->method('getSku')->willReturn($sku);
            $item->method('getQty')->willReturn($qty);
            if (isset($data[3])) {
                $children = [];
                foreach ($data[3] as [$childSku, $childQty]) {
                    $child = $this->createStub(Item::class);
                    $child->method('getSku')->willReturn($childSku);
                    $child->method('getQty')->willReturn($childQty);
                    $children[] = $child;
                }
                $item->method('getProductType')->willReturn('bundle');
                $item->method('getProduct')->willReturn(new DataObject(['price_type' => $data[4]]));
                $item->method('getChildren')->willReturn($children);
            }
            $quoteItems[] = $item;
        }
        $quote = $this->createStub(Quote::class);
        $quote->method('getAllVisibleItems')->willReturn($quoteItems);

        return $quote;
    }
}
