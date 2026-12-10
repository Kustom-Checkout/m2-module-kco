<?php
/**
 * Copyright © Kustom AB
 *
 * For the full copyright and license information, please view the NOTICE
 * and LICENSE files that were distributed with this source code.
 */
declare(strict_types=1);

namespace Klarna\Kco\Test\Integration\Model\Cart\UpdateCart;

use Klarna\Kco\Api\QuoteRepositoryInterface as KustomQuoteRepository;
use Klarna\Kco\Model\Cart\UpdateCart\CartItemUpdater;
use Klarna\Kco\Model\Cart\UpdateCart\ItemChange;
use Klarna\Kco\Model\Cart\UpdateCart\UpdateRefusedException;
use Klarna\Kss\Api\ShippingMethodGatewayRepositoryInterface;
use Klarna\Kss\Model\ShippingMethodGatewayFactory;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\CatalogInventory\Api\StockItemRepositoryInterface;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\Customer\Api\AddressRepositoryInterface;
use Magento\Customer\Api\Data\AddressInterfaceFactory;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\ObjectManagerInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteFactory;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Real quotes in the database (fixture quote with the product `simple`, a second product `simple-1`), real
 * Magento stock validation and totals. Every case runs for a guest quote and for a customer-assigned quote.
 *
 * @covers \Klarna\Kco\Model\Cart\UpdateCart\CartItemUpdater
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/quote_setup1_single_simple_product.php
 * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/product_simple_two.php
 * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/product_virtual.php
 * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/product_configurable.php
 */
class CartItemUpdaterTest extends TestCase
{
    private const CHECKOUT_ID = '123456-1234-1234-1234-1234567890';
    private const SIMPLE = 'simple';
    private const SIMPLE_TWO = 'simple-1';
    private const VIRTUAL = 'virtual-product';

    /**
     * @var ObjectManagerInterface
     */
    private $objectManager;

    /**
     * @var CartItemUpdater
     */
    private $updater;

