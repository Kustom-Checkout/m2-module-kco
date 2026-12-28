<?php

/**
 * Copyright © Kustom AB
 *
 * For the full copyright and license information, please view the NOTICE
 * and LICENSE files that were distributed with this source code.
 */

declare(strict_types=1);

namespace Klarna\Kco\Test\Integration\Console\Command;

use Klarna\Backend\Model\Api\Rest\Service\Ordermanagement;
use Klarna\Base\Api\OrderRepositoryInterface as KlarnaOrderRepositoryInterface;
use Klarna\Kco\Api\QuoteRepositoryInterface as KcoQuoteRepositoryInterface;
use Klarna\Kco\Console\Command\PushCommand;
use Klarna\Kco\Model\Api\Rest\Service\Checkout;
use Klarna\Kco\Model\Cart\Validations\Handler as ValidationHandler;
use Klarna\Kco\Model\Order\CreationLock;
use Klarna\Kco\Model\Order\Order as CheckoutOrder;
use Klarna\Kco\Model\QuoteFactory as KustomQuoteFactory;
use Klarna\Kss\Api\ShippingMethodGatewayRepositoryInterface;
use Klarna\Kss\Model\Carrier;
use Klarna\Kss\Model\ShippingMethodGatewayFactory;
use Klarna\Orderlines\Model\Container\Parameter;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Checkout\Model\Type\Onepage;
use Magento\Customer\Api\AddressRepositoryInterface;
use Magento\Customer\Api\Data\AddressInterfaceFactory;
use Magento\Customer\Api\Data\GroupInterface;
use Magento\Framework\App\Config\MutableScopeConfigInterface;
use Magento\Framework\App\State as AppState;
use Magento\Framework\Config\ScopeInterface as ConfigScopeInterface;
use Magento\Framework\Event\ConfigInterface as EventConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Model\OrderFactory as MagentoOrderFactory;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Quote\Model\CartLockedException;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\ResourceModel\Quote as QuoteResource;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\TestFramework\Helper\Bootstrap;
use Magento\TestFramework\Quote\Model\GetQuoteByReservedOrderId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * kustom:kco:push through CommandTester (real DI, real tables). Only the Checkout GET and the Order Management calls
 * are stubbed, like in the push controller tests.
 *
 * The annotations sit on each test (class-level ones are not applied in the integration runner).
 */
class PushCommandTest extends TestCase
{
    private const KUSTOM_ORDER_ID = '123456-1234-1234-1234-1234567890';
    private const CASE_GUEST = 'guest';
    private const CASE_CUSTOMER_TYPED_ADDRESS = 'customer, address typed in the Kustom checkout';
    private const CASE_CUSTOMER_SAVED_ADDRESS = 'customer, saved address';
    private const SOURCE_CHECKOUT = 'checkout';
    private const SOURCE_OM = 'order_management';
    private const CART_PHYSICAL = 'physical';
    private const CART_VIRTUAL = 'virtual-only';
    private const CART_MIXED = 'mixed';
    private const KSS_METHOD_ID = 'kss-delivery-1';

    /**
     * Names, emails and street values of the fixtures and of the stubbed Kustom response: never in the output
     */
    private const PERSONAL_DATA = [
        'sdfds@sdfsd.de', 'any_mail@mail.me', 'customer@example.com', 'guest@example.com',
        'Jhon', 'Deo', 'Smith', 'Firstname', 'Lastname', 'Green str', 'Street', '040123456', '3468676',
        'Saved str', 'CityM',
    ];

    /**
     * @var Checkout|MockObject
     */
    private $checkoutMock;

