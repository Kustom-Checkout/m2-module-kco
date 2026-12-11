<?php
/**
 * Copyright © Kustom AB
 *
 * For the full copyright and license information, please view the NOTICE
 * and LICENSE files that were distributed with this source code.
 */
declare(strict_types=1);

namespace Klarna\Kco\Test\Integration\Controller\Api;

use Klarna\Kco\Api\RecurringResolverInterface;
use Klarna\Kco\Model\Checkout\Kco\Initializer as KcoInitializer;
use Klarna\Kco\Model\Checkout\Kco\Session;
use Klarna\Kco\Model\Checkout\ValidatedMarker;
use Klarna\Kco\Model\Quote as KustomQuote;
use Klarna\Kco\Model\Recurring\CompositeResolver;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Registry;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteFactory;
use Magento\Tax\Model\Calculation\Rate;
use Magento\Tax\Model\Calculation\Rule;
use Magento\TestFramework\Helper\Bootstrap;
use Magento\TestFramework\Workaround\Override\Fixture\Resolver;
use Magento\TestFramework\Quote\Model\GetQuoteByReservedOrderId;
use Magento\TestFramework\TestCase\AbstractController;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * KUSTOM-114: the rollback of the update_cart callback, for a guest and for a registered customer
 *
 * Database isolation is disabled on purpose: with it the test runs inside a transaction and the rollback of the
 * controller is only nested, so it would not undo anything and nothing would be proved. The quote fixture of the base
 * module is used through createQuoteFixture() with an own rollback: the rollback script of the base module deletes
 * the tax rate before its rule (refused by Magento) and never removes the fixture customer.
 *
 * @covers \Klarna\Kco\Controller\Api\UpdateCart
 * @magentoAppArea frontend
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 */
class UpdateCartRollbackTest extends AbstractController
{
    private const KLARNA_ORDER_ID = '123456-1234-1234-1234-1234567890';
    private const FIXTURE_CUSTOMER_EMAIL = 'sdfds@sdfsd.de';
    private const SIMPLE = 'simple';
    private const VIRTUAL = 'virtual-product';
    private const CART_SIMPLE = 'simple only';
    private const CART_VIRTUAL = 'virtual only';
    private const CART_MIXED = 'simple and virtual';

    /**
     * The answer can not be built after the cart was saved: 400 with the generic text, the cart is as before and the
     * failure is logged after the rollback (so the log row survives it)
     *
     * @param bool $guest
     * @param string $cart
     *
     * @magentoDataFixture createQuoteFixture
     * @magentoDataFixture createVirtualProductFixture
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @magentoConfigFixture current_store general/region/state_required ''
     * @dataProvider cartShapeProvider
     */
    #[DataProvider('cartShapeProvider')]
    public function testResponseBuildFailureRollsTheCartBack(bool $guest, string $cart): void
    {
        $this->prepareQuote($guest, $cart);
        $sku = $cart === self::CART_VIRTUAL ? self::VIRTUAL : self::SIMPLE;
        $logRowsBefore = $this->logRows();
        $this->stubInitializer(function (): array {
            throw new \RuntimeException('SQLSTATE internal detail');
        });

        $this->dispatchUpdateCart($this->body(3, $sku));

        $this->assertRefusal('The cart could not be updated.');
        $this->assertStringNotContainsString('SQLSTATE', $this->getResponse()->getBody());
        $this->assertSame(1.0, $this->storedQuantity($sku));
        $this->assertSame(
            $cart === self::CART_MIXED ? 2 : 1,
            count($this->storedQuote()->getAllVisibleItems())
        );
        $this->assertSame($logRowsBefore + 1, $this->logRows(), 'The refusal is logged after the rollback');
    }