    /**
     * @var CartRepositoryInterface
     */
    private $cartRepository;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        $this->objectManager = Bootstrap::getObjectManager();
        $this->updater = $this->objectManager->create(CartItemUpdater::class);
        $this->cartRepository = $this->objectManager->get(CartRepositoryInterface::class);
    }

    /**
     * Quantity up and down, the totals follow and the result is stored
     *
     * @param bool $guest
     *
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testQuantityUpAndDown(bool $guest): void
    {
        $quote = $this->createQuote($guest, [self::SIMPLE => 1, self::SIMPLE_TWO => 1]);
        $totalBefore = (float) $quote->getGrandTotal();

        $this->updater->apply($quote, [$this->change($quote, self::SIMPLE_TWO, 3)]);

        $this->assertSame([self::SIMPLE => 1.0, self::SIMPLE_TWO => 3.0], $this->storedQuantities($quote));
        $this->assertGreaterThan($totalBefore, (float) $this->loadStoredQuote($quote)->getGrandTotal());

        $this->updater->apply($quote, [$this->change($quote, self::SIMPLE_TWO, 1)]);

        $this->assertSame([self::SIMPLE => 1.0, self::SIMPLE_TWO => 1.0], $this->storedQuantities($quote));
        $this->assertEqualsWithDelta($totalBefore, (float) $this->loadStoredQuote($quote)->getGrandTotal(), 0.001);
    }

    /**
     * Removal of one item, the other one stays
     *
     * @param bool $guest
     *
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testRemoval(bool $guest): void
    {
        $quote = $this->createQuote($guest, [self::SIMPLE => 1, self::SIMPLE_TWO => 1]);
        $totalBefore = (float) $quote->getGrandTotal();

        $this->updater->apply($quote, [$this->change($quote, self::SIMPLE_TWO, 0)]);

        $this->assertSame([self::SIMPLE => 1.0], $this->storedQuantities($quote));
        $this->assertLessThan($totalBefore, (float) $this->loadStoredQuote($quote)->getGrandTotal());
    }

    /**
     * Callbacks can arrive twice: the same change with the id of an item which is gone is refused and nothing is
     * stored. (The request parser never creates it again: the item is not in the cart anymore, so there is no diff.)
     *
     * @param bool $guest
     *
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testRepeatedRemovalOfAnItemWhichIsGoneIsRefused(bool $guest): void
    {
        $quote = $this->createQuote($guest, [self::SIMPLE => 1, self::SIMPLE_TWO => 1]);
        $removal = $this->change($quote, self::SIMPLE_TWO, 0);
        $this->updater->apply($quote, [$removal]);
        $totalAfterFirst = (float) $this->loadStoredQuote($quote)->getGrandTotal();

        $quote = $this->reloadQuote($quote);
        $message = $this->assertRefusedAndStoredQuantitiesUnchanged($quote, [$removal]);

        $this->assertSame('The cart line was not found.', $message);
        $this->assertSame([self::SIMPLE => 1.0], $this->storedQuantities($quote));
        $this->assertEqualsWithDelta($totalAfterFirst, (float) $this->loadStoredQuote($quote)->getGrandTotal(), 0.001);
    }

    /**
     * Undo: the removed product comes back by its SKU with the old quantity
     *
     * @param bool $guest
     *
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testUndoReAddsTheRemovedProductBySku(bool $guest): void
    {
        $quote = $this->createQuote($guest, [self::SIMPLE => 1, self::SIMPLE_TWO => 2]);
        $totalBefore = (float) $quote->getGrandTotal();
        $this->updater->apply($quote, [$this->change($quote, self::SIMPLE_TWO, 0)]);
        $this->assertSame([self::SIMPLE => 1.0], $this->storedQuantities($quote));

        // The Undo is a second callback: the quote is loaded again
        $quote = $this->reloadQuote($quote);
        $this->updater->apply($quote, [new ItemChange(self::SIMPLE_TWO, 2)]);

        $this->assertSame([self::SIMPLE => 1.0, self::SIMPLE_TWO => 2.0], $this->storedQuantities($quote));
        $this->assertEqualsWithDelta($totalBefore, (float) $this->loadStoredQuote($quote)->getGrandTotal(), 0.001);
    }

    /**
     * Removal and Undo of another product in the same request keep the cart filled
     *
     * @param bool $guest
     *
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testRemovingTheOnlyItemIsAllowedWhenAnotherProductIsAddedInTheSameRequest(bool $guest): void
    {
        $quote = $this->createQuote($guest, [self::SIMPLE => 1]);

        $this->updater->apply($quote, [
            $this->change($quote, self::SIMPLE, 0),
            new ItemChange(self::SIMPLE_TWO, 1)
        ]);

        $this->assertSame([self::SIMPLE_TWO => 1.0], $this->storedQuantities($quote));
        $this->assertStoredTotalsAreCurrent($quote);
    }

    /**
     * A product which can not be bought is refused on Undo, nothing is stored
     *
     * @param bool $guest
     * @param string $case
     * @param string $sku
     *
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @dataProvider unavailableProductProvider
     */
    #[DataProvider('unavailableProductProvider')]
    public function testUndoOfAnUnavailableProductIsRefused(bool $guest, string $case, string $sku): void
    {
        $quote = $this->createQuote($guest, [self::SIMPLE => 1]);
        $this->makeUnavailable(self::SIMPLE_TWO, $case);

        $this->assertRefusedAndStoredQuantitiesUnchanged($quote, [new ItemChange($sku, 1)]);
    }

    /**
     * Undo of a quantity above the stock is refused with the message of Magento
     *
     * @param bool $guest
     *
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testUndoAboveStockIsRefused(bool $guest): void
    {
        $quote = $this->createQuote($guest, [self::SIMPLE => 1]);

        $message = $this->assertRefusedAndStoredQuantitiesUnchanged($quote, [new ItemChange(self::SIMPLE_TWO, 101)]);

        $this->assertNotSame('', $message);
    }

    /**
     * A removal which is refused later (stock) does not touch anything when an addition fails first: all or nothing
     *
     * @param bool $guest
     *
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testNothingIsStoredWhenOneOfSeveralChangesIsRefused(bool $guest): void
    {
        $quote = $this->createQuote($guest, [self::SIMPLE => 1, self::SIMPLE_TWO => 1]);

        $this->assertRefusedAndStoredQuantitiesUnchanged($quote, [
            $this->change($quote, self::SIMPLE_TWO, 3),
            $this->change($quote, self::SIMPLE, 101)
        ]);
    }

    /**
     * The last visible item can not be removed, the stored quote stays as it was
     *
     * @param bool $guest
     *
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testRemovingTheLastItemIsRefused(bool $guest): void
    {
        $quote = $this->createQuote($guest, [self::SIMPLE => 1]);

        $this->assertRefusedAndStoredQuantitiesUnchanged($quote, [$this->change($quote, self::SIMPLE, 0)]);
    }

    /**
     * A quantity above the stock is refused with the message of Magento, the stored quote stays as it was
     *
     * @param bool $guest
     *
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testQuantityAboveStockIsRefused(bool $guest): void
    {
        $quote = $this->createQuote($guest, [self::SIMPLE => 1, self::SIMPLE_TWO => 1]);

        $message = $this->assertRefusedAndStoredQuantitiesUnchanged($quote, [$this->change($quote, self::SIMPLE, 101)]);

        $this->assertNotSame('', $message);
    }

    /**
     * Min and max sale qty and qty increments of Magento decide, for both customer types
     *
     * @param bool $guest
     * @param array $stockSettings
     * @param int $targetQty
     * @param bool $refused
     *
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @dataProvider stockRuleProvider
     */
    #[DataProvider('stockRuleProvider')]
    public function testStockRules(bool $guest, array $stockSettings, int $targetQty, bool $refused): void
    {
        // The cart line exists before the rule applies: Magento 2.4.5 enforces increments in addProduct
        $quote = $this->createQuote($guest, [self::SIMPLE => 2, self::SIMPLE_TWO => 1]);
        $this->setStockRules(self::SIMPLE, $stockSettings);
        $change = [$this->change($quote, self::SIMPLE, $targetQty)];

        if ($refused) {
            $this->assertRefusedAndStoredQuantitiesUnchanged($quote, $change);
            return;
        }

        $this->updater->apply($quote, $change);
        $this->assertSame((float) $targetQty, $this->storedQuantities($quote)[self::SIMPLE]);
    }

    /**
     * Removing the physical item of a mixed cart leaves a virtual quote
     *
     * @param bool $guest
     *
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testMixedCartBecomesVirtualAfterRemovingThePhysicalItem(bool $guest): void
    {
        $quote = $this->createQuote($guest, [self::SIMPLE => 1, self::VIRTUAL => 1]);
        $this->assertFalse($quote->isVirtual());

        $this->updater->apply($quote, [$this->change($quote, self::SIMPLE, 0)]);

        $stored = $this->loadStoredQuote($quote);
        $this->assertTrue($stored->isVirtual());
        $this->assertSame([self::VIRTUAL => 1.0], $this->storedQuantities($quote));
    }

    /**
     * A virtual-only cart can change the quantity without any shipping
     *
     * @param bool $guest
     *
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testVirtualOnlyQuantityChange(bool $guest): void
    {
        $quote = $this->createQuote($guest, [self::VIRTUAL => 1]);
        $this->assertTrue($quote->isVirtual());

        $this->updater->apply($quote, [$this->change($quote, self::VIRTUAL, 3)]);

        $this->assertSame([self::VIRTUAL => 3.0], $this->storedQuantities($quote));
        $this->assertTrue($this->loadStoredQuote($quote)->isVirtual());
    }

    /**
     * Full checkout means Kustom handles the shipping (KSS): the method on the quote is the one Kustom selected, it is
     * kept and its amount follows the new cart
     *
     * @param bool $guest
     *
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testFlatrateShippingMethodIsKeptAndItsAmountRecalculated(bool $guest): void
    {
        $quote = $this->createQuote($guest, [self::SIMPLE_TWO => 5]);
        $quote->getShippingAddress()->setShippingMethod('flatrate_flatrate')->setCollectShippingRates(true);
        $quote->setTotalsCollectedFlag(false)->collectTotals();
        $this->cartRepository->save($quote);
        $amountBefore = (float) $quote->getShippingAddress()->getShippingAmount();
        $this->assertGreaterThan(0.0, $amountBefore);
        $quote = $this->reloadQuote($quote);

        $this->updater->apply($quote, [$this->change($quote, self::SIMPLE_TWO, 1)]);

        $stored = $this->loadStoredQuote($quote)->getShippingAddress();
        $this->assertSame('flatrate_flatrate', $stored->getShippingMethod());
        $this->assertGreaterThan(0.0, (float) $stored->getShippingAmount());
        $this->assertLessThan($amountBefore, (float) $stored->getShippingAmount());
    }

    /**
     * The KSS gateway carrier (the rate stored with the Kustom shipping gateway row) keeps method and amount
     *
     * @param bool $guest
     *
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @magentoConfigFixture current_store payment/klarna_kss/enabled 1
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testKssGatewayShippingMethodAndAmountStayUnchanged(bool $guest): void
    {
        $gateway = $this->objectManager->create(ShippingMethodGatewayFactory::class)->create();
        $gateway->setKlarnaSessionId(self::CHECKOUT_ID);
        $gateway->setIsActive(true);
        $gateway->setShippingMethodId('kss-delivery-1');
        $gateway->setName('KSS delivery');
        $gateway->setShippingAmount(7.5);
        $gateway->setTaxAmount(0);
        $gateway->setTaxRate(0);
        $gateway->setPickUpPointFlag(false);
        $gateway->setPickUpPointName('');
        $this->objectManager->get(ShippingMethodGatewayRepositoryInterface::class)->save($gateway);

        $quote = $this->createQuote($guest, [self::SIMPLE_TWO => 5]);
        $quote->getShippingAddress()->setShippingMethod('klarna_shipping_method_gateway')
            ->setCollectShippingRates(true);
        $quote->setTotalsCollectedFlag(false)->collectTotals();
        $this->cartRepository->save($quote);
        $this->assertSame(7.5, (float) $quote->getShippingAddress()->getShippingAmount());
        $quote = $this->reloadQuote($quote);

        $this->updater->apply($quote, [$this->change($quote, self::SIMPLE_TWO, 1)]);

        $stored = $this->loadStoredQuote($quote)->getShippingAddress();
        $this->assertSame('klarna_shipping_method_gateway', $stored->getShippingMethod());
        $this->assertSame(7.5, (float) $stored->getShippingAmount());
    }

    /**
     * A logged-in customer keeps the saved address (or the typed one, which has no id) of the quote
     *
     * @param bool $savedAddress
     *
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @dataProvider savedAddressProvider
     */
    #[DataProvider('savedAddressProvider')]
    public function testLoggedInCustomerAddressIdIsKept(bool $savedAddress): void
    {
        $quote = $this->createQuote(false, [self::SIMPLE => 1, self::SIMPLE_TWO => 1]);
        $addressId = $savedAddress ? $this->createCustomerAddress((int) $quote->getCustomerId()) : null;
        $quote->getShippingAddress()->setCustomerAddressId($addressId);
        $this->cartRepository->save($quote);

        $this->updater->apply($quote, [$this->change($quote, self::SIMPLE_TWO, 2)]);

        $storedAddress = $this->loadStoredQuote($quote)->getShippingAddress();
        $this->assertSame($addressId, $storedAddress->getCustomerAddressId() === null
            ? null
            : (int) $storedAddress->getCustomerAddressId());
    }

    /**
     * The customer group of the quote decides the tier price: a logged-in customer does not get the guest price
     *
     * @param bool $guest
     *
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testTierPriceOfTheCustomerGroupIsUsed(bool $guest): void
    {
        $quote = $this->createQuote($guest, [self::SIMPLE => 1, self::SIMPLE_TWO => 1]);

        $this->updater->apply($quote, [$this->change($quote, self::SIMPLE, 3)]);

        $rowTotal = 0.0;
        foreach ($this->loadStoredQuote($quote)->getAllVisibleItems() as $item) {
            if ($item->getSku() === self::SIMPLE) {
                $rowTotal = (float) $item->getBaseRowTotal();
            }
        }
        // Tier prices of the fixture product for 3 pieces: not logged in 5.00 each, all groups 8.00 (from 2 pieces)
        $this->assertEqualsWithDelta($guest ? 15.0 : 24.0, $rowTotal, 0.001);
    }

    /**
     * With full checkout off for the store a cart change is refused
     *
     * @param bool $guest
     *
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 0
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testRefusedWhenFullCheckoutIsOff(bool $guest): void
    {
        $quote = $this->createQuote($guest, [self::SIMPLE => 1, self::SIMPLE_TWO => 1]);

        $this->assertRefusedAndStoredQuantitiesUnchanged($quote, [$this->change($quote, self::SIMPLE_TWO, 2)]);
    }

    /**
     * An inactive quote (already converted or closed) is refused
     *
     * @param bool $guest
     *
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testRefusedWhenQuoteIsInactive(bool $guest): void
    {
        $quote = $this->createQuote($guest, [self::SIMPLE => 1, self::SIMPLE_TWO => 1]);
        $quote->setIsActive(false);

        $this->expectException(UpdateRefusedException::class);
        $this->updater->apply($quote, [$this->change($quote, self::SIMPLE_TWO, 2)]);
    }

    /**
     * An empty change list changes nothing
     *
     * @param bool $guest
     *
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testEmptyChangeListChangesNothing(bool $guest): void
    {
        $quote = $this->createQuote($guest, [self::SIMPLE => 1]);

        $this->updater->apply($quote, []);

        $this->assertSame([self::SIMPLE => 1.0], $this->storedQuantities($quote));
    }

    /**
     * A SKU which does not exist can not be added
     *
     * @param bool $guest
     *
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testUnknownSkuIsRefused(bool $guest): void
    {
        $quote = $this->createQuote($guest, [self::SIMPLE => 1]);

        $message = $this->assertRefusedAndStoredQuantitiesUnchanged($quote, [new ItemChange('does-not-exist', 2)]);

        $this->assertSame('The product of the cart line was not found.', $message);
    }

    /**
     * A quote item id which is not in the cart is refused
     *
     * @param bool $guest
     *
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testUnknownQuoteItemIdIsRefused(bool $guest): void
    {
        $quote = $this->createQuote($guest, [self::SIMPLE => 1]);

        $message = $this->assertRefusedAndStoredQuantitiesUnchanged($quote, [new ItemChange(self::SIMPLE, 2, 999999)]);

        $this->assertSame('The cart line was not found.', $message);
    }

    /**
     * @return array
     */
    public static function customerTypeProvider(): array
    {
        return [
            'guest' => [true],
            'logged-in customer' => [false],
        ];
    }

    /**
     * Unavailable products, for both customer types: [guest, case, sku]
     *
     * @return array
     */
    public static function unavailableProductProvider(): array
    {
        $cases = [
            'disabled' => ['disabled', self::SIMPLE_TWO],
            'not visible individually' => ['not_visible', self::SIMPLE_TWO],
            'not in the website' => ['no_website', self::SIMPLE_TWO],
            'out of stock' => ['out_of_stock', self::SIMPLE_TWO],
            'required custom option' => ['required_option', self::SIMPLE_TWO],
            'optional custom option' => ['optional_option', self::SIMPLE_TWO],
            'configurable product' => ['none', 'configurable'],
        ];

        $result = [];
        foreach ($cases as $name => [$case, $sku]) {
            $result['guest: ' . $name] = [true, $case, $sku];
            $result['logged-in: ' . $name] = [false, $case, $sku];
        }

        return $result;
    }

    /**
     * @return array
     */
    public static function savedAddressProvider(): array
    {
        return [
            'saved address (customer_address_id)' => [true],
            'new address typed in the checkout' => [false],
        ];
    }

    /**
     * Every rule for both customer types: [guest, stock settings, target qty, refused]
     *
     * @return array
     */
    public static function stockRuleProvider(): array
    {
        $rules = [
            'max sale qty 5, 5 is allowed' => [['max_sale_qty' => 5], 5, false],
            'max sale qty 5, 6 is refused' => [['max_sale_qty' => 5], 6, true],
            'min sale qty 2, 3 is allowed' => [['min_sale_qty' => 2], 3, false],
            'min sale qty 2, 1 is refused' => [['min_sale_qty' => 2], 1, true],
            'increments of 2, 4 is allowed' => [['qty_increments' => 2], 4, false],
            'increments of 2, 3 is refused' => [['qty_increments' => 2], 3, true],
        ];

        $cases = [];
        foreach ($rules as $name => [$settings, $qty, $refused]) {
            $cases['guest: ' . $name] = [true, $settings, $qty, $refused];
            $cases['logged-in: ' . $name] = [false, $settings, $qty, $refused];
        }

        return $cases;
    }

    /**
     * The stored totals are the ones a fresh collection gives (nothing stale after removing and adding in one request)
     *
     * @param Quote $quote
     * @return void
     */
    private function assertStoredTotalsAreCurrent(Quote $quote): void
    {
        $stored = $this->loadStoredQuote($quote);
        $storedSubtotal = (float) $stored->getSubtotal();
        $stored->getShippingAddress()->setCollectShippingRates(true);
        $stored->setTotalsCollectedFlag(false)->collectTotals();

        $this->assertEqualsWithDelta((float) $stored->getSubtotal(), $storedSubtotal, 0.001);
    }

    /**
     * Change for the visible quote item with the sku (its id is what the request parser puts into the change)
     *
     * @param Quote $quote
     * @param string $sku
     * @param int $qty
     * @return ItemChange
     */
    private function change(Quote $quote, string $sku, int $qty): ItemChange
    {
        foreach ($quote->getAllVisibleItems() as $item) {
            if ($item->getSku() === $sku) {
                return new ItemChange($sku, $qty, (int) $item->getItemId());
            }
        }

        $this->fail('The quote has no item ' . $sku);
    }

    /**
     * Makes the product unsellable in the way of the case (database changes are rolled back by the isolation)
     *
     * @param string $sku
     * @param string $case
     * @return void
     */
    private function makeUnavailable(string $sku, string $case): void
    {
        $productRepository = $this->objectManager->get(ProductRepositoryInterface::class);
        $product = $productRepository->get($sku, true, null, true);
        switch ($case) {
            case 'disabled':
                $product->setStatus(Status::STATUS_DISABLED);
                break;
            case 'not_visible':
                $product->setVisibility(Visibility::VISIBILITY_NOT_VISIBLE);
                break;
            case 'no_website':
                $product->setWebsiteIds([]);
                break;
            case 'out_of_stock':
                $stockItem = $this->objectManager->get(StockRegistryInterface::class)->getStockItemBySku($sku);
                $stockItem->setIsInStock(false);
                $this->objectManager->get(StockItemRepositoryInterface::class)->save($stockItem);
                return;
            case 'required_option':
                $resource = $this->objectManager->get(ResourceConnection::class);
                $resource->getConnection()->update(
                    $resource->getTableName('catalog_product_entity'),
                    ['required_options' => 1],
                    ['entity_id = ?' => $product->getId()]
                );
                return;
            case 'optional_option':
                $resource = $this->objectManager->get(ResourceConnection::class);
                $resource->getConnection()->update(
                    $resource->getTableName('catalog_product_entity'),
                    ['has_options' => 1, 'required_options' => 0],
                    ['entity_id = ?' => $product->getId()]
                );
                return;
            default:
                return;
        }
        $productRepository->save($product);
    }

    /**
     * Applying the changes must be refused and nothing of it may be stored
     *
     * @param Quote $quote
     * @param ItemChange[] $changes
     * @return string the refusal message
     */
    private function assertRefusedAndStoredQuantitiesUnchanged(Quote $quote, array $changes): string
    {
        $before = $this->storedQuantities($quote);
        $message = '';
        try {
            $this->updater->apply($quote, $changes);
            $this->fail('The change must be refused.');
        } catch (LocalizedException $e) {
            // Magento's own refusal (stock validation of an addition) is a LocalizedException, ours a subclass
            $message = $e->getMessage();
        }

        $this->assertSame($before, $this->storedQuantities($quote));

        return $message;
    }

    /**
     * Building the quote of the fixture for a guest or the fixture customer, with exactly the given products
     *
     * @param bool $guest
     * @param array<string, int> $quantitiesBySku
     * @return Quote
     */
    private function createQuote(bool $guest, array $quantitiesBySku): Quote
    {
        $kustomQuote = $this->objectManager->get(KustomQuoteRepository::class)->getByCheckoutId(self::CHECKOUT_ID);
        /** @var Quote $quote */
        $quote = $this->cartRepository->get($kustomQuote->getQuoteId());

        if ($guest) {
            $quote->setCustomerId(null)->setCustomerIsGuest(true)->setCustomerGroupId(0);
        }

        foreach ($quote->getAllItems() as $item) {
            $quote->removeItem((int) $item->getItemId());
        }
        $productRepository = $this->objectManager->get(ProductRepositoryInterface::class);
        foreach ($quantitiesBySku as $sku => $qty) {
            $quote->addProduct($productRepository->get($sku), $qty);
        }

        $quote->getShippingAddress()->setCollectShippingRates(true);
        $quote->setTotalsCollectedFlag(false)->collectTotals();
        $this->cartRepository->save($quote);

        $this->assertSame($guest, !$quote->getCustomerId());

        // Like the callback: a quote loaded from the database, without the state of the setup above
        return $this->reloadQuote($quote);
    }

    /**
     * The quote as the next callback gets it: loaded by a repository without cache
     *
     * @param Quote $quote
     * @return Quote
     */
    private function reloadQuote(Quote $quote): Quote
    {
        /** @var Quote $fresh */
        $fresh = $this->objectManager->create(CartRepositoryInterface::class)->get($quote->getId());
        $this->assertNotSame($quote, $fresh);

        return $fresh;
    }

    /**
     * Reading the quote again from the database, not from the identity map
     *
     * @param Quote $quote
     * @return Quote
     */
    private function loadStoredQuote(Quote $quote): Quote
    {
        $stored = $this->objectManager->create(QuoteFactory::class)->create();
        $stored->load($quote->getId());

        return $stored;
    }

    /**
     * Quantity per sku of the visible items stored in the database
     *
     * @param Quote $quote
     * @return array<string, float>
     */
    private function storedQuantities(Quote $quote): array
    {
        $quantities = [];
        foreach ($this->loadStoredQuote($quote)->getAllVisibleItems() as $item) {
            $quantities[(string) $item->getSku()] = (float) $item->getQty();
        }
        ksort($quantities);

        return $quantities;
    }

    /**
     * Setting min/max sale qty or qty increments for a product, independent of the store configuration
     *
     * @param string $sku
     * @param array $settings
     * @return void
     */
    private function setStockRules(string $sku, array $settings): void
    {
        $stockItem = $this->objectManager->get(StockRegistryInterface::class)->getStockItemBySku($sku);

        if (isset($settings['max_sale_qty'])) {
            $stockItem->setUseConfigMaxSaleQty(false)->setMaxSaleQty($settings['max_sale_qty']);
        }
        if (isset($settings['min_sale_qty'])) {
            $stockItem->setUseConfigMinSaleQty(0)->setMinSaleQty($settings['min_sale_qty']);
        }
        if (isset($settings['qty_increments'])) {
            $stockItem->setUseConfigEnableQtyInc(false)->setEnableQtyIncrements(true)
                ->setUseConfigQtyIncrements(false)->setQtyIncrements($settings['qty_increments']);
        }

        $this->objectManager->get(StockItemRepositoryInterface::class)->save($stockItem);
    }

    /**
     * Creating a saved address of the customer
     *
     * @param int $customerId
     * @return int
     */
    private function createCustomerAddress(int $customerId): int
    {
        $address = $this->objectManager->get(AddressInterfaceFactory::class)->create();
        $address->setCustomerId($customerId)
            ->setFirstname('John')
            ->setLastname('Smith')
            ->setStreet(['Green str, 67'])
            ->setCity('CityM')
            ->setPostcode('36104')
            ->setCountryId('US')
            ->setRegionId(12)
            ->setTelephone('3468676');

        return (int) $this->objectManager->get(AddressRepositoryInterface::class)->save($address)->getId();
    }
}
