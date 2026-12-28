<?php

/**
 * Copyright © Kustom AB
 *
 * For the full copyright and license information, please view the NOTICE
 * and LICENSE files that were distributed with this source code.
 */

declare(strict_types=1);

namespace Klarna\Kco\Test\Integration\Model\Order;

use Klarna\AdminSettings\Model\Configurations\Kco\Checkout as CheckoutConfiguration;
use Klarna\Backend\Model\Api\Rest\Service\Ordermanagement;
use Klarna\Base\Model\OrderRepository as KustomOrderRepository;
use Klarna\Kco\Model\Api\Rest\Service\Checkout;
use Klarna\Kco\Model\Order\CreationLock;
use Klarna\Kco\Model\Order\Order;
use Klarna\Kco\Model\Order\PushProcessor;
use Klarna\Kco\Model\Order\PushResult;
use Magento\Checkout\Model\Type\Onepage;
use Magento\Customer\Api\AddressRepositoryInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\AddressInterfaceFactory;
use Magento\Customer\Api\Data\GroupInterface;
use Magento\Framework\App\Config\MutableScopeConfigInterface;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\AlreadyExistsException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Quote\Model\CartLockedException;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\ResourceModel\Quote as QuoteResource;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The push logic without HTTP (real DI, real tables). Only the Checkout GET and the Order Management calls are
 * stubbed, like in the push controller tests.
 *
 * The annotations sit on each test (class-level ones are not applied in the integration runner).
 */
class PushProcessorTest extends TestCase
{
    private const KUSTOM_ORDER_ID = '123456-1234-1234-1234-1234567890';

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
     * A missing order is created from the Checkout API and acknowledged, for a guest and a logged-in customer
     *
     * @param bool $guest
     *
     * @dataProvider customerTypeProvider
     * @magentoAppIsolation enabled
     * @magentoDbIsolation enabled
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store checkout/klarna_kco/guest_checkout 1
     * @magentoConfigFixture current_store general/region/state_required ''
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/quote_setup1_single_simple_product.php
     */
    #[DataProvider('customerTypeProvider')]
    public function testProcessCreatesTheMissingOrder(bool $guest): void
    {
        if ($guest) {
            $this->turnFixtureQuoteIntoGuestQuote();
        }
        $this->checkoutMock->method('getOrder')->willReturn($this->getCheckoutResponse());
        $this->stubOrderManagement();
        $this->orderManagementMock->expects(static::atLeastOnce())->method('acknowledgeOrder');

        $result = $this->createProcessor()->process(self::KUSTOM_ORDER_ID);

        static::assertSame(PushResult::OUTCOME_CREATED, $result->getOutcome());
        static::assertTrue($result->isSuccessful());
        static::assertSame('100000001', $result->getIncrementId());
        static::assertNull($result->getException());
        static::assertSame(1, $this->getOrderCount());

        $order = $this->getFirstOrder();
        static::assertSame('100000001', $order->getIncrementId());
        static::assertSame(self::KUSTOM_ORDER_ID, $order->getPayment()->getLastTransId());
        if ($guest) {
            static::assertNull($order->getCustomerId());
            static::assertSame(1, (int)$order->getCustomerIsGuest());
        } else {
            static::assertNotEmpty($order->getCustomerId());
            static::assertSame(0, (int)$order->getCustomerIsGuest());
        }
    }

    /**
     * @return array<string, array<int, bool>>
     */
    public static function customerTypeProvider(): array
    {
        return [
            'guest' => [true],
            'logged-in customer' => [false],
        ];
    }

