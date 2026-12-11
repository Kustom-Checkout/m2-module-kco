<?php
/**
 * Copyright © Kustom AB
 *
 * For the full copyright and license information, please view the NOTICE
 * and LICENSE files that were distributed with this source code.
 */
declare(strict_types=1);

namespace Klarna\Kco\Test\Integration\Controller\Api;

use Klarna\Kco\Model\Api\Rest\Service\Checkout as CheckoutApi;
use Klarna\Kco\Model\Checkout\ValidatedMarker;
use Klarna\Logger\Model\Api\Logger as ApiLogger;
use Klarna\AdminSettings\Model\Configurations\Kco\Checkout as CheckoutConfiguration;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Eav\Model\ResourceModel\Entity\Attribute\Option\Collection as OptionCollection;
use Magento\Framework\DataObject;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\ResourceConnection;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteFactory;
use Magento\TestFramework\Quote\Model\GetQuoteByReservedOrderId;
use Magento\TestFramework\TestCase\AbstractController;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * KUSTOM-114: the update_cart callback of the full checkout, for a guest and for a registered customer
 *
 * @covers \Klarna\Kco\Controller\Api\UpdateCart
 * @magentoAppArea frontend
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/quote_setup1_single_simple_product.php
 * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/product_simple_two.php
 */
class UpdateCartTest extends AbstractController
{
    private const KLARNA_ORDER_ID = '123456-1234-1234-1234-1234567890';
    private const SIMPLE = 'simple';
    private const SIMPLE_TWO = 'simple-1';
    private const DYNAMIC_BUNDLE = 'bundle-product-dynamic';
    private const BUNDLE_CHILD = 'simple-4';

    /**
     * Quantity of the selection of a bundle in the buy request (the child quantity per bundle)
     *
     * @var int|null nullable: Magento 2.4.5 nulls every test property after the suite
     */
    private ?int $selectionQty = 1;