    /**
     * @var Ordermanagement|MockObject
     */
    private $orderManagementMock;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        $objectManager = Bootstrap::getObjectManager();
        $this->checkoutMock = $this->createMock(Checkout::class);
        $objectManager->addSharedInstance($this->checkoutMock, Checkout::class);
        $this->orderManagementMock = $this->createMock(Ordermanagement::class);
        $objectManager->addSharedInstance($this->orderManagementMock, Ordermanagement::class);
    }

    /**
     * A missing order is created from the Checkout API and acknowledged
     *
     * @param string $case
     *
     * @dataProvider customerCaseProvider
     * @magentoAppIsolation enabled
     * @magentoDbIsolation enabled
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store checkout/klarna_kco/guest_checkout 1
     * @magentoConfigFixture current_store general/region/state_required ''
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/quote_setup1_single_simple_product.php
     */
    #[DataProvider('customerCaseProvider')]
    public function testMissingOrderIsCreatedAndAcknowledged(string $case): void
    {
        $customerId = $this->prepareQuote($case);
        $this->checkoutMock->method('getOrder')->willReturn($this->getCheckoutResponse());
        $this->stubOrderManagement();
        $this->orderManagementMock->expects(static::atLeastOnce())->method('acknowledgeOrder');

        $tester = $this->runCommand();
        $display = $tester->getDisplay();

        static::assertSame(0, $tester->getStatusCode(), $display);
        static::assertStringContainsString('Kustom order id: ' . self::KUSTOM_ORDER_ID, $display);
        static::assertStringContainsString('Increment id: 100000001', $display);
        static::assertStringContainsString('Store: default', $display);
        static::assertStringContainsString('Source: Checkout', $display);
        static::assertStringContainsString('Outcome: created', $display);
        $this->assertNoPersonalData($display);

        static::assertSame(1, $this->getOrderCount());
        $order = $this->getFirstOrder();
        static::assertSame('100000001', $order->getIncrementId());
        static::assertNotNull($order->getBillingAddress());
        if ($case === self::CASE_GUEST) {
            static::assertNull($order->getCustomerId());
            static::assertSame(1, (int)$order->getCustomerIsGuest());
        } else {
            static::assertSame($customerId, (int)$order->getCustomerId());
            static::assertSame(0, (int)$order->getCustomerIsGuest());
        }
    }

    /**
     * @return array<string, array<int, string>>
     */
    public static function customerCaseProvider(): array
    {
        return [
            self::CASE_GUEST => [self::CASE_GUEST],
            self::CASE_CUSTOMER_TYPED_ADDRESS => [self::CASE_CUSTOMER_TYPED_ADDRESS],
            self::CASE_CUSTOMER_SAVED_ADDRESS => [self::CASE_CUSTOMER_SAVED_ADDRESS],
        ];
    }

    /**
     * A quote of a non-default store view is read in that store (the Checkout GET reads the credentials of the
     * current store), and the previous current store is restored afterwards. Dry run: placing an order in a store
     * view created by the second_store.php fixture fails inside the DB isolation transaction (MariaDB 1412 on the
     * new category index table of that store view), a framework limit rather than a command one.
     *
     * The fixture order matters for the same reason: the quote fixture saves a product, which fails once
     * second_store.php added that table.
     *
     * @magentoAppIsolation enabled
     * @magentoDbIsolation enabled
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/quote_setup1_single_simple_product.php
     * @magentoDataFixture Magento/Store/_files/second_store.php
     */
    public function testQuoteOfANonDefaultStoreViewIsReadInThatStore(): void
    {
        $storeManager = Bootstrap::getObjectManager()->get(StoreManagerInterface::class);
        $secondStore = $storeManager->getStore('fixture_second_store');
        $defaultStoreCode = $storeManager->getStore()->getCode();
        $this->moveQuoteToStore((int)$secondStore->getId());
        $this->turnFixtureQuoteIntoGuestQuote();

        $storeCodeAtRead = null;
        $this->checkoutMock->method('getOrder')->willReturnCallback(
            function () use ($storeManager, &$storeCodeAtRead): array {
                $storeCodeAtRead = $storeManager->getStore()->getCode();

                return $this->getCheckoutResponse();
            }
        );
        $this->orderManagementMock->expects(static::never())->method('acknowledgeOrder');

        $tester = $this->runCommand(['--dry-run' => true]);
        $display = $tester->getDisplay();

        static::assertSame(0, $tester->getStatusCode(), $display);
        static::assertStringContainsString('Store: fixture_second_store', $display);
        static::assertSame('fixture_second_store', $storeCodeAtRead);
        static::assertSame($defaultStoreCode, $storeManager->getStore()->getCode());
        static::assertSame(0, $this->getOrderCount());
    }

    /**
     * The command runs as frontend for real: the config scope and the frontend events (observers) are loaded while
     * it runs, and the previous scope is restored afterwards
     *
     * @magentoAppArea global
     * @magentoAppIsolation enabled
     * @magentoDbIsolation enabled
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store checkout/klarna_kco/guest_checkout 1
     * @magentoConfigFixture current_store general/region/state_required ''
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/quote_setup1_single_simple_product.php
     */
    public function testCommandRunsInTheFrontendArea(): void
    {
        $objectManager = Bootstrap::getObjectManager();
        $configScope = $objectManager->get(ConfigScopeInterface::class);
        $eventConfig = $objectManager->get(EventConfigInterface::class);
        $event = 'kco_merchant_checkbox_create_account_save';
        static::assertSame('global', $configScope->getCurrentScope());
        static::assertSame([], $eventConfig->getObservers($event), 'The observer is not frontend only here');

        $scopeAtRead = null;
        $areaAtRead = null;
        $observersAtRead = null;
        $this->checkoutMock->method('getOrder')->willReturnCallback(
            function () use (
                $configScope,
                $eventConfig,
                $objectManager,
                $event,
                &$scopeAtRead,
                &$areaAtRead,
                &$observersAtRead
            ): array {
                $scopeAtRead = $configScope->getCurrentScope();
                $areaAtRead = $objectManager->get(AppState::class)->getAreaCode();
                $observersAtRead = array_keys($eventConfig->getObservers($event));

                return $this->getCheckoutResponse();
            }
        );
        $this->turnFixtureQuoteIntoGuestQuote();
        $this->stubOrderManagement();

        $tester = $this->runCommand();

        static::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        static::assertSame('frontend', $scopeAtRead);
        static::assertSame('frontend', $areaAtRead);
        static::assertContains('merchant_checkbox_create_account_save', $observersAtRead);
        static::assertSame('global', $configScope->getCurrentScope());
    }

    /**
     * An existing order is handled exactly like the push does: nothing is created, the state is updated and the
     * order keeps its customer (guest or logged-in)
     *
     * @param string $case
     *
     * @dataProvider customerCaseProvider
     * @magentoAppIsolation enabled
     * @magentoDbIsolation enabled
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/klarna_order_setup1_single_simple_product.php
     */
    #[DataProvider('customerCaseProvider')]
    public function testExistingOrderOnlyGetsItsStateUpdated(string $case): void
    {
        $customerId = $this->prepareExistingOrder($case);
        $orderCount = $this->getOrderCount();
        $this->checkoutMock->expects(static::never())->method('getOrder');
        $this->stubOrderManagement();
        $this->orderManagementMock->expects(static::atLeastOnce())->method('updateMerchantReferences');
        $this->orderManagementMock->expects(static::atLeastOnce())->method('acknowledgeOrder');

        $tester = $this->runCommand();
        $display = $tester->getDisplay();

        static::assertSame(0, $tester->getStatusCode(), $display);
        static::assertStringContainsString('Increment id: 100000001', $display);
        static::assertStringContainsString('Outcome: updated', $display);
        static::assertStringNotContainsString('OM status', $display);
        static::assertSame($orderCount, $this->getOrderCount());
        static::assertSame($customerId, (int)$this->getFirstOrder()->getCustomerId());
        $this->assertNoPersonalData($display);
    }

    /**
     * A concurrent request holds the creation lock: exit code 2, nothing is read from Kustom or created
     *
     * @magentoAppIsolation enabled
     * @magentoDbIsolation enabled
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/quote_setup1_single_simple_product.php
     */
    public function testBusyOrderEndsWithExitCodeTwo(): void
    {
        $lockManagerMock = $this->createMock(LockManagerInterface::class);
        $lockManagerMock->method('lock')->willReturn(false);
        $objectManager = Bootstrap::getObjectManager();
        $objectManager->addSharedInstance(
            $objectManager->create(CreationLock::class, ['lockManager' => $lockManagerMock]),
            CreationLock::class
        );
        // The command reads the Kustom order (read only) before the creation lock, which the processor takes; the push
        // reads it after the lock. Nothing is created or acknowledged while the lock is held elsewhere.
        $this->checkoutMock->method('getOrder')->willReturn($this->getCheckoutResponse());
        $this->orderManagementMock->expects(static::never())->method('acknowledgeOrder');

        $tester = $this->runCommand();
        $display = $tester->getDisplay();

        static::assertSame(2, $tester->getStatusCode(), $display);
        static::assertStringContainsString('Outcome: busy', $display);
        static::assertStringContainsString('Order creation is in progress', $display);
        static::assertSame(0, $this->getOrderCount());
        $this->assertNoPersonalData($display);
    }

    /**
     * A locked cart is busy too: exit code 2 and the message of the exception
     *
     * @magentoAppIsolation enabled
     * @magentoDbIsolation enabled
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/quote_setup1_single_simple_product.php
     */
    public function testLockedCartEndsWithExitCodeTwo(): void
    {
        $checkoutOrder = $this->createMock(CheckoutOrder::class);
        $checkoutOrder->method('isMagentoOrderExists')->willReturn(false);
        $checkoutOrder->method('createMagentoOrder')->willThrowException(
            new CartLockedException(__('The cart is locked for processing. Please try again later.'))
        );
        $checkoutOrder->expects(static::never())->method('updateOrderState');
        Bootstrap::getObjectManager()->addSharedInstance($checkoutOrder, CheckoutOrder::class);

        $tester = $this->runCommand();
        $display = $tester->getDisplay();

        static::assertSame(2, $tester->getStatusCode(), $display);
        static::assertStringContainsString('Outcome: busy', $display);
        static::assertStringContainsString('Error: The cart is locked for processing', $display);
        static::assertSame(0, $this->getOrderCount());
    }

    /**
     * Kustom cannot deliver the checkout: exit code 1, the error is printed and no order is left behind
     *
     * @param string $case
     *
     * @dataProvider customerCaseProvider
     * @magentoAppIsolation enabled
     * @magentoDbIsolation enabled
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store checkout/klarna_kco/guest_checkout 1
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/quote_setup1_single_simple_product.php
     */
    #[DataProvider('customerCaseProvider')]
    public function testFailedCreationEndsWithExitCodeOne(string $case): void
    {
        $this->prepareQuote($case);
        $this->checkoutMock->method('getOrder')->willThrowException(new LocalizedException(__('Test error')));
        $this->stubOrderManagement();
        $this->orderManagementMock->expects(static::never())->method('acknowledgeOrder');

        $tester = $this->runCommand();
        $display = $tester->getDisplay();

        static::assertSame(1, $tester->getStatusCode(), $display);
        static::assertStringContainsString('Outcome: create_failed', $display);
        static::assertStringContainsString('Error: Test error', $display);
        static::assertSame(0, $this->getOrderCount());
        $this->assertNoPersonalData($display);
    }

    /**
     * The order exists, but the update of its state fails: exit code 1
     *
     * @param string $case
     *
     * @dataProvider customerCaseProvider
     * @magentoAppIsolation enabled
     * @magentoDbIsolation enabled
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/klarna_order_setup1_single_simple_product.php
     */
    #[DataProvider('customerCaseProvider')]
    public function testFailedStateUpdateEndsWithExitCodeOne(string $case): void
    {
        $this->prepareExistingOrder($case);
        $this->orderManagementMock->method('getOrder')->willReturn([
            'captured_amount' => 0,
            'captures' => [],
            'klarna_reference' => '12345',
        ]);
        $this->orderManagementMock->method('updateMerchantReferences')
            ->willThrowException(new LocalizedException(__('Test error')));
        $this->orderManagementMock->expects(static::never())->method('acknowledgeOrder');

        $tester = $this->runCommand();
        $display = $tester->getDisplay();

        static::assertSame(1, $tester->getStatusCode(), $display);
        static::assertStringContainsString('Outcome: update_failed', $display);
        static::assertStringContainsString('Error: Test error', $display);
    }

    /**
     * --dry-run reads only: no order, no Kustom order row, no acknowledge, no lock
     *
     * @param string $case
     *
     * @dataProvider customerCaseProvider
     * @magentoAppIsolation enabled
     * @magentoDbIsolation enabled
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store checkout/klarna_kco/guest_checkout 1
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/quote_setup1_single_simple_product.php
     */
    #[DataProvider('customerCaseProvider')]
    public function testDryRunOfAMissingOrderWritesNothing(string $case): void
    {
        $this->prepareQuote($case);
        $lockManagerMock = $this->createMock(LockManagerInterface::class);
        $lockManagerMock->expects(static::never())->method('lock');
        $objectManager = Bootstrap::getObjectManager();
        $objectManager->addSharedInstance(
            $objectManager->create(CreationLock::class, ['lockManager' => $lockManagerMock]),
            CreationLock::class
        );
        $this->checkoutMock->expects(static::once())->method('getOrder')->willReturn($this->getCheckoutResponse());
        $this->orderManagementMock->expects(static::never())->method('getOrder');
        $this->orderManagementMock->expects(static::never())->method('updateMerchantReferences');
        $this->orderManagementMock->expects(static::never())->method('acknowledgeOrder');

        $tester = $this->runCommand(['--dry-run' => true]);
        $display = $tester->getDisplay();

        static::assertSame(0, $tester->getStatusCode(), $display);
        static::assertStringContainsString('the push would attempt to create the order', $display);
        static::assertStringContainsString('quote validation not checked', $display);
        static::assertStringNotContainsString('Outcome:', $display);
        static::assertSame(0, $this->getOrderCount());
        $this->assertNoKustomOrderRow();
        $this->assertNoPersonalData($display);
    }

    /**
     * --dry-run of an existing order: reads the Order Management status, prints the action the push would take and
     * updates or acknowledges nothing
     *
     * @param string $case
     * @param string $status
     * @param string $expectedText
     *
     * @dataProvider existingOrderDryRunProvider
     * @magentoAppIsolation enabled
     * @magentoDbIsolation enabled
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/klarna_order_setup1_single_simple_product.php
     */
    #[DataProvider('existingOrderDryRunProvider')]
    public function testDryRunOfAnExistingOrderUpdatesNothing(string $case, string $status, string $expectedText): void
    {
        $customerId = $this->prepareExistingOrder($case);
        $orderCount = $this->getOrderCount();
        $stateBefore = $this->getFirstOrder()->getState();
        $this->checkoutMock->expects(static::never())->method('getOrder');
        $this->orderManagementMock->expects(static::atLeastOnce())->method('getOrder')->willReturn([
            'order_id' => self::KUSTOM_ORDER_ID,
            'is_successful' => true,
            'status' => $status,
            'captured_amount' => 0,
            'captures' => [],
        ]);
        $this->orderManagementMock->expects(static::never())->method('updateMerchantReferences');
        $this->orderManagementMock->expects(static::never())->method('acknowledgeOrder');
        $this->orderManagementMock->expects(static::never())->method('cancelOrder');

        $tester = $this->runCommand(['--dry-run' => true]);
        $display = $tester->getDisplay();

        static::assertSame(0, $tester->getStatusCode(), $display);
        static::assertStringContainsString('Increment id: 100000001', $display);
        static::assertStringContainsString('OM status: ' . $status, $display);
        static::assertStringContainsString($expectedText, $display);
        static::assertSame($orderCount, $this->getOrderCount());
        static::assertSame($customerId, (int)$this->getFirstOrder()->getCustomerId());
        static::assertSame($stateBefore, $this->getFirstOrder()->getState());
        $this->assertNoPersonalData($display);
    }

    /**
     * @return array<string, array<int, string>>
     */
    public static function existingOrderDryRunProvider(): array
    {
        $cases = [];
        foreach ([self::CASE_GUEST, self::CASE_CUSTOMER_TYPED_ADDRESS] as $case) {
            $cases[$case . ', authorized'] = [$case, 'AUTHORIZED', 'acknowledge the order'];
            $cases[$case . ', captured'] = [$case, 'CAPTURED', 'create the invoice'];
            $cases[$case . ', cancelled'] = [$case, 'CANCELLED', 'cancel the Magento order'];
        }

        return $cases;
    }

    /**
     * The Kustom order row exists but the Magento order does not: the push would not create an order
     *
     * @magentoAppIsolation enabled
     * @magentoDbIsolation enabled
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/quote_setup1_single_simple_product.php
     */
    public function testDryRunReportsAKustomRowWithoutMagentoOrder(): void
    {
        $klarnaOrder = Bootstrap::getObjectManager()->create(\Klarna\Base\Model\Order::class);
        $klarnaOrder->setKlarnaOrderId(self::KUSTOM_ORDER_ID);
        $klarnaOrder->setOrderId(null);
        Bootstrap::getObjectManager()->get(KlarnaOrderRepositoryInterface::class)->save($klarnaOrder);
        $this->checkoutMock->expects(static::never())->method('getOrder');
        $this->orderManagementMock->expects(static::never())->method('acknowledgeOrder');

        $tester = $this->runCommand(['--dry-run' => true]);

        static::assertSame(1, $tester->getStatusCode(), $tester->getDisplay());
        static::assertStringContainsString(
            'Kustom order row exists but the Magento order does not',
            $tester->getDisplay()
        );
        static::assertSame(0, $this->getOrderCount());
    }

    /**
     * --dry-run reports what would make the push fail, and still writes nothing
     *
     * @param array<string, mixed> $response
     * @param string $expectedText
     *
     * @dataProvider unusableCheckoutProvider
     * @magentoAppIsolation enabled
     * @magentoDbIsolation enabled
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/quote_setup1_single_simple_product.php
     */
    #[DataProvider('unusableCheckoutProvider')]
    public function testDryRunReportsAnUnusableKustomOrder(array $response, string $expectedText): void
    {
        $this->checkoutMock->method('getOrder')->willReturn($response);
        $this->orderManagementMock->expects(static::never())->method('acknowledgeOrder');

        $tester = $this->runCommand(['--dry-run' => true]);
        $display = $tester->getDisplay();

        static::assertSame(1, $tester->getStatusCode(), $display);
        static::assertStringContainsString($expectedText, $display);
        static::assertSame(0, $this->getOrderCount());
        $this->assertNoKustomOrderRow();
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function unusableCheckoutProvider(): array
    {
        return [
            'Kustom Checkout fails with a server error' => [
                ['is_successful' => false, 'response_status_code' => 500],
                'status code 500',
            ],
            'checkout is not complete' => [
                ['is_successful' => true, 'status' => 'checkout_incomplete'],
                'the Kustom checkout is not complete',
            ],
        ];
    }

    /**
     * An id Magento does not know is a failure, not an exception
     *
     * @magentoAppIsolation enabled
     * @magentoDbIsolation enabled
     */
    public function testUnknownKustomOrderIdEndsWithExitCodeOne(): void
    {
        $this->checkoutMock->expects(static::never())->method('getOrder');
        $this->orderManagementMock->expects(static::never())->method('acknowledgeOrder');

        $tester = $this->runCommand();

        static::assertSame(1, $tester->getStatusCode(), $tester->getDisplay());
        static::assertStringContainsString('Store: (not resolved)', $tester->getDisplay());
    }

    /**
     * Order Management returns a country-only address: the cart update would skip importing it and the order
     * would be created from the addresses already on the quote (for a customer: the saved address). The command
     * must fail instead, for a guest and for a logged-in customer, in a real run and a dry run.
     *
     * @param string $case
     * @param bool $dryRun
     *
     * @dataProvider countryOnlyAddressProvider
     * @magentoAppIsolation enabled
     * @magentoDbIsolation enabled
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store checkout/klarna_kco/guest_checkout 1
     * @magentoConfigFixture current_store general/region/state_required ''
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/quote_setup1_single_simple_product.php
     */
    #[DataProvider('countryOnlyAddressProvider')]
    public function testCountryOnlyAddressFromOrderManagementCreatesNoOrder(string $case, bool $dryRun): void
    {
        $this->prepareQuote($case);
        $checkoutResponse = $this->buildCheckoutResponse(self::CART_PHYSICAL);
        $this->stubOrderManagementSource(
            $checkoutResponse,
            ['shipping_address' => ['country' => 'SE'], 'billing_address' => ['country' => 'SE']]
        );
        $this->orderManagementMock->expects(static::never())->method('acknowledgeOrder');

        $tester = $this->runCommand($dryRun ? ['--dry-run' => true] : []);
        $display = $tester->getDisplay();

        static::assertSame(1, $tester->getStatusCode(), $display);
        static::assertStringContainsString('address', $display);
        static::assertSame(0, $this->getOrderCount());
        $this->assertNoPersonalData($display);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function countryOnlyAddressProvider(): array
    {
        $cases = [];
        foreach (self::customerCaseProvider() as $case => $arguments) {
            $cases[$case . ', real run'] = [$arguments[0], false];
            $cases[$case . ', dry run'] = [$arguments[0], true];
        }

        return $cases;
    }

    /**
     * A missing order is created from the Checkout API, or from Order Management when the Checkout API answers 404,
     * with the same result: totals, tax, shipping, items, customer, reservation id. The Order Management response is
     * derived from the Checkout one by toOmResponse(), so this does NOT prove value equality with the real API.
     *
     * @param string $case
     * @param string $cart
     * @param string $source
     *
     * @dataProvider sourceCartCaseProvider
     * @magentoAppIsolation enabled
     * @magentoDbIsolation enabled
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store checkout/klarna_kco/guest_checkout 1
     * @magentoConfigFixture current_store general/region/state_required ''
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/quote_setup1_single_simple_product.php
     * @magentoDataFixture Magento/Catalog/_files/product_virtual.php
     */
    #[DataProvider('sourceCartCaseProvider')]
    public function testMissingOrderIsCreatedWithTheSameResultFromEachSource(
        string $case,
        string $cart,
        string $source
    ): void {
        $customerId = $this->prepareQuote($case);
        $this->prepareCart($cart);
        $checkoutResponse = $this->buildCheckoutResponse($cart);
        $expected = $this->snapshotQuote();
        if ($source === self::SOURCE_CHECKOUT) {
            $this->checkoutMock->method('getOrder')->willReturn($checkoutResponse);
            $this->stubOrderManagement();
        } else {
            // Once: the 404 of the resolver. The creation from the source must not read the Checkout API again.
            $this->stubOrderManagementSource($checkoutResponse, [], true);
        }
        $this->orderManagementMock->expects(static::atLeastOnce())->method('acknowledgeOrder');

        $tester = $this->runCommand();
        $display = $tester->getDisplay();

        static::assertSame(0, $tester->getStatusCode(), $display);
        static::assertStringContainsString('Outcome: created', $display);
        if ($source === self::SOURCE_CHECKOUT) {
            static::assertStringContainsString('Source: Checkout', $display);
            static::assertStringNotContainsString('Order Management', $display);
        } else {
            static::assertStringContainsString('Source: Order Management (Checkout returned 404)', $display);
            static::assertStringContainsString('Note: checkbox choices not available', $display);
            static::assertStringNotContainsString('recurring token', $display);
            static::assertStringNotContainsString('Warning', $display);
            static::assertStringContainsString('Expires at: ', $display);
        }
        $this->assertNoPersonalData($display);

        static::assertSame(1, $this->getOrderCount());
        $order = $this->getFirstOrder();
        $this->assertOrderMatchesSnapshot($expected, $order);
        $this->assertOrderAddresses($case, $order, $cart !== self::CART_VIRTUAL);
        $this->assertCustomer($case, $customerId, $order);
        static::assertSame(self::KUSTOM_ORDER_ID, $order->getPayment()->getLastTransId());
        $kustomOrder = Bootstrap::getObjectManager()->get(KlarnaOrderRepositoryInterface::class)
            ->getByKlarnaOrderId(self::KUSTOM_ORDER_ID);
        static::assertSame(self::KUSTOM_ORDER_ID, $kustomOrder->getReservationId());
        static::assertSame(1, (int)$kustomOrder->getIsAcknowledged());
    }

    /**
     * @return array<string, array<int, string>>
     */
    public static function sourceCartCaseProvider(): array
    {
        $cases = [];
        foreach ([self::SOURCE_CHECKOUT, self::SOURCE_OM] as $source) {
            foreach ([self::CART_PHYSICAL, self::CART_VIRTUAL, self::CART_MIXED] as $cart) {
                foreach (self::customerCaseProvider() as $case => $arguments) {
                    $cases[$source . ', ' . $cart . ', ' . $case] = [$arguments[0], $cart, $source];
                }
            }
        }

        return $cases;
    }

    /**
     * A KSS order created from Order Management (and, as the reference, from the Checkout API): same shipping
     * method, amount and tax, the gateway row is active with the delivery details, and the pickup point address
     * replaces the shipping address.
     *
     * The gateway row is written by the validate step of this test and the creation does not rewrite it (observed for
     * both sources), so this test does NOT prove the Order Management to gateway delivery_details mapping; only
     * OmOrderAdapterTest does. What it proves: the row stays active (the KSS plugin disables it when
     * selected_shipping_option has no shipping_method), exactly one row exists, and the pickup address of the mapped
     * location reaches the order shipping address.
     *
     * @param string $case
     * @param string $delivery
     * @param string $source
     *
     * @dataProvider kssCaseProvider
     * @magentoAppArea frontend
     * @magentoAppIsolation enabled
     * @magentoDbIsolation enabled
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store payment/klarna_kss/enabled 1
     * @magentoConfigFixture current_store carriers/flatrate/price 5
     * @magentoConfigFixture current_store checkout/klarna_kco/guest_checkout 1
     * @magentoConfigFixture current_store general/region/state_required ''
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/quote_setup1_single_simple_product.php
     */
    #[DataProvider('kssCaseProvider')]
    public function testKssOrderIsCreatedFromEachSource(string $case, string $delivery, string $source): void
    {
        if (!Bootstrap::getObjectManager()->get(ModuleManager::class)->isEnabled('Klarna_Kss')) {
            static::markTestSkipped('Klarna_Kss is not enabled');
        }
        $customerId = $this->prepareQuote($case);
        $this->createActiveGateway();
        $checkoutResponse = $this->buildKssCheckoutResponse($delivery);

        $quote = Bootstrap::getObjectManager()->create(GetQuoteByReservedOrderId::class)->execute('100000001');
        $quote->getShippingAddress()->setShippingMethod(Carrier::GATEWAY_KEY);
        $incomplete = $checkoutResponse;
        $incomplete['status'] = 'checkout_incomplete';
        Bootstrap::getObjectManager()->create(ValidationHandler::class)
            ->validateRequestObject(new DataObject($incomplete), $quote);
        Bootstrap::getObjectManager()->get(CartRepositoryInterface::class)->save($quote);

        if ($source === self::SOURCE_CHECKOUT) {
            $this->checkoutMock->method('getOrder')->willReturn($checkoutResponse);
            $this->stubOrderManagement();
        } else {
            $this->stubOrderManagementSource($checkoutResponse, [], true);
        }

        $tester = $this->runCommand();
        $display = $tester->getDisplay();

        static::assertSame(0, $tester->getStatusCode(), $display);
        static::assertStringContainsString(
            $source === self::SOURCE_CHECKOUT ? 'Source: Checkout' : 'Source: Order Management',
            $display
        );
        static::assertSame(1, $this->getOrderCount());
        $order = $this->getFirstOrder();
        static::assertEquals(5, $order->getShippingAmount());
        static::assertEquals(15, $order->getGrandTotal());
        static::assertSame(Carrier::GATEWAY_KEY, $order->getShippingMethod());
        $this->assertCustomer($case, $customerId, $order);

        $connection = Bootstrap::getObjectManager()->get(ResourceConnection::class);
        static::assertSame(
            1,
            (int)$connection->getConnection()->fetchOne(
                'SELECT COUNT(*) FROM ' . $connection->getTableName('klarna_shipping_method_gateway')
                . ' WHERE klarna_session_id = ?',
                [self::KUSTOM_ORDER_ID]
            )
        );
        $gateway = Bootstrap::getObjectManager()->get(ShippingMethodGatewayRepositoryInterface::class)
            ->loadShipping(self::KUSTOM_ORDER_ID, 'klarna_session_id');
        static::assertTrue($gateway->isActive());
        static::assertSame($delivery === 'pickup', $gateway->isPickUpPoint());
        static::assertEquals(
            $checkoutResponse['selected_shipping_option']['delivery_details'],
            json_decode((string)$gateway->getDeliveryDetails(), true)
        );
        $this->assertOrderAddresses(
            $case,
            $order,
            true,
            $delivery === 'pickup'
                ? ['street' => 'Pickup Street 1', 'city' => 'PickupCity', 'postcode' => '54321']
                : null
        );
    }

    /**
     * @return array<string, array<int, string>>
     */
    public static function kssCaseProvider(): array
    {
        $cases = [];
        foreach ([self::SOURCE_CHECKOUT, self::SOURCE_OM] as $source) {
            foreach (self::customerCaseProvider() as $case => $arguments) {
                $cases[$source . ', ' . $case . ', home delivery'] = [$arguments[0], 'home', $source];
                $cases[$source . ', ' . $case . ', pickup point'] = [$arguments[0], 'pickup', $source];
            }
        }

        return $cases;
    }

    /**
     * Order Management without selected_shipping_option (not KSS): the shipping comes from the shipping_fee line
     *
     * @param string $case
     *
     * @dataProvider customerCaseProvider
     * @magentoAppIsolation enabled
     * @magentoDbIsolation enabled
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store checkout/klarna_kco/guest_checkout 1
     * @magentoConfigFixture current_store general/region/state_required ''
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/quote_setup1_single_simple_product.php
     */
    #[DataProvider('customerCaseProvider')]
    public function testOrderManagementWithoutSelectedShippingOption(string $case): void
    {
        $customerId = $this->prepareQuote($case);
        $response = $this->getCheckoutResponse();
        unset($response['selected_shipping_option']);
        $response['order_lines'][] = [
            'name' => 'Flat Rate',
            'quantity' => 1,
            'reference' => 'flatrate_flatrate',
            'tax_rate' => 0,
            'total_amount' => 500,
            'total_discount_amount' => 0,
            'total_tax_amount' => 0,
            'type' => 'shipping_fee',
            'unit_price' => 500,
        ];
        $this->stubOrderManagementSource($response);
        static::assertArrayNotHasKey('selected_shipping_option', $this->toOmResponse($response));

        $tester = $this->runCommand();

        static::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $order = $this->getFirstOrder();
        static::assertEquals(5, $order->getShippingAmount());
        static::assertEquals(15, $order->getGrandTotal());
        static::assertSame('flatrate_flatrate', $order->getShippingMethod());
        $this->assertCustomer($case, $customerId, $order);
    }

    /**
     * A changed Kustom order (amount differs from the quote) creates nothing: no order, no Kustom order row, no
     * acknowledge
     *
     * @param string $case
     *
     * @dataProvider customerCaseProvider
     * @magentoAppIsolation enabled
     * @magentoDbIsolation enabled
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store checkout/klarna_kco/guest_checkout 1
     * @magentoConfigFixture current_store general/region/state_required ''
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/quote_setup1_single_simple_product.php
     */
    #[DataProvider('customerCaseProvider')]
    public function testAmountMismatchViaOrderManagementCreatesNothing(string $case): void
    {
        $this->prepareQuote($case);
        $response = $this->getCheckoutResponse();
        $response['order_amount'] += 100;
        $this->stubOrderManagementSource($response);
        $this->orderManagementMock->expects(static::never())->method('acknowledgeOrder');

        $tester = $this->runCommand();

        static::assertSame(1, $tester->getStatusCode(), $tester->getDisplay());
        static::assertStringContainsString('Outcome: create_failed', $tester->getDisplay());
        static::assertSame(0, $this->getOrderCount());
        $this->assertNoKustomOrderRow();
    }

    /**
     * Order Management cannot return the order: exit 1 and nothing is created (real run and dry run)
     *
     * @param string $case
     * @param bool $dryRun
     * @param array<string, mixed> $omResponse
     * @param string $expectedText
     *
     * @dataProvider omFailureProvider
     * @magentoAppIsolation enabled
     * @magentoDbIsolation enabled
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store checkout/klarna_kco/guest_checkout 1
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/quote_setup1_single_simple_product.php
     */
    #[DataProvider('omFailureProvider')]
    public function testUnusableOrderManagementOrderCreatesNothing(
        string $case,
        bool $dryRun,
        array $omResponse,
        string $expectedText
    ): void {
        $this->prepareQuote($case);
        $this->checkoutMock->method('getOrder')->willReturn(['is_successful' => false, 'response_status_code' => 404]);
        $this->orderManagementMock->method('getOrder')->willReturn($omResponse);
        $this->orderManagementMock->expects(static::never())->method('updateMerchantReferences');
        $this->orderManagementMock->expects(static::never())->method('acknowledgeOrder');

        $tester = $this->runCommand($dryRun ? ['--dry-run' => true] : []);
        $display = $tester->getDisplay();

        static::assertSame(1, $tester->getStatusCode(), $display);
        static::assertStringContainsString($expectedText, $display);
        static::assertSame(0, $this->getOrderCount());
        $this->assertNoKustomOrderRow();
        $this->assertNoPersonalData($display);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function omFailureProvider(): array
    {
        $failures = [
            'not found' => [
                ['is_successful' => false, 'response_status_code' => 404],
                'the purchase was never completed',
            ],
            'server error' => [
                ['is_successful' => false, 'response_status_code' => 500],
                'status code 500',
            ],
            'expired' => [
                ['is_successful' => true, 'status' => 'EXPIRED', 'expires_at' => '2999-01-01T00:00:00Z'],
                'Order Management status is EXPIRED: the authorization is no longer valid',
            ],
            'closed' => [
                ['is_successful' => true, 'status' => 'CLOSED'],
                'Order Management status is CLOSED: the authorization is no longer valid',
            ],
        ];
        $cases = [];
        foreach (self::customerCaseProvider() as $case => $arguments) {
            foreach ($failures as $name => $failure) {
                $cases[$case . ', ' . $name] = [$arguments[0], false, $failure[0], $failure[1]];
                $cases[$case . ', ' . $name . ', dry run'] = [$arguments[0], true, $failure[0], $failure[1]];
            }
        }

        return $cases;
    }

    /**
     * Order Management status CANCELLED: the order is created and then cancelled, like the push does
     *
     * @param string $case
     *
     * @dataProvider customerCaseProvider
     * @magentoAppIsolation enabled
     * @magentoDbIsolation enabled
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store checkout/klarna_kco/guest_checkout 1
     * @magentoConfigFixture current_store general/region/state_required ''
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/quote_setup1_single_simple_product.php
     */
    #[DataProvider('customerCaseProvider')]
    public function testCancelledOrderManagementOrderIsCreatedAndCancelled(string $case): void
    {
        $this->prepareQuote($case);
        $this->stubOrderManagementSource($this->getCheckoutResponse(), ['status' => 'CANCELLED']);
        $this->orderManagementMock->expects(static::never())->method('acknowledgeOrder');

        $tester = $this->runCommand();

        static::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        static::assertSame(1, $this->getOrderCount());
        static::assertSame('canceled', $this->getFirstOrder()->getState());
    }

    /**
     * expires_at is information only: a past date warns for an order that still holds an authorization and says
     * nothing for a captured one (normal after 30 days). Neither is refused.
     *
     * @param string $case
     * @param string $status
     * @param bool $expectWarning
     *
     * @dataProvider expiryProvider
     * @magentoAppIsolation enabled
     * @magentoDbIsolation enabled
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store checkout/klarna_kco/guest_checkout 1
     * @magentoConfigFixture current_store general/region/state_required ''
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/quote_setup1_single_simple_product.php
     */
    #[DataProvider('expiryProvider')]
    public function testPastExpiryOnlyWarnsForAnAuthorization(string $case, string $status, bool $expectWarning): void
    {
        $this->prepareQuote($case);
        $this->stubOrderManagementSource(
            $this->getCheckoutResponse(),
            ['status' => $status, 'expires_at' => '2020-01-01T00:00:00Z']
        );

        $tester = $this->runCommand();
        $display = $tester->getDisplay();

        static::assertSame(0, $tester->getStatusCode(), $display);
        static::assertStringContainsString('Expires at: 2020-01-01T00:00:00Z', $display);
        static::assertSame($expectWarning, str_contains($display, 'Warning: the Kustom authorization expired at'));
        static::assertSame(1, $this->getOrderCount());
        if ($status === 'CAPTURED') {
            static::assertGreaterThan(0, $this->getFirstOrder()->getInvoiceCollection()->count());
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function expiryProvider(): array
    {
        $cases = [];
        foreach (self::customerCaseProvider() as $case => $arguments) {
            $cases[$case . ', authorized'] = [$arguments[0], 'AUTHORIZED', true];
            $cases[$case . ', part captured'] = [$arguments[0], 'PART_CAPTURED', true];
            $cases[$case . ', captured'] = [$arguments[0], 'CAPTURED', false];
        }

        return $cases;
    }

    /**
     * A recurring quote created from Order Management: no token (Order Management has none), a note on the console
     *
     * @param string $case
     *
     * @dataProvider customerCaseProvider
     * @magentoAppIsolation enabled
     * @magentoDbIsolation enabled
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store checkout/klarna_kco/guest_checkout 1
     * @magentoConfigFixture current_store general/region/state_required ''
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/quote_setup1_single_simple_product.php
     */
    #[DataProvider('customerCaseProvider')]
    public function testRecurringQuoteViaOrderManagementHasNoToken(string $case): void
    {
        $this->prepareQuote($case);
        $repository = Bootstrap::getObjectManager()->get(KcoQuoteRepositoryInterface::class);
        $kustomQuote = $repository->getByCheckoutId(self::KUSTOM_ORDER_ID);
        $kustomQuote->setData('is_recurring', 1);
        $repository->save($kustomQuote);
        $this->stubOrderManagementSource($this->getCheckoutResponse());

        $tester = $this->runCommand();
        $display = $tester->getDisplay();

        static::assertSame(0, $tester->getStatusCode(), $display);
        static::assertStringContainsString('Note: recurring token not available from Order Management.', $display);
        static::assertSame(1, $this->getOrderCount());
        $connection = Bootstrap::getObjectManager()->get(ResourceConnection::class);
        static::assertSame(
            0,
            (int)$connection->getConnection()->fetchOne(
                'SELECT COUNT(*) FROM ' . $connection->getTableName('kustom_customer_token')
            )
        );
    }

    /**
     * A Checkout error other than 404 is not a reason to use Order Management: the push flow runs unchanged and
     * fails like the push does
     *
     * @param string $case
     *
     * @dataProvider customerCaseProvider
     * @magentoAppIsolation enabled
     * @magentoDbIsolation enabled
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store checkout/klarna_kco/guest_checkout 1
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/quote_setup1_single_simple_product.php
     */
    #[DataProvider('customerCaseProvider')]
    public function testCheckoutServerErrorFallsBackToThePlainPush(string $case): void
    {
        $this->prepareQuote($case);
        $this->checkoutMock->method('getOrder')->willReturn(['is_successful' => false, 'response_status_code' => 500]);
        $this->orderManagementMock->expects(static::never())->method('getOrder');
        $this->orderManagementMock->expects(static::never())->method('acknowledgeOrder');

        $tester = $this->runCommand();
        $display = $tester->getDisplay();

        static::assertSame(1, $tester->getStatusCode(), $display);
        static::assertStringContainsString('Source: Checkout', $display);
        static::assertStringNotContainsString('Order Management', $display);
        static::assertStringContainsString('Outcome: create_failed', $display);
        static::assertSame(0, $this->getOrderCount());
        $this->assertNoKustomOrderRow();
    }

    /**
     * The B2B flag of an order created from Order Management follows its customer type. The B2B setting is set to
     * the opposite of the expected flag, so the setting cannot decide the result
     *
     * @param string $case
     * @param string $customerType
     * @param bool $expected
     *
     * @dataProvider orderManagementCustomerTypeProvider
     * @magentoAppIsolation enabled
     * @magentoDbIsolation enabled
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store checkout/klarna_kco/guest_checkout 1
     * @magentoConfigFixture current_store general/region/state_required ''
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/quote_setup1_single_simple_product.php
     */
    #[DataProvider('orderManagementCustomerTypeProvider')]
    public function testOrderManagementOrderStoresTheB2bFlagFromTheCustomerType(
        string $case,
        string $customerType,
        bool $expected
    ): void {
        $this->prepareQuote($case);
        $objectManager = Bootstrap::getObjectManager();
        $objectManager->get(MutableScopeConfigInterface::class)->setValue(
            'checkout/klarna_kco/enable_b2b',
            $expected ? '0' : '1',
            ScopeInterface::SCOPE_STORE,
            $objectManager->get(StoreManagerInterface::class)->getStore()->getCode()
        );
        $response = $this->getCheckoutResponse();
        $response['customer'] = ['type' => $customerType];
        $this->stubOrderManagementSource($response);

        $tester = $this->runCommand();
        $display = $tester->getDisplay();

        static::assertSame(0, $tester->getStatusCode(), $display);
        static::assertStringContainsString('Source: Order Management', $display);
        static::assertStringContainsString('Outcome: created', $display);
        static::assertSame(
            $expected,
            $objectManager->get(KlarnaOrderRepositoryInterface::class)
                ->getByKlarnaOrderId(self::KUSTOM_ORDER_ID)
                ->isB2b()
        );
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function orderManagementCustomerTypeProvider(): array
    {
        $result = [];
        foreach (self::customerCaseProvider() as $name => [$case]) {
            $result[$name . ', person'] = [$case, 'person', false];
            $result[$name . ', organization'] = [$case, 'organization', true];
        }

        return $result;
    }

    /**
     * Dry run with the Order Management source: prints status, expiry and what would happen, writes nothing
     *
     * @param string $case
     *
     * @dataProvider customerCaseProvider
     * @magentoAppIsolation enabled
     * @magentoDbIsolation enabled
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store checkout/klarna_kco/guest_checkout 1
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/quote_setup1_single_simple_product.php
     */
    #[DataProvider('customerCaseProvider')]
    public function testDryRunWithTheOrderManagementSourceWritesNothing(string $case): void
    {
        $this->prepareQuote($case);
        $lockManagerMock = $this->createMock(LockManagerInterface::class);
        $lockManagerMock->expects(static::never())->method('lock');
        $objectManager = Bootstrap::getObjectManager();
        $objectManager->addSharedInstance(
            $objectManager->create(CreationLock::class, ['lockManager' => $lockManagerMock]),
            CreationLock::class
        );
        $this->stubOrderManagementSource($this->getCheckoutResponse(), ['expires_at' => '2020-01-01T00:00:00Z']);
        $this->orderManagementMock->expects(static::never())->method('updateMerchantReferences');
        $this->orderManagementMock->expects(static::never())->method('acknowledgeOrder');

        $tester = $this->runCommand(['--dry-run' => true]);
        $display = $tester->getDisplay();

        static::assertSame(0, $tester->getStatusCode(), $display);
        static::assertStringContainsString('Source: Order Management (Checkout returned 404)', $display);
        static::assertStringContainsString('OM status: AUTHORIZED', $display);
        static::assertStringContainsString('Warning: the Kustom authorization expired at', $display);
        static::assertStringContainsString('would attempt to create the order from Order Management', $display);
        static::assertStringContainsString('No order data was written', $display);
        static::assertSame(0, $this->getOrderCount());
        $this->assertNoKustomOrderRow();
        $this->assertNoPersonalData($display);
    }

    /**
     * Dry run with the Order Management source describes the state update by the Order Management status
     *
     * @param string $case
     * @param string $status
     * @param string $expectedText
     *
     * @dataProvider omMissingOrderDryRunProvider
     * @magentoAppIsolation enabled
     * @magentoDbIsolation enabled
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store checkout/klarna_kco/guest_checkout 1
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/quote_setup1_single_simple_product.php
     */
    #[DataProvider('omMissingOrderDryRunProvider')]
    public function testDryRunWithTheOrderManagementSourceDescribesStateUpdateByStatus(
        string $case,
        string $status,
        string $expectedText
    ): void {
        $this->prepareQuote($case);
        $this->stubOrderManagementSource($this->getCheckoutResponse(), ['status' => $status]);
        $this->orderManagementMock->expects(static::never())->method('updateMerchantReferences');
        $this->orderManagementMock->expects(static::never())->method('acknowledgeOrder');
        $this->orderManagementMock->expects(static::never())->method('cancelOrder');

        $tester = $this->runCommand(['--dry-run' => true]);
        $display = $tester->getDisplay();

        static::assertSame(0, $tester->getStatusCode(), $display);
        static::assertStringContainsString('OM status: ' . $status, $display);
        static::assertStringContainsString($expectedText, $display);
        static::assertSame(0, $this->getOrderCount());
        $this->assertNoKustomOrderRow();
    }

    /**
     * @return array<string, array<int, string>>
     */
    public static function omMissingOrderDryRunProvider(): array
    {
        $cases = [];
        foreach ([self::CASE_GUEST, self::CASE_CUSTOMER_TYPED_ADDRESS] as $case) {
            $cases[$case . ', authorized'] = [$case, 'AUTHORIZED', 'then send the merchant references'];
            $cases[$case . ', captured'] = [$case, 'CAPTURED', 'create the invoice when the order can be invoiced'];
            $cases[$case . ', cancelled'] = [$case, 'CANCELLED', 'then cancel the Magento order'];
        }

        return $cases;
    }

    /**
     * --dry-run of an existing order fails when Order Management cannot be read (the push would fail too)
     *
     * @param string $case
     * @param array<string, mixed> $omResponse
     * @param string $expectedText
     *
     * @dataProvider unreadableOrderManagementProvider
     * @magentoAppIsolation enabled
     * @magentoDbIsolation enabled
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/klarna_order_setup1_single_simple_product.php
     */
    #[DataProvider('unreadableOrderManagementProvider')]
    public function testDryRunOfAnExistingOrderFailsWhenOrderManagementCannotBeRead(
        string $case,
        array $omResponse,
        string $expectedText
    ): void {
        $this->prepareExistingOrder($case);
        $this->orderManagementMock->method('getOrder')->willReturn($omResponse);
        $this->orderManagementMock->expects(static::never())->method('acknowledgeOrder');

        $tester = $this->runCommand(['--dry-run' => true]);
        $display = $tester->getDisplay();

        static::assertSame(1, $tester->getStatusCode(), $display);
        static::assertStringContainsString('The push would fail: the Kustom order could not be read.', $display);
        static::assertStringContainsString($expectedText, $display);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function unreadableOrderManagementProvider(): array
    {
        $responses = [
            'unauthorized' => [['is_successful' => false, 'response_status_code' => 401], 'status code 401'],
            'server error' => [['is_successful' => false, 'response_status_code' => 503], 'status code 503'],
            'no status code' => [['is_successful' => false], 'status code unknown'],
        ];
        $cases = [];
        foreach ([self::CASE_GUEST, self::CASE_CUSTOMER_TYPED_ADDRESS] as $case) {
            foreach ($responses as $name => $response) {
                $cases[$case . ', ' . $name] = [$case, $response[0], $response[1]];
            }
        }

        return $cases;
    }

    /**
     * A Magento order that uses the reserved increment id of the quote exists but has no Kustom order row: the
     * creation returns that order without a row, so the state update cannot run. The command says so.
     *
     * @magentoAppIsolation enabled
     * @magentoDbIsolation enabled
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/order_setup1_single_simple_product.php
     */
    public function testOrderOfTheReservedIncrementIdWithoutKustomRowIsReportedClearly(): void
    {
        $objectManager = Bootstrap::getObjectManager();
        $magentoOrder = $objectManager->create(MagentoOrderFactory::class)->create()->loadByIncrementId('100000001');
        $kustomQuote = $objectManager->create(KustomQuoteFactory::class)->create();
        $kustomQuote->setQuoteId($magentoOrder->getQuoteId());
        $kustomQuote->setKlarnaCheckoutId(self::KUSTOM_ORDER_ID);
        $kustomQuote->setIsActive(true);
        $kustomQuote->save();
        $orderCount = $this->getOrderCount();
        $this->checkoutMock->method('getOrder')->willReturn($this->getCheckoutResponse());
        $this->stubOrderManagement();

        $tester = $this->runCommand();
        $display = $tester->getDisplay();

        static::assertSame(1, $tester->getStatusCode(), $display);
        static::assertStringContainsString('Outcome: update_failed', $display);
        static::assertStringContainsString('Note: A Magento order with the reserved increment id', $display);
        static::assertSame($orderCount, $this->getOrderCount());
        $this->assertNoKustomOrderRow();
    }

    /**
     * Stubs the Checkout API with a 404 and Order Management with the order derived from the Checkout response
     *
     * @param array<string, mixed> $checkoutResponse
     * @param array<string, mixed> $overrides Replaces keys of the Order Management response
     * @param bool $expectOneCheckoutRead The Checkout API is read exactly once (the 404 of the resolver)
     */
    private function stubOrderManagementSource(
        array $checkoutResponse,
        array $overrides = [],
        bool $expectOneCheckoutRead = false
    ): void {
        $this->checkoutMock->expects($expectOneCheckoutRead ? static::once() : static::any())->method('getOrder')
            ->willReturn(['is_successful' => false, 'response_status_code' => 404]);
        $this->orderManagementMock->method('getOrder')
            ->willReturn(array_replace($this->toOmResponse($checkoutResponse), $overrides));
        $this->orderManagementMock->method('updateMerchantReferences')->willReturn([]);
        $this->orderManagementMock->method('acknowledgeOrder')->willReturn(['is_successful' => true]);
    }

    /**
     * Derives an Order Management getOrder response from a Checkout one the way the two differ (OpenAPI specs and
     * key names observed in Playground responses): no order_tax_amount, merchant_requested, merchant_data,
     * merchant_reference2 or recurring keys; selected_shipping_option has method and the flat delivery keys instead
     * of shipping_method and delivery_details; extra Order Management keys. It does NOT prove that the real API
     * returns the same values.
     *
     * @param array<string, mixed> $checkout
     * @return array<string, mixed>
     */
    private function toOmResponse(array $checkout): array
    {
        $om = $checkout;
        foreach (['order_tax_amount', 'merchant_requested', 'merchant_data', 'merchant_reference2', 'recurring',
                     'recurring_token'] as $key) {
            unset($om[$key]);
        }

        if (isset($om['selected_shipping_option'])) {
            $option = $om['selected_shipping_option'];
            $option += ['name' => 'Shipping', 'type' => 'shipping'];
            if (isset($option['shipping_method'])) {
                $option['method'] = $option['shipping_method'];
                $details = $option['delivery_details'] ?? [];
                foreach (['carrier' => 'carrier', 'class' => 'class', 'product' => 'carrier_product',
                             'pickup_location' => 'location', 'timeslot' => 'timeslot'] as $from => $to) {
                    if (isset($details[$from])) {
                        $option[$to] = $details[$from];
                    }
                }
                unset($option['shipping_method'], $option['delivery_details']);
            }
            $om['selected_shipping_option'] = $option;
        }
        foreach (['billing_address', 'shipping_address'] as $key) {
            $om[$key]['attention'] = 'Attention';
        }

        // The Checkout status (checkout_complete) is no Order Management status
        $om['status'] = 'AUTHORIZED';

        return $om + [
            'is_successful' => true,
            'purchase_currency' => 'usd',
            'purchase_country' => 'US',
            'expires_at' => '2999-01-01T00:00:00Z',
            'original_order_amount' => $om['order_amount'],
            'captured_amount' => 0,
            'captures' => [],
            'klarna_reference' => '12345',
        ];
    }

    /**
     * @param string $case
     * @param int $customerId
     * @param \Magento\Sales\Model\Order $order
     */
    private function assertCustomer(string $case, int $customerId, \Magento\Sales\Model\Order $order): void
    {
        if ($case === self::CASE_GUEST) {
            static::assertNull($order->getCustomerId());
            static::assertSame(1, (int)$order->getCustomerIsGuest());

            return;
        }
        static::assertSame($customerId, (int)$order->getCustomerId());
        static::assertSame(0, (int)$order->getCustomerIsGuest());
    }

    /**
     * Turns the single simple product quote into a virtual-only or mixed cart. The core virtual product fixture is
     * required next to the quote fixture.
     *
     * @param string $cart
     */
    private function prepareCart(string $cart): void
    {
        if ($cart === self::CART_PHYSICAL) {
            return;
        }

        $objectManager = Bootstrap::getObjectManager();
        $quote = $this->loadFixtureQuote();
        if ($cart === self::CART_VIRTUAL) {
            foreach ($quote->getAllItems() as $item) {
                $quote->removeItem($item->getId());
            }
        }
        $quote->addProduct($objectManager->get(ProductRepositoryInterface::class)->get('virtual-product'), 1);
        $quote->getShippingAddress()->setCollectShippingRates(true);
        $quote->setTotalsCollectedFlag(false);
        $quote->collectTotals();
        $objectManager->get(QuoteResource::class)->save($quote);
        static::assertSame($cart === self::CART_VIRTUAL, (bool)$this->loadFixtureQuote()->isVirtual());
    }

    /**
     * The Checkout response for the cart: the fixed physical one, else the order lines and amount built from the
     * quote like the order items validation does
     *
     * @param string $cart
     * @return array<string, mixed>
     */
    private function buildCheckoutResponse(string $cart): array
    {
        $response = $this->getCheckoutResponse();
        if ($cart === self::CART_PHYSICAL) {
            return $response;
        }

        $quote = $this->loadFixtureQuote();
        $parameter = Bootstrap::getObjectManager()->create(Parameter::class);
        $parameter->getOrderLineProcessor()->processByQuote($parameter, $quote);
        $response['order_lines'] = array_map([$this, 'toMinorUnitLine'], $parameter->getOrderLines());
        unset($response['selected_shipping_option']);
        $response['order_amount'] = (int)round((float)$quote->getBaseGrandTotal() * 100);

        return $response;
    }

    /**
     * The order lines are sent in minor units as integers (the validations are typed for that)
     *
     * @param array<string, mixed> $line
     * @return array<string, mixed>
     */
    private function toMinorUnitLine(array $line): array
    {
        foreach (['unit_price', 'total_amount', 'total_discount_amount', 'total_tax_amount', 'tax_rate'] as $key) {
            if (isset($line[$key])) {
                $line[$key] = (int)round((float)$line[$key]);
            }
        }
        if (isset($line['quantity'])) {
            $line['quantity'] = (int)$line['quantity'];
        }

        return $line;
    }

    /**
     * What the order must look like: the totals, shipping and items of the quote
     *
     * @return array<string, mixed>
     */
    private function snapshotQuote(): array
    {
        $quote = $this->loadFixtureQuote();
        $items = [];
        foreach ($quote->getAllVisibleItems() as $item) {
            $items[$item->getSku()] = [(float)$item->getQty(), round((float)$item->getBaseRowTotal(), 2)];
        }
        ksort($items);
        $virtual = (bool)$quote->isVirtual();
        $address = $quote->getShippingAddress();

        return [
            'grand_total' => round((float)$quote->getBaseGrandTotal(), 2),
            'tax' => round((float)$quote->getBaseGrandTotal() - (float)$quote->getBaseSubtotal()
                - ($virtual ? 0.0 : (float)$address->getBaseShippingAmount()), 2),
            'virtual' => $virtual,
            'shipping_method' => $virtual ? null : $address->getShippingMethod(),
            'shipping_amount' => $virtual ? 0.0 : round((float)$address->getBaseShippingAmount(), 2),
            'items' => $items,
        ];
    }

    /**
     * @param array<string, mixed> $expected
     * @param \Magento\Sales\Model\Order $order
     */
    private function assertOrderMatchesSnapshot(array $expected, \Magento\Sales\Model\Order $order): void
    {
        $items = [];
        foreach ($order->getAllVisibleItems() as $item) {
            $items[$item->getSku()] = [(float)$item->getQtyOrdered(), round((float)$item->getBaseRowTotal(), 2)];
        }
        ksort($items);
        static::assertEquals($expected['items'], $items);
        static::assertEquals($expected['grand_total'], round((float)$order->getBaseGrandTotal(), 2));
        static::assertEquals($expected['virtual'], (bool)$order->getIsVirtual());
        static::assertEquals(
            $expected['tax'],
            round((float)$order->getBaseGrandTotal() - (float)$order->getBaseSubtotal()
                - (float)$order->getBaseShippingAmount(), 2)
        );
        static::assertEquals($expected['shipping_amount'], round((float)$order->getBaseShippingAmount(), 2));
        if ($expected['virtual']) {
            static::assertEmpty($order->getShippingMethod());
        } else {
            static::assertSame($expected['shipping_method'], $order->getShippingMethod());
        }
    }

    /**
     * Street, city, postcode, country and email of the order addresses must be the values of the Kustom response,
     * for a guest and for both logged-in cases (the saved address is replaced by them too; observed on both sources).
     * A logged-in customer keeps the account email on the order addresses.
     *
     * @param string $case
     * @param \Magento\Sales\Model\Order $order
     * @param bool $hasShippingAddress
     * @param array<string, string>|null $shippingOverride Expected shipping values that differ (pickup point)
     */
    private function assertOrderAddresses(
        string $case,
        \Magento\Sales\Model\Order $order,
        bool $hasShippingAddress,
        ?array $shippingOverride = null
    ): void {
        $kustom = [
            'street' => 'Street',
            'city' => 'City',
            'postcode' => '12345',
            'country' => 'US',
            'email' => $case === self::CASE_GUEST ? 'customer@example.com' : 'sdfds@sdfsd.de',
        ];
        static::assertSame($kustom, $this->addressValues($order->getBillingAddress()));
        if ($hasShippingAddress) {
            static::assertSame(
                $shippingOverride ? $shippingOverride + $kustom : $kustom,
                $this->addressValues($order->getShippingAddress())
            );
        }
    }

    /**
     * @param \Magento\Sales\Model\Order\Address|null $address
     * @return array<string, string>
     */
    private function addressValues($address): array
    {
        static::assertNotNull($address);

        return [
            'street' => implode(' ', (array)$address->getStreet()),
            'city' => (string)$address->getCity(),
            'postcode' => (string)$address->getPostcode(),
            'country' => (string)$address->getCountryId(),
            'email' => (string)$address->getEmail(),
        ];
    }

    /**
     * The KSS gateway row like the validate callback leaves it
     */
    private function createActiveGateway(): void
    {
        $objectManager = Bootstrap::getObjectManager();
        $gateway = $objectManager->create(ShippingMethodGatewayFactory::class)->create();
        $gateway->setKlarnaSessionId(self::KUSTOM_ORDER_ID);
        $gateway->setIsActive(true);
        $gateway->setShippingMethodId(self::KSS_METHOD_ID);
        $gateway->setName('KSS delivery');
        $gateway->setShippingAmount(5.0);
        $gateway->setTaxAmount(0);
        $gateway->setTaxRate(0);
        $gateway->setPickUpPointFlag(false);
        $gateway->setPickUpPointName('');
        $objectManager->get(ShippingMethodGatewayRepositoryInterface::class)->save($gateway);
    }

    /**
     * Checkout response of a KSS order (shipping line plus selected option with delivery details)
     *
     * @param string $delivery home|pickup
     * @return array<string, mixed>
     */
    private function buildKssCheckoutResponse(string $delivery): array
    {
        $details = ['carrier' => 'dhl', 'class' => 'economy', 'product' => ['identifier' => 'p1', 'name' => 'Parcel']];
        if ($delivery === 'pickup') {
            $details['pickup_location'] = [
                'id' => 'loc1',
                'name' => 'Pickup Point',
                'address' => [
                    'city' => 'PickupCity',
                    'country' => 'US',
                    'postal_code' => '54321',
                    'region' => 'California',
                    'street_address' => 'Pickup Street 1',
                ],
            ];
            $details['timeslot'] = ['id' => 't1', 'start' => '2030-01-01T08:00:00Z', 'end' => '2030-01-01T12:00:00Z'];
        }

        $response = $this->getCheckoutResponse();
        $response['order_lines'][] = [
            'name' => 'KSS delivery',
            'quantity' => 1,
            'reference' => self::KSS_METHOD_ID,
            'tax_rate' => 0,
            'total_amount' => 500,
            'total_discount_amount' => 0,
            'total_tax_amount' => 0,
            'type' => 'shipping_fee',
            'unit_price' => 500,
        ];
        $response['selected_shipping_option'] = [
            'id' => self::KSS_METHOD_ID,
            'name' => 'KSS delivery',
            'shipping_method' => $delivery === 'pickup' ? 'PickUpStore' : 'HomeDelivery',
            'price' => 500,
            'tax_amount' => 0,
            'tax_rate' => 0,
            'tms_reference' => 'tms-1',
            'tos_id' => 'tos-1',
            'delivery_details' => $details,
        ];

        return $response;
    }

    /**
     * @param array<string, mixed> $options
     * @return CommandTester
     */
    private function runCommand(array $options = []): CommandTester
    {
        $command = Bootstrap::getObjectManager()->create(PushCommand::class);
        $tester = new CommandTester($command);
        $tester->execute([PushCommand::ARGUMENT_KUSTOM_ORDER_ID => self::KUSTOM_ORDER_ID] + $options);

        return $tester;
    }

    /**
     * Turns the fixture quote (customer-assigned, typed address) into the requested case
     *
     * @param string $case
     * @return int Customer id of the quote, 0 for a guest
     */
    private function prepareQuote(string $case): int
    {
        if ($case === self::CASE_GUEST) {
            $this->turnFixtureQuoteIntoGuestQuote();

            return 0;
        }

        $quote = $this->loadFixtureQuote();
        $customerId = (int)$quote->getCustomerId();
        static::assertGreaterThan(0, $customerId, 'The fixture quote is not assigned to a customer');
        if ($case === self::CASE_CUSTOMER_SAVED_ADDRESS) {
            $this->attachSavedAddressToQuote($quote);
        }

        return $customerId;
    }

    /**
     * Turns the fixture order into the requested case: a guest order, or one of a logged-in customer
     *
     * @param string $case
     * @return int Customer id of the order, 0 for a guest
     */
    private function prepareExistingOrder(string $case): int
    {
        $order = $this->getFirstOrder();
        if ($case === self::CASE_GUEST) {
            $order->setCustomerId(null)->setCustomerIsGuest(1)->setCustomerGroupId(GroupInterface::NOT_LOGGED_IN_ID);
            Bootstrap::getObjectManager()->get(OrderRepositoryInterface::class)->save($order);

            return 0;
        }
        static::assertGreaterThan(0, (int)$order->getCustomerId(), 'The fixture order has no customer');

        return (int)$order->getCustomerId();
    }

    /**
     * The quote addresses point to an address saved in the customer address book (customer_address_id set)
     *
     * @param Quote $quote
     */
    private function attachSavedAddressToQuote(Quote $quote): void
    {
        $objectManager = Bootstrap::getObjectManager();
        $address = $objectManager->get(AddressInterfaceFactory::class)->create();
        $address->setCustomerId((int)$quote->getCustomerId())
            ->setFirstname('Saved')
            ->setLastname('Address')
            ->setStreet(['Saved str 1'])
            ->setCity('CityM')
            ->setPostcode('36104')
            ->setRegionId(12)
            ->setCountryId('US')
            ->setTelephone('3468676')
            ->setIsDefaultBilling(true)
            ->setIsDefaultShipping(true);
        $saved = $objectManager->get(AddressRepositoryInterface::class)->save($address);

        $quote->getBillingAddress()->setCustomerAddressId($saved->getId());
        $quote->getShippingAddress()->setCustomerAddressId($saved->getId());
        $objectManager->get(QuoteResource::class)->save($quote);
    }

    /**
     * @return Quote
     */
    private function loadFixtureQuote(): Quote
    {
        $objectManager = Bootstrap::getObjectManager();
        $quote = $objectManager->create(Quote::class);
        $objectManager->get(QuoteResource::class)->load($quote, '100000001', 'reserved_order_id');
        static::assertNotEmpty($quote->getId(), 'Fixture quote not found');

        return $quote;
    }

    /**
     * The shared fixture assigns a customer; drop it so the quote is placed as a guest.
     */
    private function turnFixtureQuoteIntoGuestQuote(): void
    {
        $quote = $this->loadFixtureQuote();
        $quote->setCustomerId(null)
            ->setCustomerIsGuest(true)
            ->setCustomerGroupId(GroupInterface::NOT_LOGGED_IN_ID)
            ->setCustomerEmail('guest@example.com')
            ->setCheckoutMethod(Onepage::METHOD_GUEST);
        Bootstrap::getObjectManager()->get(QuoteResource::class)->save($quote);
    }

    /**
     * @param int $storeId
     */
    private function moveQuoteToStore(int $storeId): void
    {
        $quote = $this->loadFixtureQuote();
        $quote->setStoreId($storeId);
        // Shipping rates and totals depend on the store: collect them again so the quote keeps its flat rate
        $quote->getShippingAddress()
            ->setCollectShippingRates(true)
            ->collectShippingRates()
            ->setShippingMethod('flatrate_flatrate');
        $quote->setTotalsCollectedFlag(false);
        $quote->collectTotals();
        Bootstrap::getObjectManager()->get(QuoteResource::class)->save($quote);
        static::assertSame(
            'flatrate_flatrate',
            $this->loadFixtureQuote()->getShippingAddress()->getShippingMethod(),
            'The quote lost its shipping method in the second store view'
        );
    }

    /**
     * Stubbing the Order Management calls the push logic makes for an order
     */
    private function stubOrderManagement(): void
    {
        $this->orderManagementMock->method('getOrder')->willReturn([
            'order_id' => self::KUSTOM_ORDER_ID,
            'captured_amount' => 0,
            'captures' => [],
            'klarna_reference' => '12345',
        ]);
        $this->orderManagementMock->method('updateMerchantReferences')->willReturn([]);
        $this->orderManagementMock->method('acknowledgeOrder')->willReturn(['is_successful' => true]);
    }

    /**
     * @param string $display
     */
    private function assertNoPersonalData(string $display): void
    {
        foreach (self::PERSONAL_DATA as $value) {
            static::assertStringNotContainsString($value, $display);
        }
    }

    /**
     * The Kustom order row (klarna_core_order) is only written when an order is created
     */
    private function assertNoKustomOrderRow(): void
    {
        $repository = Bootstrap::getObjectManager()->get(KlarnaOrderRepositoryInterface::class);
        try {
            $repository->getByKlarnaOrderId(self::KUSTOM_ORDER_ID);
            static::fail('A Kustom order row exists');
        } catch (NoSuchEntityException $exception) {
            static::assertNotEmpty($exception->getMessage());
        }
    }

    /**
     * @return int
     */
    private function getOrderCount(): int
    {
        return (int)Bootstrap::getObjectManager()->get(OrderCollectionFactory::class)->create()->getSize();
    }

    /**
     * @return \Magento\Sales\Model\Order
     */
    private function getFirstOrder(): \Magento\Sales\Model\Order
    {
        return Bootstrap::getObjectManager()->get(OrderCollectionFactory::class)->create()->getFirstItem();
    }

    /**
     * @return array<string, mixed>
     */
    private function getCheckoutResponse(): array
    {
        $address = [
            'city' => 'City',
            'country' => 'US',
            'email' => 'customer@example.com',
            'family_name' => 'Lastname',
            'given_name' => 'Firstname',
            'phone' => '040123456',
            'postal_code' => '12345',
            'street_address' => 'Street',
            'region' => 'California',
        ];

        return [
            'billing_address' => $address,
            'shipping_address' => $address,
            'order_id' => self::KUSTOM_ORDER_ID,
            'is_successful' => true,
            'order_lines' => [
                [
                    'image_url' => '',
                    'name' => 'Simple Product',
                    'product_url' => 'http://localhost/index.php/simple-product.html',
                    'quantity' => 1,
                    'reference' => 'simple',
                    'tax_rate' => 0,
                    'total_amount' => 1000,
                    'total_discount_amount' => 0,
                    'total_tax_amount' => 0,
                    'type' => 'physical',
                    'unit_price' => 1000,
                ],
            ],
            'selected_shipping_option' => [
                'id' => 'flatrate_flatrate',
                'price' => 500,
                'tax_amount' => 0,
                'tax_rate' => 0,
            ],
            'order_amount' => 1500,
            'status' => 'checkout_complete',
        ];
    }
}