    /**
     * A given source replaces the Checkout read: the order is created from it, the reservation id is its order id
     *
     * @param bool $guest
     *
     * @dataProvider customerTypeProvider
     * @magentoAppIsolation enabled
     * @magentoDbIsolation enabled
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store checkout/klarna_kco/guest_checkout 1
     * @magentoConfigFixture current_store general/region/state_required ''
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/quote_setup1_single_simple_product.php
     */
    #[DataProvider('customerTypeProvider')]
    public function testProcessCreatesTheMissingOrderFromAGivenSource(bool $guest): void
    {
        if ($guest) {
            $this->turnFixtureQuoteIntoGuestQuote();
        }
        $this->checkoutMock->expects(static::never())->method('getOrder');
        $this->stubOrderManagement();
        $this->orderManagementMock->expects(static::atLeastOnce())->method('acknowledgeOrder');
        $source = $this->getCheckoutResponse();
        unset($source['is_successful']);

        $result = $this->createProcessor()->process(self::KUSTOM_ORDER_ID, new DataObject($source));

        static::assertSame(PushResult::OUTCOME_CREATED, $result->getOutcome());
        static::assertSame('100000001', $result->getIncrementId());
        static::assertSame(1, $this->getOrderCount());
        $order = $this->getFirstOrder();
        static::assertSame(self::KUSTOM_ORDER_ID, $order->getPayment()->getLastTransId());
        if ($guest) {
            static::assertNull($order->getCustomerId());
            static::assertSame(1, (int)$order->getCustomerIsGuest());
        } else {
            static::assertNotEmpty($order->getCustomerId());
            static::assertSame(0, (int)$order->getCustomerIsGuest());
        }

        $kustomOrder = Bootstrap::getObjectManager()->get(KustomOrderRepository::class)
            ->getByKlarnaOrderId(self::KUSTOM_ORDER_ID);
        static::assertNotEmpty($kustomOrder->getId());
        static::assertSame(self::KUSTOM_ORDER_ID, $kustomOrder->getReservationId());
    }

    /**
     * Without a source the order class reads the Checkout API as before; with one it is asked to use the source
     *
     * @param bool $withSource
     *
     * @dataProvider sourceProvider
     * @magentoAppIsolation enabled
     * @magentoDbIsolation enabled
     */
    #[DataProvider('sourceProvider')]
    public function testProcessCallsTheMatchingCreationMethod(bool $withSource): void
    {
        $source = new DataObject(['order_id' => self::KUSTOM_ORDER_ID]);
        $order = $this->createMock(\Magento\Sales\Model\Order::class);
        $order->method('getIncrementId')->willReturn('100000001');
        $checkoutOrder = $this->createMock(Order::class);
        $checkoutOrder->method('isMagentoOrderExists')->willReturn(false);
        $checkoutOrder->method('getMagentoOrder')->willReturn($order);
        if ($withSource) {
            $checkoutOrder->expects(static::once())->method('createMagentoOrderFromSource')
                ->with(self::KUSTOM_ORDER_ID, $source);
            $checkoutOrder->expects(static::never())->method('createMagentoOrder');
        } else {
            $checkoutOrder->expects(static::once())->method('createMagentoOrder')->with(self::KUSTOM_ORDER_ID);
            $checkoutOrder->expects(static::never())->method('createMagentoOrderFromSource');
        }

        $result = $this->createProcessor(['checkoutOrder' => $checkoutOrder])
            ->process(self::KUSTOM_ORDER_ID, $withSource ? $source : null);

        static::assertSame(PushResult::OUTCOME_CREATED, $result->getOutcome());
    }

    /**
     * @return array<string, array<int, bool>>
     */
    public static function sourceProvider(): array
    {
        return [
            'without source' => [false],
            'with source' => [true],
        ];
    }

    /**
     * An existing order only gets its state updated (acknowledged): nothing is created
     *
     * @magentoAppIsolation enabled
     * @magentoDbIsolation enabled
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/klarna_order_setup1_single_simple_product.php
     */
    public function testProcessOnlyUpdatesTheStateOfAnExistingOrder(): void
    {
        $orderCount = $this->getOrderCount();
        $this->checkoutMock->expects(static::never())->method('getOrder');
        $this->stubOrderManagement();
        $this->orderManagementMock->expects(static::atLeastOnce())->method('acknowledgeOrder');

        $result = $this->createProcessor()->process(self::KUSTOM_ORDER_ID);

        static::assertSame(PushResult::OUTCOME_UPDATED, $result->getOutcome());
        static::assertTrue($result->isSuccessful());
        static::assertSame('100000001', $result->getIncrementId());
        static::assertSame($orderCount, $this->getOrderCount());
    }

