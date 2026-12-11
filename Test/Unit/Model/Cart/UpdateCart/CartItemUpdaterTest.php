<?php
/**
 * Copyright © Kustom AB
 *
 * For the full copyright and license information, please view the NOTICE
 * and LICENSE files that were distributed with this source code.
 */
declare(strict_types=1);

namespace Klarna\Kco\Test\Unit\Model\Cart\UpdateCart;

use Klarna\AdminSettings\Model\Configurations\Kco\Checkout as CheckoutConfiguration;
use Klarna\Kco\Model\Cart\UpdateCart\CartItemUpdater;
use Klarna\Kco\Model\Cart\UpdateCart\ItemChange;
use Klarna\Kco\Model\Cart\UpdateCart\UpdateRefusedException;
use Klarna\Logger\Api\LoggerInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Type\AbstractType;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item;
use Magento\Store\Model\Store;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Klarna\Kco\Model\Cart\UpdateCart\CartItemUpdater
 */
#[AllowMockObjectsWithoutExpectations]
class CartItemUpdaterTest extends TestCase
{
    /**
     * @var CartItemUpdater
     */
    private CartItemUpdater $updater;
    /**
     * @var CartRepositoryInterface|MockObject
     */
    private $cartRepository;
    /**
     * @var CheckoutConfiguration|MockObject
     */
    private $checkoutConfiguration;
    /**
     * @var ProductRepositoryInterface|MockObject
     */
    private $productRepository;
    /**
     * @var Quote|MockObject
     */
    private $quote;

    protected function setUp(): void
    {
        $this->cartRepository = $this->createMock(CartRepositoryInterface::class);
        $this->checkoutConfiguration = $this->createMock(CheckoutConfiguration::class);
        $this->productRepository = $this->createMock(ProductRepositoryInterface::class);

        $store = $this->createMock(Store::class);
        $store->method('getWebsiteId')->willReturn(1);
        $this->quote = $this->createMock(Quote::class);
        $this->quote->method('getIsActive')->willReturn(true);
        $this->quote->method('getStore')->willReturn($store);
        $this->quote->method('getStoreId')->willReturn(1);
        $this->quote->method('getAllVisibleItems')->willReturn([]);

        $this->updater = new CartItemUpdater(
            $this->cartRepository,
            $this->checkoutConfiguration,
            $this->createMock(LoggerInterface::class),
            $this->productRepository
        );
    }

    public function testNotActiveQuoteIsNotAllowed(): void
    {
        $quote = $this->createMock(Quote::class);
        $quote->method('getIsActive')->willReturn(false);

        $this->expectException(UpdateRefusedException::class);
        $this->updater->assertAllowed($quote);
    }

    public function testFullCheckoutOffIsNotAllowed(): void
    {
        $this->checkoutConfiguration->method('isUseFullCheckout')->willReturn(false);

        $this->expectException(UpdateRefusedException::class);
        $this->expectExceptionMessage('The cart can not be changed in this checkout.');
        $this->updater->assertAllowed($this->quote);
    }

    public function testActiveQuoteWithFullCheckoutIsAllowed(): void
    {
        $this->checkoutConfiguration->method('isUseFullCheckout')->willReturn(true);

        $this->updater->assertAllowed($this->quote);
        $this->addToAssertionCount(1);
    }

    /**
     * The stock check of MSI throws a LocalizedException on addProduct: it becomes a refusal with Magento's message
     */
    public function testLocalizedExceptionOfAddProductBecomesARefusalWithItsMessage(): void
    {
        $this->checkoutConfiguration->method('isUseFullCheckout')->willReturn(true);
        $this->productRepository->method('get')->willReturn($this->addableProduct());
        $this->quote->method('addProduct')
            ->willThrowException(new LocalizedException(__('The requested qty is not available')));
        $this->cartRepository->expects($this->never())->method('save');

        try {
            $this->updater->apply($this->quote, [new ItemChange('A', 5)]);
            $this->fail('The change must be refused.');
        } catch (UpdateRefusedException $e) {
            $this->assertSame('The requested qty is not available', $e->getMessage());
        }
    }

    public function testOtherThrowablesOfAddProductAreNotConverted(): void
    {
        $this->checkoutConfiguration->method('isUseFullCheckout')->willReturn(true);
        $this->productRepository->method('get')->willReturn($this->addableProduct());
        $this->quote->method('addProduct')->willThrowException(new \RuntimeException('SQLSTATE detail'));

        $this->expectException(\RuntimeException::class);
        $this->updater->apply($this->quote, [new ItemChange('A', 5)]);
    }

    public function testLocalizedExceptionOfSetQtyBecomesARefusalWithItsMessage(): void
    {
        $this->checkoutConfiguration->method('isUseFullCheckout')->willReturn(true);
        $item = $this->createMock(Item::class);
        $item->method('getItemId')->willReturn(7);
        $item->method('setQty')->willThrowException(new LocalizedException(__('Not enough items for sale')));
        $other = $this->createMock(Item::class);
        $other->method('getItemId')->willReturn(8);
        $quote = $this->createMock(Quote::class);
        $quote->method('getIsActive')->willReturn(true);
        $quote->method('getStore')->willReturn($this->createMock(Store::class));
        $quote->method('getAllVisibleItems')->willReturn([$item, $other]);

        try {
            $this->updater->apply($quote, [new ItemChange('A', 9, 7)]);
            $this->fail('The change must be refused.');
        } catch (UpdateRefusedException $e) {
            $this->assertSame('Not enough items for sale', $e->getMessage());
        }
    }

    /**
     * Undo re-adds by SKU only: a product with options (also optional ones) is refused and never added
     * (a plain product reaches addProduct in the tests above)
     */
    public function testProductWithOptionsIsRefused(): void
    {
        $this->checkoutConfiguration->method('isUseFullCheckout')->willReturn(true);
        $this->productRepository->method('get')->willReturn($this->addableProduct(true));
        $this->quote->expects($this->never())->method('addProduct');
        $this->cartRepository->expects($this->never())->method('save');

        $this->expectException(UpdateRefusedException::class);
        $this->expectExceptionMessage('has options which can not be restored');
        $this->updater->apply($this->quote, [new ItemChange('A', 5)]);
    }

    /**
     * @param bool $hasOptions
     * @return Product|MockObject
     */
    private function addableProduct(bool $hasOptions = false)
    {
        $type = $this->createMock(AbstractType::class);
        $type->method('hasRequiredOptions')->willReturn(false);
        // Only the listed methods are replaced, so the real magic getHasOptions() reads the stubbed getData()
        $product = $this->getMockBuilder(Product::class)
            ->disableOriginalConstructor()
            ->onlyMethods([
                'getTypeId', 'getStatus', 'isVisibleInSiteVisibility', 'getWebsiteIds', 'isSalable',
                'getTypeInstance', 'getData'
            ])
            ->getMock();
        $product->method('getTypeId')->willReturn('simple');
        $product->method('getStatus')->willReturn(Status::STATUS_ENABLED);
        $product->method('isVisibleInSiteVisibility')->willReturn(true);
        $product->method('getWebsiteIds')->willReturn([1]);
        $product->method('isSalable')->willReturn(true);
        $product->method('getTypeInstance')->willReturn($type);
        $product->method('getData')->willReturnCallback(
            static fn ($key = '') => $key === 'has_options' ? (int) $hasOptions : null
        );

        return $product;
    }
}