    /**
     * Quantity change: 200 and the rebuilt order, the stored quote follows
     *
     * @param bool $guest
     *
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @magentoConfigFixture current_store general/region/state_required ''
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testQuantityChangeAnswers200WithTheRebuiltOrder(bool $guest): void
    {
        $this->prepareQuote($guest, [self::SIMPLE => 1, self::SIMPLE_TWO => 1]);

        $this->dispatchUpdateCart($this->body([self::SIMPLE => 1, self::SIMPLE_TWO => 3]));

        $this->assertSame(200, $this->getResponse()->getHttpResponseCode());
        $body = $this->decodeResponse();
        $this->assertNotEmpty($body['order_lines']);
        $this->assertOrderLinesSumUpToOrderAmount($body);
        $this->assertSame([self::SIMPLE => 1.0, self::SIMPLE_TWO => 3.0], $this->storedQuantities());
        $this->assertContains(self::SIMPLE_TWO, array_column($body['order_lines'], 'reference'));
    }

    /**
     * The success log is best-effort: when it fails after the commit, the answer is still 200 and the change stays
     *
     * @param bool $guest
     *
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @magentoConfigFixture current_store general/region/state_required ''
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testFailingSuccessLogStillAnswers200AndKeepsTheChange(bool $guest): void
    {
        $this->prepareQuote($guest, [self::SIMPLE => 1, self::SIMPLE_TWO => 1]);
        $apiLogger = $this->createStub(ApiLogger::class);
        $apiLogger->method('logCallback')->willThrowException(new \RuntimeException('db gone'));
        $this->_objectManager->addSharedInstance($apiLogger, ApiLogger::class);

        $this->dispatchUpdateCart($this->body([self::SIMPLE => 1, self::SIMPLE_TWO => 3]));

        $this->assertSame(200, $this->getResponse()->getHttpResponseCode());
        $this->assertOrderLinesSumUpToOrderAmount($this->decodeResponse());
        $this->assertSame([self::SIMPLE => 1.0, self::SIMPLE_TWO => 3.0], $this->storedQuantities());
    }

    /**
     * Removal: the missing line is removed, the answer has no line of it
     *
     * @param bool $guest
     *
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @magentoConfigFixture current_store general/region/state_required ''
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testRemovalAnswers200WithoutTheRemovedLine(bool $guest): void
    {
        $this->prepareQuote($guest, [self::SIMPLE => 1, self::SIMPLE_TWO => 1]);

        $this->dispatchUpdateCart($this->body([self::SIMPLE => 1]));

        $this->assertSame(200, $this->getResponse()->getHttpResponseCode());
        $body = $this->decodeResponse();
        $this->assertNotContains(self::SIMPLE_TWO, array_column($body['order_lines'], 'reference'));
        $this->assertOrderLinesSumUpToOrderAmount($body);
        $this->assertSame([self::SIMPLE => 1.0], $this->storedQuantities());
    }

    /**
     * Undo: the line is listed again, the product is added by its SKU
     *
     * @param bool $guest
     *
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @magentoConfigFixture current_store general/region/state_required ''
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testUndoAnswers200WithTheLineBack(bool $guest): void
    {
        $this->prepareQuote($guest, [self::SIMPLE => 1]);

        $this->dispatchUpdateCart($this->body([self::SIMPLE => 1, self::SIMPLE_TWO => 2]));

        $this->assertSame(200, $this->getResponse()->getHttpResponseCode());
        $body = $this->decodeResponse();
        $this->assertContains(self::SIMPLE_TWO, array_column($body['order_lines'], 'reference'));
        $this->assertOrderLinesSumUpToOrderAmount($body);
        $this->assertSame([self::SIMPLE => 1.0, self::SIMPLE_TWO => 2.0], $this->storedQuantities());
    }

    /**
     * Same lines as in the cart: no change, but the order is answered
     *
     * @param bool $guest
     *
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @magentoConfigFixture current_store general/region/state_required ''
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testRequestWithoutChangesAnswers200(bool $guest): void
    {
        $this->prepareQuote($guest, [self::SIMPLE => 1, self::SIMPLE_TWO => 1]);

        $this->dispatchUpdateCart($this->body([self::SIMPLE => 1, self::SIMPLE_TWO => 1]));

        $this->assertSame(200, $this->getResponse()->getHttpResponseCode());
        $this->assertOrderLinesSumUpToOrderAmount($this->decodeResponse());
        $this->assertSame([self::SIMPLE => 1.0, self::SIMPLE_TWO => 1.0], $this->storedQuantities());
    }

    /**
     * Removing the last item is refused with the message of the refusal and the cart stays
     *
     * @param bool $guest
     *
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @magentoConfigFixture current_store general/region/state_required ''
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testRemovingTheLastItemAnswers400WithTheRefusalMessage(bool $guest): void
    {
        $this->prepareQuote($guest, [self::SIMPLE => 1]);
        $this->stubApiLogger();

        $this->dispatchUpdateCart('{"order_lines":[]}');

        $this->assertRefusal('The last item of the cart can not be removed.');
        $this->assertSame([self::SIMPLE => 1.0], $this->storedQuantities());
    }

    /**
     * A quantity above the stock is refused, nothing is stored
     *
     * @param bool $guest
     *
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @magentoConfigFixture current_store general/region/state_required ''
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testQuantityAboveStockAnswers400(bool $guest): void
    {
        $this->prepareQuote($guest, [self::SIMPLE => 1, self::SIMPLE_TWO => 1]);
        $this->stubApiLogger();

        $this->dispatchUpdateCart($this->body([self::SIMPLE => 1000, self::SIMPLE_TWO => 1]));

        $this->assertSame(400, $this->getResponse()->getHttpResponseCode());
        $this->assertSame('approval_failed', $this->decodeResponse()['error_type']);
        $this->assertSame([self::SIMPLE => 1.0, self::SIMPLE_TWO => 1.0], $this->storedQuantities());
    }

    /**
     * An invalid body is refused as such
     *
     * @param bool $guest
     *
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @magentoConfigFixture current_store general/region/state_required ''
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testInvalidBodyAnswers400(bool $guest): void
    {
        $this->prepareQuote($guest, [self::SIMPLE => 1]);

        $this->dispatchUpdateCart('not json');

        $this->assertRefusal('The cart update request is not valid.');
    }

    /**
     * An unknown SKU on Undo is refused, nothing is stored
     *
     * @param bool $guest
     *
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @magentoConfigFixture current_store general/region/state_required ''
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testUndoOfAnUnknownSkuAnswers400(bool $guest): void
    {
        $this->prepareQuote($guest, [self::SIMPLE => 1]);
        $this->stubApiLogger();

        $this->dispatchUpdateCart($this->body([self::SIMPLE => 1, 'does-not-exist' => 1]));

        $this->assertRefusal('The product of the cart line was not found.');
        $this->assertSame([self::SIMPLE => 1.0], $this->storedQuantities());
    }

    /**
     * An unexpected failure is answered with the generic text, never with the internal message
     *
     * @param bool $guest
     *
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @magentoConfigFixture current_store general/region/state_required ''
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testUnexpectedFailureAnswers400WithGenericText(bool $guest): void
    {
        $this->prepareQuote($guest, [self::SIMPLE => 1, self::SIMPLE_TWO => 1]);
        $checkoutConfiguration = $this->createStub(CheckoutConfiguration::class);
        $checkoutConfiguration->method('isUseFullCheckout')
            ->willThrowException(new \RuntimeException('SQLSTATE internal detail'));
        $this->_objectManager->addSharedInstance($checkoutConfiguration, CheckoutConfiguration::class);

        $this->dispatchUpdateCart($this->body([self::SIMPLE => 2, self::SIMPLE_TWO => 1]));

        $this->assertRefusal('The cart could not be updated.');
        $this->assertStringNotContainsString('SQLSTATE', $this->getResponse()->getBody());
    }

    /**
     * An existing Magento order for the Kustom order refuses the change
     *
     * @param bool $guest
     *
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/klarna_order_setup1_single_simple_product.php
     * @magentoConfigFixture current_store general/region/state_required ''
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testExistingMagentoOrderAnswers400(bool $guest): void
    {
        $this->prepareQuote($guest, [self::SIMPLE => 1]);

        $this->dispatchUpdateCart($this->body([self::SIMPLE => 2]));

        $this->assertRefusal('The cart could not be updated.');
        $this->assertSame([self::SIMPLE => 1.0], $this->storedQuantities());
    }

    /**
     * A validate callback younger than 300 seconds locks the cart
     *
     * @param bool $guest
     *
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @magentoConfigFixture current_store general/region/state_required ''
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testRecentValidateMarkerAnswers400(bool $guest): void
    {
        $this->prepareQuote($guest, [self::SIMPLE => 1, self::SIMPLE_TWO => 1]);
        $this->_objectManager->get(ValidatedMarker::class)
            ->update(self::KLARNA_ORDER_ID, gmdate('Y-m-d H:i:s', time() - 30));

        $this->dispatchUpdateCart($this->body([self::SIMPLE => 1]));

        $this->assertRefusal('The cart could not be updated.');
        $this->assertSame([self::SIMPLE => 1.0, self::SIMPLE_TWO => 1.0], $this->storedQuantities());
    }

    /**
     * A validate callback older than the window and a completed checkout at Kustom locks the cart
     *
     * @param bool $guest
     *
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @magentoConfigFixture current_store general/region/state_required ''
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testOldValidateMarkerAndCompletedCheckoutAnswers400(bool $guest): void
    {
        $this->prepareQuote($guest, [self::SIMPLE => 1, self::SIMPLE_TWO => 1]);
        $this->_objectManager->get(ValidatedMarker::class)
            ->update(self::KLARNA_ORDER_ID, gmdate('Y-m-d H:i:s', time() - 900));
        $this->mockCheckoutStatus('checkout_complete');

        $this->dispatchUpdateCart($this->body([self::SIMPLE => 1]));

        $this->assertRefusal('The cart could not be updated.');
        $this->assertSame([self::SIMPLE => 1.0, self::SIMPLE_TWO => 1.0], $this->storedQuantities());
    }

    /**
     * A validate callback older than the window does not lock the cart
     *
     * @param bool $guest
     *
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @magentoConfigFixture current_store general/region/state_required ''
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testOldValidateMarkerAllowsTheChange(bool $guest): void
    {
        $this->prepareQuote($guest, [self::SIMPLE => 1, self::SIMPLE_TWO => 1]);
        $this->_objectManager->get(ValidatedMarker::class)
            ->update(self::KLARNA_ORDER_ID, gmdate('Y-m-d H:i:s', time() - 900));
        $this->mockCheckoutStatus('checkout_incomplete');

        $this->dispatchUpdateCart($this->body([self::SIMPLE => 1]));

        $this->assertSame(200, $this->getResponse()->getHttpResponseCode());
        $this->assertSame([self::SIMPLE => 1.0], $this->storedQuantities());
    }

    /**
     * The old row of a recreated checkout is inactive: its callbacks are refused, the cart stays
     *
     * @param bool $guest
     *
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @magentoConfigFixture current_store general/region/state_required ''
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testInactiveKustomQuoteRowAnswers400(bool $guest): void
    {
        $this->prepareQuote($guest, [self::SIMPLE => 1, self::SIMPLE_TWO => 1]);
        $connection = $this->_objectManager->get(ResourceConnection::class)->getConnection();
        $connection->update(
            $connection->getTableName('klarna_kco_quote'),
            ['is_active' => 0],
            ['klarna_checkout_id = ?' => self::KLARNA_ORDER_ID]
        );

        $this->dispatchUpdateCart($this->body([self::SIMPLE => 3, self::SIMPLE_TWO => 1]));

        $this->assertRefusal('The cart could not be updated.');
        $this->assertSame([self::SIMPLE => 1.0, self::SIMPLE_TWO => 1.0], $this->storedQuantities());
    }

    /**
     * A SKU of more than 64 bytes (multibyte) is cut in bytes in the order lines: quantity change and removal still
     * work, an addition with a reference of 64 bytes is refused and adds nothing
     *
     * @param bool $guest
     *
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @magentoConfigFixture current_store general/region/state_required ''
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testUndoWithACutReferenceIsRefusedButTheCutSkuStillWorks(bool $guest): void
    {
        $longSku = str_repeat('ä', 33);
        $reference = substr($longSku, 0, 64);
        $this->createSimpleProduct($longSku);
        // A different product whose SKU is exactly the cut reference: an undo must never resolve to it
        $this->createSimpleProduct($reference);
        $this->prepareQuote($guest, [self::SIMPLE => 1, $longSku => 1]);

        $this->dispatchUpdateCart($this->body([self::SIMPLE => 1, $reference => 2]));
        $this->assertSame(200, $this->getResponse()->getHttpResponseCode());
        $this->assertSame([self::SIMPLE => 1.0, $longSku => 2.0], $this->storedQuantities());

        $this->getResponse()->clearBody()->setHttpResponseCode(200);
        $this->dispatchUpdateCart($this->body([self::SIMPLE => 1, $reference => 2, str_repeat('z', 64) => 1]));
        $this->assertRefusal("This product can't be added back here. Please add it in the shop.");
        $this->assertSame([self::SIMPLE => 1.0, $longSku => 2.0], $this->storedQuantities());

        // Removing the cut-SKU item still works, then its cut reference is an undo: refused, decoy not added
        $this->getResponse()->clearBody()->setHttpResponseCode(200);
        $this->dispatchUpdateCart($this->body([self::SIMPLE => 1]));
        $this->assertSame(200, $this->getResponse()->getHttpResponseCode());
        $this->assertSame([self::SIMPLE => 1.0], $this->storedQuantities());

        $this->getResponse()->clearBody()->setHttpResponseCode(200);
        $this->dispatchUpdateCart($this->body([self::SIMPLE => 1, $reference => 2]));
        $this->assertRefusal("This product can't be added back here. Please add it in the shop.");
        $this->assertSame([self::SIMPLE => 1.0], $this->storedQuantities());
    }

    /**
     * An unknown Kustom order id is answered with 400
     *
     * @param bool $guest
     *
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @magentoConfigFixture current_store general/region/state_required ''
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testUnknownKustomOrderIdAnswers400(bool $guest): void
    {
        $this->prepareQuote($guest, [self::SIMPLE => 1, self::SIMPLE_TWO => 1]);

        $this->dispatchUpdateCart($this->body([self::SIMPLE => 1]), 'unknown-order-id');

        $this->assertRefusal('The cart could not be updated.');
        $this->assertSame([self::SIMPLE => 1.0, self::SIMPLE_TWO => 1.0], $this->storedQuantities());
    }

    /**
     * With full checkout off the change is refused
     *
     * @param bool $guest
     *
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 0
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store general/region/state_required ''
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testFullCheckoutOffAnswers400(bool $guest): void
    {
        $this->prepareQuote($guest, [self::SIMPLE => 1, self::SIMPLE_TWO => 1]);

        $this->dispatchUpdateCart($this->body([self::SIMPLE => 1]));

        $this->assertRefusal('The cart can not be changed in this checkout.');
        $this->assertSame([self::SIMPLE => 1.0, self::SIMPLE_TWO => 1.0], $this->storedQuantities());
    }

    /**
     * With full checkout off the change is refused even when nothing changes
     *
     * @param bool $guest
     *
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 0
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store general/region/state_required ''
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testFullCheckoutOffAnswers400EvenWithoutChanges(bool $guest): void
    {
        $this->prepareQuote($guest, [self::SIMPLE => 1, self::SIMPLE_TWO => 1]);

        $this->dispatchUpdateCart($this->body([self::SIMPLE => 1, self::SIMPLE_TWO => 1]));

        $this->assertRefusal('The cart can not be changed in this checkout.');
        $this->assertSame([self::SIMPLE => 1.0, self::SIMPLE_TWO => 1.0], $this->storedQuantities());
    }

    /**
     * An unknown reference (like a fee line) is answered with the refusal of the product lookup
     *
     * @param bool $guest
     *
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @magentoConfigFixture current_store general/region/state_required ''
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testUnknownFeeReferenceAnswers400(bool $guest): void
    {
        $this->prepareQuote($guest, [self::SIMPLE => 1]);
        $this->stubApiLogger();

        $this->dispatchUpdateCart($this->body([self::SIMPLE => 1, 'shipping_fee' => 1]));

        $this->assertRefusal('The product of the cart line was not found.');
        $this->assertSame([self::SIMPLE => 1.0], $this->storedQuantities());
    }

    /**
     * Undo above the stock: Magento's message is in the body of the 400, not the generic text
     *
     * @param bool $guest
     *
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @magentoConfigFixture current_store general/region/state_required ''
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testUndoAboveStockAnswers400WithTheMessageOfMagento(bool $guest): void
    {
        $this->prepareQuote($guest, [self::SIMPLE => 1]);
        $this->stubApiLogger();

        $this->dispatchUpdateCart($this->body([self::SIMPLE => 1, self::SIMPLE_TWO => 101]));

        $this->assertSame(400, $this->getResponse()->getHttpResponseCode());
        $text = $this->decodeResponse()['error_text'];
        $this->assertNotSame('', $text);
        $this->assertNotSame('The cart could not be updated.', $text);
        $this->assertSame([self::SIMPLE => 1.0], $this->storedQuantities());
    }

    /**
     * Configurable product: the quantity of the parent line changes and the stored totals follow
     *
     * @param bool $guest
     *
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/quote_setup1_single_simple_product.php
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/product_simple_two.php
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/product_configurable.php
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @magentoConfigFixture current_store general/region/state_required ''
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testConfigurableQuantityChangeAnswers200(bool $guest): void
    {
        $this->prepareQuote($guest, ['configurable' => 1]);
        $reference = array_key_first($this->storedQuantities());
        $subtotalBefore = $this->storedQuote()->getSubtotal();

        $this->dispatchUpdateCart($this->body([$reference => 3]));

        $this->assertSame(200, $this->getResponse()->getHttpResponseCode());
        $this->assertOrderLinesSumUpToOrderAmount($this->decodeResponse());
        $this->assertSame([$reference => 3.0], $this->storedQuantities());
        $this->assertEqualsWithDelta(3 * (float) $subtotalBefore, (float) $this->storedQuote()->getSubtotal(), 0.001);
    }

    /**
     * Dynamic bundle: only its children are order lines. A change of another product leaves the bundle item alone
     *
     * @param bool $guest
     *
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/quote_setup1_single_simple_product.php
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/product_simple_two.php
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/product_bundled_dynamic.php
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @magentoConfigFixture current_store general/region/state_required ''
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testDynamicBundleStaysWhenAnotherProductChanges(bool $guest): void
    {
        $this->prepareQuote($guest, [self::SIMPLE => 1, self::DYNAMIC_BUNDLE => 2]);
        $itemIds = $this->storedItemIds();

        $this->dispatchUpdateCart($this->body([self::SIMPLE => 3, self::BUNDLE_CHILD => 2]));

        $this->assertSame(200, $this->getResponse()->getHttpResponseCode());
        $this->assertOrderLinesSumUpToOrderAmount($this->decodeResponse());
        $this->assertSame([self::DYNAMIC_BUNDLE => 2.0, self::SIMPLE => 3.0], $this->storedQuantities());
        $this->assertSame($itemIds[self::DYNAMIC_BUNDLE], $this->storedItemIds()[self::DYNAMIC_BUNDLE]);
    }

    /**
     * Dynamic bundle: all lines of its children missing removes the bundle
     *
     * @param bool $guest
     *
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/quote_setup1_single_simple_product.php
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/product_simple_two.php
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/product_bundled_dynamic.php
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @magentoConfigFixture current_store general/region/state_required ''
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testDynamicBundleIsRemovedWhenItsChildLinesAreGone(bool $guest): void
    {
        $this->prepareQuote($guest, [self::SIMPLE => 1, self::DYNAMIC_BUNDLE => 1]);

        $this->dispatchUpdateCart($this->body([self::SIMPLE => 1]));

        $this->assertSame(200, $this->getResponse()->getHttpResponseCode());
        $this->assertOrderLinesSumUpToOrderAmount($this->decodeResponse());
        $this->assertSame([self::SIMPLE => 1.0], $this->storedQuantities());
    }

    /**
     * Dynamic bundle: lines as they are in the order are no change at all
     *
     * @param bool $guest
     *
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/quote_setup1_single_simple_product.php
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/product_simple_two.php
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/product_bundled_dynamic.php
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @magentoConfigFixture current_store general/region/state_required ''
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testDynamicBundleWithUnchangedLinesIsNotTouched(bool $guest): void
    {
        $this->prepareQuote($guest, [self::SIMPLE => 1, self::DYNAMIC_BUNDLE => 2]);
        $itemIds = $this->storedItemIds();

        $this->dispatchUpdateCart($this->body([self::SIMPLE => 1, self::BUNDLE_CHILD => 2]));

        $this->assertSame(200, $this->getResponse()->getHttpResponseCode());
        $this->assertSame($itemIds, $this->storedItemIds());
        $this->assertSame([self::DYNAMIC_BUNDLE => 2.0, self::SIMPLE => 1.0], $this->storedQuantities());
    }

    /**
     * Dynamic bundle: a changed child line is refused, nothing is stored
     *
     * @param bool $guest
     *
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/quote_setup1_single_simple_product.php
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/product_simple_two.php
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/product_bundled_dynamic.php
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @magentoConfigFixture current_store general/region/state_required ''
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testPartlyChangedDynamicBundleAnswers400(bool $guest): void
    {
        $this->prepareQuote($guest, [self::SIMPLE => 1, self::DYNAMIC_BUNDLE => 1]);

        $this->dispatchUpdateCart($this->body([self::SIMPLE => 1, self::BUNDLE_CHILD => 5]));

        $this->assertRefusal('The cart update request is ambiguous.');
        $this->assertSame([self::DYNAMIC_BUNDLE => 1.0, self::SIMPLE => 1.0], $this->storedQuantities());
    }

    /**
     * Dynamic bundle with a selection quantity of 2 and a bundle quantity of 2 (child item quantity 2 per bundle): the order
     * lines carry the bundle quantity (2) for the child, the selection quantity is in the unit price
     *
     * @param bool $guest
     *
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/quote_setup1_single_simple_product.php
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/product_simple_two.php
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/product_bundled_dynamic.php
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @magentoConfigFixture current_store general/region/state_required ''
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testDynamicBundleWithSelectionQuantityStaysWhenAnotherProductChanges(bool $guest): void
    {
        $this->selectionQty = 2;
        $this->prepareQuote($guest, [self::SIMPLE => 1, self::DYNAMIC_BUNDLE => 2]);
        $this->assertSame(2.0, $this->storedChildQuantity(self::BUNDLE_CHILD));
        $itemIds = $this->storedItemIds();

        $this->dispatchUpdateCart($this->body([self::SIMPLE => 3, self::BUNDLE_CHILD => 2]));

        $this->assertSame(200, $this->getResponse()->getHttpResponseCode());
        $this->assertSame([self::DYNAMIC_BUNDLE => 2.0, self::SIMPLE => 3.0], $this->storedQuantities());
        $this->assertSame($itemIds[self::DYNAMIC_BUNDLE], $this->storedItemIds()[self::DYNAMIC_BUNDLE]);
    }

    /**
     * Dynamic bundle with a selection quantity of 2: the bundle is removed when its child line is gone
     *
     * @param bool $guest
     *
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/quote_setup1_single_simple_product.php
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/product_simple_two.php
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/product_bundled_dynamic.php
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @magentoConfigFixture current_store general/region/state_required ''
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testDynamicBundleWithSelectionQuantityIsRemovedWhenItsChildLineIsGone(bool $guest): void
    {
        $this->selectionQty = 2;
        $this->prepareQuote($guest, [self::SIMPLE => 1, self::DYNAMIC_BUNDLE => 2]);

        $this->dispatchUpdateCart($this->body([self::SIMPLE => 1]));

        $this->assertSame(200, $this->getResponse()->getHttpResponseCode());
        $this->assertSame([self::SIMPLE => 1.0], $this->storedQuantities());
    }

    /**
     * The callback is POST only
     *
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @magentoConfigFixture current_store general/region/state_required ''
     */
    public function testGetIsNotAllowed(): void
    {
        $this->prepareQuote(true, [self::SIMPLE => 1, self::SIMPLE_TWO => 1]);

        $this->getRequest()->setMethod(Http::METHOD_GET);
        $this->dispatch('kco/api/updateCart/id/' . self::KLARNA_ORDER_ID);

        $this->assertNotSame(200, $this->getResponse()->getHttpResponseCode());
        $this->assertSame([self::SIMPLE => 1.0, self::SIMPLE_TWO => 1.0], $this->storedQuantities());
    }