    /**
     * A concurrent request created the order between the first check and the lock: no second order, state updated
     *
     * @param bool $throwAlreadyExists
     *
     * @dataProvider concurrentCreationProvider
     * @magentoAppIsolation enabled
     * @magentoDbIsolation enabled
     */
    #[DataProvider('concurrentCreationProvider')]
    public function testProcessReportsAnOrderCreatedByAConcurrentRequest(bool $throwAlreadyExists): void
    {
        $order = $this->createMock(\Magento\Sales\Model\Order::class);
        $order->method('getIncrementId')->willReturn('100000001');

        $checkoutOrder = $this->createMock(Order::class);
        $checkoutOrder->method('isMagentoOrderExists')->willReturn(!$throwAlreadyExists);
        if ($throwAlreadyExists) {
            $checkoutOrder->method('createMagentoOrder')
                ->willThrowException(new AlreadyExistsException(__('Already exists')));
        } else {
            $checkoutOrder->expects(static::never())->method('createMagentoOrder');
        }
        $checkoutOrder->expects(static::once())->method('updateOrderState')->with(self::KUSTOM_ORDER_ID);
        $checkoutOrder->expects(static::never())->method('sendCustomerMail');
        $checkoutOrder->method('getMagentoOrder')->willReturn($order);

        $result = $this->createProcessor(['checkoutOrder' => $checkoutOrder])->process(self::KUSTOM_ORDER_ID);

        static::assertSame(PushResult::OUTCOME_ALREADY_EXISTED, $result->getOutcome());
        static::assertTrue($result->isSuccessful());
        static::assertSame('100000001', $result->getIncrementId());
    }

    /**
     * @return array<string, array<int, bool>>
     */
    public static function concurrentCreationProvider(): array
    {
        return [
            'order found by the re-check under the lock' => [false],
            'already exists exception while creating' => [true],
        ];
    }

    /**
     * A concurrent request holds the creation lock: nothing is read from Kustom, nothing is created
     *
     * @magentoAppIsolation enabled
     * @magentoDbIsolation enabled
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/quote_setup1_single_simple_product.php
     */
    public function testProcessReturnsBusyWhenAConcurrentRequestHoldsTheCreationLock(): void
    {
        $lockManagerMock = $this->createMock(LockManagerInterface::class);
        $lockManagerMock->method('lock')->willReturn(false);
        $lockManagerMock->expects(static::never())->method('unlock');
        $creationLock = Bootstrap::getObjectManager()
            ->create(CreationLock::class, ['lockManager' => $lockManagerMock]);

        $this->checkoutMock->expects(static::never())->method('getOrder');
        $this->orderManagementMock->expects(static::never())->method('acknowledgeOrder');

        $result = $this->createProcessor(['creationLock' => $creationLock])->process(self::KUSTOM_ORDER_ID);

        static::assertSame(PushResult::OUTCOME_BUSY, $result->getOutcome());
        static::assertFalse($result->isSuccessful());
        static::assertNull($result->getIncrementId());
        static::assertNull($result->getException());
        static::assertSame(0, $this->getOrderCount());
    }

    /**
     * A locked cart is busy too, and the result carries the original exception
     */
    public function testProcessReturnsBusyWithTheOriginalExceptionWhenTheCartIsLocked(): void
    {
        $exception = new CartLockedException(__('The cart is locked for processing. Please try again later.'));
        $checkoutOrder = $this->createMock(Order::class);
        $checkoutOrder->method('isMagentoOrderExists')->willReturn(false);
        $checkoutOrder->method('createMagentoOrder')->willThrowException($exception);
        $checkoutOrder->expects(static::never())->method('updateOrderState');
        $checkoutOrder->expects(static::never())->method('sendCustomerMail');

        $result = $this->createProcessor(['checkoutOrder' => $checkoutOrder])->process(self::KUSTOM_ORDER_ID);

        static::assertSame(PushResult::OUTCOME_BUSY, $result->getOutcome());
        static::assertFalse($result->isSuccessful());
        static::assertSame($exception, $result->getException());
    }