    /**
     * A marker written while the change is applied (a validate ran) rolls the change back, also its own write
     *
     * @param bool $guest
     *
     * @magentoDataFixture createQuoteFixture
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @magentoConfigFixture current_store general/region/state_required ''
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testMarkerWrittenDuringTheChangeRollsTheCartBack(bool $guest): void
    {
        $this->prepareQuote($guest);
        $marker = $this->_objectManager->get(ValidatedMarker::class);
        $this->stubInitializer(function () use ($marker): array {
            $marker->update(self::KLARNA_ORDER_ID, gmdate('Y-m-d H:i:s'));

            return ['order_amount' => 0, 'order_lines' => []];
        });

        $this->dispatchUpdateCart($this->body(3));

        $this->assertRefusal('The checkout changed while the cart was being updated. Please try again.');
        $this->assertSame(1.0, $this->storedQuantity());
        $this->assertNull($this->storedMarker());
    }

    /**
     * An edit which flips the recurring mode is refused and the cart stays
     *
     * @param bool $guest
     *
     * @magentoDataFixture createQuoteFixture
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @magentoConfigFixture current_store general/region/state_required ''
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testRecurringFlipIsRefusedAndRolledBack(bool $guest): void
    {
        $this->prepareQuote($guest);
        $this->stubRecurringWhenQuantityAbove(1);

        $this->dispatchUpdateCart($this->body(3));

        $this->assertRefusal(
            "This change isn't possible here because it changes the subscription. "
            . 'Please change your cart in the shop.'
        );
        $this->assertSame(1.0, $this->storedQuantity());
    }

    /**
     * A recurring cart can still be edited when the mode stays the same
     *
     * @param bool $guest
     *
     * @magentoDataFixture createQuoteFixture
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @magentoConfigFixture current_store general/region/state_required ''
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testRecurringCartIsEditableWhenTheModeStays(bool $guest): void
    {
        $this->prepareQuote($guest);
        $this->connection()->update(
            $this->connection()->getTableName('klarna_kco_quote'),
            ['is_recurring' => 1],
            ['klarna_checkout_id = ?' => self::KLARNA_ORDER_ID]
        );
        $this->stubRecurringWhenQuantityAbove(0);

        $this->dispatchUpdateCart($this->body(3));

        $this->assertSame(200, $this->getResponse()->getHttpResponseCode());
        $this->assertSame(3.0, $this->storedQuantity());
    }

    /**
     * @return array
     */
    public static function cartShapeProvider(): array
    {
        $data = [];
        foreach ([self::CART_SIMPLE, self::CART_VIRTUAL, self::CART_MIXED] as $cart) {
            $data['guest, ' . $cart] = [true, $cart];
            $data['logged-in customer, ' . $cart] = [false, $cart];
        }

        return $data;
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
     * @param callable $generate what generatedUpdateRequest() does
     * @return void
     */
    private function stubInitializer(callable $generate): void
    {
        $initializer = $this->createStub(KcoInitializer::class);
        $initializer->method('getKcoSession')->willReturn($this->createStub(Session::class));
        $initializer->method('generatedUpdateRequest')->willReturnCallback($generate);
        $this->_objectManager->addSharedInstance($initializer, KcoInitializer::class);
    }

    /**
     * Recurring when an item has a quantity above the limit (so an edit can flip the mode)
     *
     * @param int $limit
     * @return void
     */
    private function stubRecurringWhenQuantityAbove(int $limit): void
    {
        $resolver = $this->createStub(CompositeResolver::class);
        $resolver->method('isRecurring')->willReturnCallback(function ($quote) use ($limit): bool {
            foreach ($quote->getAllVisibleItems() as $item) {
                if ((float) $item->getQty() > $limit) {
                    return true;
                }
            }

            return false;
        });
        // The controller gets the type the preference points to
        $this->_objectManager->addSharedInstance($resolver, CompositeResolver::class);
        $this->_objectManager->addSharedInstance($resolver, RecurringResolverInterface::class);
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
            json_decode($this->getResponse()->getBody(), true)
        );
    }

    /**
     * @param int $qty
     * @param string $sku
     * @return string
     */
    private function body(int $qty, string $sku = self::SIMPLE): string
    {
        return (string) json_encode(['order_lines' => [['reference' => $sku, 'quantity' => $qty]]]);
    }

    /**
     * @param string $body
     * @return void
     */
    private function dispatchUpdateCart(string $body): void
    {
        $this->getRequest()->setMethod(Http::METHOD_POST);
        $this->getRequest()->setContent($body);
        $this->dispatch('kco/api/updateCart/id/' . self::KLARNA_ORDER_ID);
    }

    /**
     * The fixture quote of the fixture customer, or as a guest quote, with the wanted cart content
     *
     * @param bool $guest
     * @param string $cart
     * @return void
     */
    private function prepareQuote(bool $guest, string $cart = self::CART_SIMPLE): void
    {
        /** @var Quote $quote */
        $quote = $this->_objectManager->create(GetQuoteByReservedOrderId::class)->execute('100000001');
        if ($guest) {
            $quote->setCustomerId(null)->setCustomerIsGuest(true)->setCustomerGroupId(0)
                ->setCustomerEmail('guest@example.com');
        }
        if ($cart !== self::CART_SIMPLE) {
            $virtual = $this->_objectManager->get(ProductRepositoryInterface::class)->get(self::VIRTUAL);
            $quote->addProduct($virtual, 1);
        }
        if ($cart === self::CART_VIRTUAL) {
            foreach ($quote->getAllVisibleItems() as $item) {
                if ($item->getSku() === self::SIMPLE) {
                    $quote->removeItem((int) $item->getId());
                }
            }
        }
        if ($guest || $cart !== self::CART_SIMPLE) {
            $quote->setTotalsCollectedFlag(false)->collectTotals();
            $this->_objectManager->get(CartRepositoryInterface::class)->save($quote);
        }
        $this->assertSame($guest, !$this->storedQuote()->getCustomerId());
    }

