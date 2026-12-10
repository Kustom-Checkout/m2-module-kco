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
use PHPUnit\Framework\TestCase;

/**
 * @covers \Klarna\Kco\Model\Cart\UpdateCart\ItemChange
 */
class ItemChangeTest extends TestCase
{
    public function testGettersReturnConstructorValues(): void
    {
        $change = new ItemChange('SKU-1', 3, 15);

        $this->assertSame('SKU-1', $change->getReference());
        $this->assertSame(3, $change->getTargetQty());
        $this->assertSame(15, $change->getQuoteItemId());
        $this->assertFalse($change->isAddition());
    }

    public function testWithoutQuoteItemIdTheChangeIsAnAddition(): void
    {
        $change = new ItemChange('SKU-1', 2);

        $this->assertNull($change->getQuoteItemId());
        $this->assertTrue($change->isAddition());
    }

    public function testZeroQuantityIsAllowedAsRemoval(): void
    {
        $change = new ItemChange('SKU-1', 0, 15);

        $this->assertSame(0, $change->getTargetQty());
        $this->assertFalse($change->isAddition());
    }

    public function testNegativeQuantityIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ItemChange('SKU-1', -1);
    }
}