    /**
     * Kustom cannot deliver the checkout: the creation fails and no order is left behind
     *
     * @param bool $guest
     *
     * @dataProvider customerTypeProvider
     * @magentoAppIsolation enabled
     * @magentoDbIsolation enabled
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store checkout/klarna_kco/guest_checkout 1
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/quote_setup1_single_simple_product.php
     */
    #[DataProvider('customerTypeProvider')]
    public function testProcessReportsAFailedOrderCreation(bool $guest): void
    {
        if ($guest) {
            $this->turnFixtureQuoteIntoGuestQuote();
        }
        $this->checkoutMock->method('getOrder')->willThrowException(new LocalizedException(__('Test error')));
        $this->stubOrderManagement();
        $this->orderManagementMock->expects(static::never())->method('acknowledgeOrder');
        $this->orderManagementMock->expects(static::never())->method('cancelOrder');

        $result = $this->createProcessor()->process(self::KUSTOM_ORDER_ID);

        static::assertSame(PushResult::OUTCOME_CREATE_FAILED, $result->getOutcome());
        static::assertFalse($result->isSuccessful());
        static::assertNull($result->getIncrementId());
        static::assertSame('Test error', $result->getException()->getMessage());
        static::assertSame(0, $this->getOrderCount());
    }

    /**
     * The order exists, but the acknowledge fails: the result tells it and the order is not cancelled
     *
     * @magentoAppIsolation enabled
     * @magentoDbIsolation enabled
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/klarna_order_setup1_single_simple_product.php
     */
    public function testProcessReportsAFailedAcknowledge(): void
    {
        $this->orderManagementMock->method('getOrder')->willReturn([
            'captured_amount' => 0,
            'captures' => [],
            'klarna_reference' => '12345',
        ]);
        $this->orderManagementMock->method('updateMerchantReferences')
            ->willThrowException(new LocalizedException(__('Test error')));
        $this->orderManagementMock->expects(static::never())->method('cancelOrder');

        $result = $this->createProcessor()->process(self::KUSTOM_ORDER_ID);

        static::assertSame(PushResult::OUTCOME_UPDATE_FAILED, $result->getOutcome());
        static::assertFalse($result->isSuccessful());
        static::assertNull($result->getIncrementId());
        static::assertSame('Test error', $result->getException()->getMessage());
    }