    /**
     * @return Quote a fresh read from the database
     */
    private function storedQuote(): Quote
    {
        $fixtureQuote = $this->_objectManager->create(GetQuoteByReservedOrderId::class)->execute('100000001');
        $stored = $this->_objectManager->create(QuoteFactory::class)->create();
        $stored->load($fixtureQuote->getId());

        return $stored;
    }

    /**
     * @param string $sku
     * @return float
     */
    private function storedQuantity(string $sku = self::SIMPLE): float
    {
        foreach ($this->storedQuote()->getAllVisibleItems() as $item) {
            if ($item->getSku() === $sku) {
                return (float) $item->getQty();
            }
        }

        return 0.0;
    }

    /**
     * @return int number of log rows of the Kustom order of the fixture
     */
    private function logRows(): int
    {
        return (int) $this->connection()->fetchOne(
            $this->connection()->select()
                ->from($this->connection()->getTableName('klarna_logs'), ['COUNT(*)'])
                ->where('klarna_id = ?', self::KLARNA_ORDER_ID)
        );
    }

    /**
     * @return string|null
     */
    private function storedMarker(): ?string
    {
        $value = $this->connection()->fetchOne(
            $this->connection()->select()
                ->from($this->connection()->getTableName('klarna_kco_quote'), ['validated_at'])
                ->where('klarna_checkout_id = ?', self::KLARNA_ORDER_ID)
        );

        return $value === false || $value === null ? null : (string) $value;
    }

    /**
     * @return \Magento\Framework\DB\Adapter\AdapterInterface
     */
    private function connection()
    {
        return $this->_objectManager->get(ResourceConnection::class)->getConnection();
    }

    /**
     * Fixture: the quote of the base module (customer quote, product, tax rule, Kustom quote row)
     *
     * @return void
     */
    public static function createQuoteFixture(): void
    {
        Resolver::getInstance()->requireDataFixture(
            'Klarna_Base::Test/Integration/_files/fixtures/quote_setup1_single_simple_product.php'
        );
    }

    /**
     * Rollback of the fixture, in the order Magento accepts (rule before rate)
     *
     * @return void
     */
    public static function createQuoteFixtureRollback(): void
    {
        $objectManager = Bootstrap::getObjectManager();
        $registry = $objectManager->get(Registry::class);
        $registry->unregister('isSecureArea');
        $registry->register('isSecureArea', true);

        $connection = $objectManager->get(ResourceConnection::class)->getConnection();
        $connection->delete($connection->getTableName('klarna_logs'), ['klarna_id = ?' => self::KLARNA_ORDER_ID]);
        $kustomQuote = $objectManager->create(KustomQuote::class)->load(self::KLARNA_ORDER_ID, 'klarna_checkout_id');
        if ($kustomQuote->getId()) {
            $kustomQuote->delete();
        }
        $quote = $objectManager->create(QuoteFactory::class)->create()->load('100000001', 'reserved_order_id');
        if ($quote->getId()) {
            $quote->delete();
        }
        $rule = $objectManager->create(Rule::class)->load('36104 Test Rule', 'code');
        if ($rule->getId()) {
            $rule->delete();
        }
        $rate = $objectManager->create(Rate::class)->load('US-AL-*-Rate-1', 'code');
        if ($rate->getId()) {
            $rate->delete();
        }
        try {
            $customerRepository = $objectManager->get(CustomerRepositoryInterface::class);
            $customerRepository->delete($customerRepository->get(self::FIXTURE_CUSTOMER_EMAIL));
        } catch (NoSuchEntityException $e) {
            // already gone
            unset($e);
        }
        $registry->unregister('isSecureArea');
        $registry->register('isSecureArea', false);
        Resolver::getInstance()->requireDataFixture(
            'Klarna_Base::Test/Integration/_files/fixtures/product_simple_rollback.php'
        );
    }

    /**
     * Fixture: a virtual product (sku virtual-product)
     *
     * @return void
     */
    public static function createVirtualProductFixture(): void
    {
        Resolver::getInstance()->requireDataFixture(
            'Klarna_Base::Test/Integration/_files/fixtures/product_virtual.php'
        );
    }

    /**
     * Rollback of the virtual product
     *
     * @return void
     */
    public static function createVirtualProductFixtureRollback(): void
    {
        $objectManager = Bootstrap::getObjectManager();
        $registry = $objectManager->get(Registry::class);
        $registry->unregister('isSecureArea');
        $registry->register('isSecureArea', true);
        try {
            $repository = $objectManager->get(ProductRepositoryInterface::class);
            $repository->delete($repository->get(self::VIRTUAL));
        } catch (NoSuchEntityException $e) {
            // already gone
            unset($e);
        }
        $registry->unregister('isSecureArea');
        $registry->register('isSecureArea', false);
    }
}