    /**
     * A visible, salable simple product with the given SKU
     *
     * @param string $sku
     * @return void
     */
    private function createSimpleProduct(string $sku): void
    {
        $product = $this->_objectManager->create(Product::class);
        $product->setTypeId('simple')->setAttributeSetId(4)->setWebsiteIds([1])->setName('Long SKU product')
            ->setSku($sku)->setPrice(10)->setVisibility(4)->setStatus(1)
            ->setUrlKey('long-sku-product-' . hash('sha256', $sku))
            ->setStockData(['use_config_manage_stock' => 1, 'qty' => 100, 'is_qty_decimal' => 0, 'is_in_stock' => 1]);
        $this->_objectManager->get(ProductRepositoryInterface::class)->save($product);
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
     * A refusal inside the transaction of the controller rolls it back. Inside the transaction of the test (database
     * isolation) that rollback is only nested: Magento then marks the connection as rolled back and refuses the next
     * write, which is the klarna_logs row of the refusal. These tests are not about that row, so it is not written.
     *
     * @return void
     */
    private function stubApiLogger(): void
    {
        $this->_objectManager->addSharedInstance($this->createStub(ApiLogger::class), ApiLogger::class);
    }

    /**
     * Kustom answers the order status read of the mutation guard with the given status
     *
     * @param string $status
     * @return void
     */
    private function mockCheckoutStatus(string $status): void
    {
        $checkoutApi = $this->createStub(CheckoutApi::class);
        $checkoutApi->method('getOrder')->willReturn(['status' => $status]);
        $this->_objectManager->addSharedInstance($checkoutApi, CheckoutApi::class);
    }

    /**
     * @param string $message
     * @return void
     */
    private function assertRefusal(string $message): void
    {
        $this->assertSame(400, $this->getResponse()->getHttpResponseCode());
        $this->assertSame(
            ['error_type' => 'approval_failed', 'error_text' => $message],
            $this->decodeResponse()
        );
    }

    /**
     * @param array $body
     * @return void
     */
    private function assertOrderLinesSumUpToOrderAmount(array $body): void
    {
        $this->assertArrayHasKey('order_amount', $body);
        $linesTotal = (int) array_sum(array_column($body['order_lines'], 'total_amount'));
        $this->assertSame((int) $body['order_amount'], $linesTotal);
    }

    /**
     * @return array
     */
    private function decodeResponse(): array
    {
        $body = json_decode($this->getResponse()->getBody(), true);
        $this->assertIsArray($body, 'The answer is no JSON: ' . $this->getResponse()->getBody());

        return $body;
    }

    /**
     * @param array<string, int> $quantities
     * @return string
     */
    private function body(array $quantities): string
    {
        $lines = [];
        foreach ($quantities as $reference => $qty) {
            $lines[] = ['reference' => (string) $reference, 'quantity' => $qty];
        }

        return (string) json_encode(['order_lines' => $lines]);
    }

    /**
     * @param string $body
     * @param string $kustomId
     * @return void
     */
    private function dispatchUpdateCart(string $body, string $kustomId = self::KLARNA_ORDER_ID): void
    {
        $this->getRequest()->setMethod(Http::METHOD_POST);
        $this->getRequest()->setContent($body);
        $this->dispatch('kco/api/updateCart/id/' . $kustomId);
    }

    /**
     * The fixture quote of the fixture customer (or a guest quote) with exactly the given products
     *
     * @param bool $guest
     * @param array<string, int> $quantitiesBySku
     * @return void
     */
    private function prepareQuote(bool $guest, array $quantitiesBySku): void
    {
        /** @var Quote $quote */
        $quote = $this->_objectManager->create(GetQuoteByReservedOrderId::class)->execute('100000001');
        if ($guest) {
            $quote->setCustomerId(null)->setCustomerIsGuest(true)->setCustomerGroupId(0)
                ->setCustomerEmail('guest@example.com');
        }
        foreach ($quote->getAllItems() as $item) {
            $quote->removeItem((int) $item->getItemId());
        }
        $productRepository = $this->_objectManager->get(ProductRepositoryInterface::class);
        foreach ($quantitiesBySku as $sku => $qty) {
            $product = $productRepository->get($sku);
            $quote->addProduct($product, $this->getBuyRequest($product, $qty));
        }
        $quote->getShippingAddress()->setCollectShippingRates(true);
        $quote->setTotalsCollectedFlag(false)->collectTotals();
        $this->_objectManager->get(CartRepositoryInterface::class)->save($quote);
        $this->assertSame($guest, !$quote->getCustomerId());
    }

    /**
     * Configurable and bundle products need their selection in the buy request
     *
     * @param \Magento\Catalog\Api\Data\ProductInterface $product
     * @param int $qty
     * @return int|DataObject
     */
    private function getBuyRequest($product, int $qty)
    {
        if ($product->getTypeId() === 'configurable') {
            $attribute = $this->_objectManager->get(EavConfig::class)
                ->getAttribute(Product::ENTITY, 'test_configurable');
            $option = $this->_objectManager->create(OptionCollection::class)
                ->setAttributeFilter($attribute->getId())->getFirstItem();

            return new DataObject([
                'product' => $product->getId(),
                'qty' => $qty,
                'super_attribute' => [$attribute->getId() => $option->getId()]
            ]);
        }

        if ($product->getTypeId() === 'bundle') {
            $typeInstance = $product->getTypeInstance();
            $selections = $typeInstance->getSelectionsCollection($typeInstance->getOptionsIds($product), $product);
            $bundleOption = [];
            $bundleOptionQty = [];
            foreach ($selections as $selection) {
                $bundleOption[$selection->getOptionId()] = $selection->getSelectionId();
                $bundleOptionQty[$selection->getOptionId()] = $this->selectionQty;
            }

            return new DataObject([
                'product' => $product->getId(),
                'qty' => $qty,
                'bundle_option' => $bundleOption,
                'bundle_option_qty' => $bundleOptionQty
            ]);
        }

        return $qty;
    }

    /**
     * The fixture quote as it is stored
     *
     * @return Quote
     */
    private function storedQuote(): Quote
    {
        $fixtureQuote = $this->_objectManager->create(GetQuoteByReservedOrderId::class)->execute('100000001');
        $stored = $this->_objectManager->create(QuoteFactory::class)->create();
        $stored->load($fixtureQuote->getId());

        return $stored;
    }

    /**
     * Quote item id per sku of the visible items in the database
     *
     * @return array<string, int>
     */
    private function storedItemIds(): array
    {
        $ids = [];
        foreach ($this->storedQuote()->getAllVisibleItems() as $item) {
            $ids[(string) $item->getSku()] = (int) $item->getItemId();
        }
        ksort($ids);

        return $ids;
    }

    /**
     * Quantity of a child item (not visible) in the database
     *
     * @param string $sku
     * @return float
     */
    private function storedChildQuantity(string $sku): float
    {
        foreach ($this->storedQuote()->getAllItems() as $item) {
            if ($item->getParentItemId() && (string) $item->getSku() === $sku) {
                return (float) $item->getQty();
            }
        }

        return 0.0;
    }

    /**
     * Quantity per sku of the visible items in the database
     *
     * @return array<string, float>
     */
    private function storedQuantities(): array
    {
        $fixtureQuote = $this->_objectManager->create(GetQuoteByReservedOrderId::class)->execute('100000001');
        $stored = $this->_objectManager->create(QuoteFactory::class)->create();
        $stored->load($fixtureQuote->getId());
        $quantities = [];
        foreach ($stored->getAllVisibleItems() as $item) {
            $quantities[(string) $item->getSku()] = (float) $item->getQty();
        }
        ksort($quantities);

        return $quantities;
    }
}