    /**
     * The B2B flag of the Kustom order row follows the customer type of the Kustom order, not the B2B setting,
     * and a repeated push does not change it
     *
     * @param bool $guest
     * @param bool $b2bEnabled
     * @param array<string, string>|null $customer
     * @param bool $expected
     *
     * @dataProvider b2bFlagProvider
     * @magentoAppIsolation enabled
     * @magentoDbIsolation enabled
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store checkout/klarna_kco/guest_checkout 1
     * @magentoConfigFixture current_store general/region/state_required ''
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/quote_setup1_single_simple_product.php
     */
    #[DataProvider('b2bFlagProvider')]
    public function testProcessStoresTheB2bFlagFromTheCustomerType(
        bool $guest,
        bool $b2bEnabled,
        ?array $customer,
        bool $expected
    ): void {
        if ($guest) {
            $this->turnFixtureQuoteIntoGuestQuote();
        }
        $this->setB2bEnabled($b2bEnabled);
        $response = $this->getCheckoutResponse();
        if ($customer !== null) {
            $response['customer'] = $customer;
        }
        $this->checkoutMock->method('getOrder')->willReturn($response);
        $this->stubOrderManagement();

        $result = $this->createProcessor()->process(self::KUSTOM_ORDER_ID);

        static::assertSame(PushResult::OUTCOME_CREATED, $result->getOutcome());
        static::assertSame($expected, $this->getKustomOrderB2bFlag());

        $result = $this->createProcessor()->process(self::KUSTOM_ORDER_ID);

        static::assertSame(PushResult::OUTCOME_UPDATED, $result->getOutcome());
        static::assertSame($expected, $this->getKustomOrderB2bFlag());
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function b2bFlagProvider(): array
    {
        $person = ['type' => 'person'];
        $organization = ['type' => 'organization'];
        $personWithOrganizationData = [
            'type' => 'person',
            'organization_name' => 'Company',
            'organization_registration_id' => '556000-0000',
        ];
        $cases = [
            'B2B on, person' => [true, $person, false],
            'B2B on, organization' => [true, $organization, true],
            'B2B on, type missing' => [true, null, false],
            'B2B on, person with organization data' => [true, $personWithOrganizationData, false],
            'B2B off, person' => [false, $person, false],
            'B2B off, organization' => [false, $organization, true],
            'B2B off, type missing' => [false, null, false],
        ];

        $result = [];
        foreach (['guest' => true, 'logged-in' => false] as $label => $guest) {
            foreach ($cases as $name => $case) {
                $result[$label . ', ' . $name] = [$guest, ...$case];
            }
        }

        return $result;
    }

    /**
     * A logged-in customer with a company on the default billing address who buys as a person is not a B2B order
     *
     * @magentoAppIsolation enabled
     * @magentoDbIsolation enabled
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store general/region/state_required ''
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/quote_setup1_single_simple_product.php
     */
    public function testProcessIgnoresTheCompanyOfACustomerWhoBuysAsPerson(): void
    {
        $this->addDefaultBillingAddressWithCompany();
        $this->setB2bEnabled(true);
        $response = $this->getCheckoutResponse();
        $response['customer'] = ['type' => 'person'];
        $this->checkoutMock->method('getOrder')->willReturn($response);
        $this->stubOrderManagement();

        $result = $this->createProcessor()->process(self::KUSTOM_ORDER_ID);

        static::assertSame(PushResult::OUTCOME_CREATED, $result->getOutcome());
        static::assertFalse($this->getKustomOrderB2bFlag());
    }

    /**
     * @param array<string, object> $arguments
     * @return PushProcessor
     */
    private function createProcessor(array $arguments = []): PushProcessor
    {
        return Bootstrap::getObjectManager()->create(PushProcessor::class, $arguments);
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
     * The shared fixture assigns a customer; drop it so the quote is placed as a guest.
     */
    private function turnFixtureQuoteIntoGuestQuote(): void
    {
        $objectManager = Bootstrap::getObjectManager();
        $quoteResource = $objectManager->get(QuoteResource::class);
        $quote = $objectManager->create(Quote::class);
        $quoteResource->load($quote, '100000001', 'reserved_order_id');
        static::assertNotEmpty($quote->getId(), 'Fixture quote not found');

        $quote->setCustomerId(null)
            ->setCustomerIsGuest(true)
            ->setCustomerGroupId(GroupInterface::NOT_LOGGED_IN_ID)
            ->setCustomerEmail('guest@example.com')
            ->setCheckoutMethod(Onepage::METHOD_GUEST);
        $quoteResource->save($quote);
    }

    /**
     * Set the B2B setting of the current store and check that the module reads it back
     *
     * @param bool $enabled
     */
    private function setB2bEnabled(bool $enabled): void
    {
        $objectManager = Bootstrap::getObjectManager();
        $store = $objectManager->get(StoreManagerInterface::class)->getStore();
        $objectManager->get(MutableScopeConfigInterface::class)->setValue(
            'checkout/klarna_kco/enable_b2b',
            $enabled ? '1' : '0',
            ScopeInterface::SCOPE_STORE,
            $store->getCode()
        );
        static::assertSame($enabled, $objectManager->get(CheckoutConfiguration::class)->isB2bEnabled($store));
    }

    /**
     * Give the fixture customer a default billing address with a company
     */
    private function addDefaultBillingAddressWithCompany(): void
    {
        $objectManager = Bootstrap::getObjectManager();
        $customer = $objectManager->get(CustomerRepositoryInterface::class)->get('sdfds@sdfsd.de');
        $address = $objectManager->get(AddressInterfaceFactory::class)->create();
        $address->setCustomerId($customer->getId())
            ->setFirstname('Firstname')
            ->setLastname('Lastname')
            ->setCompany('Company')
            ->setStreet(['Street'])
            ->setCity('City')
            ->setRegionId(12)
            ->setPostcode('36104')
            ->setCountryId('US')
            ->setTelephone('040123456')
            ->setIsDefaultBilling(true);
        $objectManager->get(AddressRepositoryInterface::class)->save($address);
    }

    /**
     * @return bool
     */
    private function getKustomOrderB2bFlag(): bool
    {
        return Bootstrap::getObjectManager()->get(KustomOrderRepository::class)
            ->getByKlarnaOrderId(self::KUSTOM_ORDER_ID)
            ->isB2b();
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
