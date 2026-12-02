<?php
/**
 * Copyright © Kustom AB
 *
 * For the full copyright and license information, please view the NOTICE
 * and LICENSE files that were distributed with this source code.
 */
declare(strict_types=1);

namespace Klarna\Kco\Test\Unit\Model\Order\Recovery;

use Klarna\Backend\Api\ApiInterface as OmApiInterface;
use Klarna\Backend\Model\Api\Factory as OrderManagementFactory;
use Klarna\Base\Exception as KlarnaException;
use Klarna\Kco\Model\Api\Rest\Service\Checkout;
use Klarna\Kco\Model\Order\Recovery\OmOrderAdapter;
use Klarna\Kco\Model\Order\Recovery\ResolvedSource;
use Klarna\Kco\Model\Order\Recovery\SourceResolver;
use Magento\Framework\DataObject;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Quote\Api\Data\CurrencyInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * @coversDefaultClass \Klarna\Kco\Model\Order\Recovery\SourceResolver
 */
class SourceResolverTest extends TestCase
{
    private const ID = 'ee9f2c1a-0000-4000-8000-000000000001';

    /**
     * @var Checkout|MockObject
     */
    private $checkoutApi;
    /**
     * @var OrderManagementFactory|MockObject
     */
    private $factory;
    /**
     * @var OmOrderAdapter|MockObject
     */
    private $adapter;
    /**
     * @var OmApiInterface|MockObject
     */
    private $omApi;
    /**
     * @var SourceResolver
     */
    private SourceResolver $resolver;
    /**
     * @var CartInterface
     */
    private CartInterface $quote;

    protected function setUp(): void
    {
        $this->checkoutApi = $this->createMock(Checkout::class);
        $this->factory = $this->createMock(OrderManagementFactory::class);
        $this->adapter = $this->createMock(OmOrderAdapter::class);
        $this->omApi = $this->createMock(OmApiInterface::class);

        $store = $this->createMock(StoreInterface::class);
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->with(7)->willReturn($store);
        $this->factory->method('createOmApi')->with('klarna_kco', 'SEK', $store)->willReturn($this->omApi);

        $currency = $this->createMock(CurrencyInterface::class);
        $currency->method('getBaseCurrencyCode')->willReturn('SEK');
        $this->quote = $this->createMock(CartInterface::class);
        $this->quote->method('getCurrency')->willReturn($currency);
        $this->quote->method('getStoreId')->willReturn(7);

        $this->resolver = new SourceResolver($this->checkoutApi, $this->factory, $this->adapter, $storeManager);
    }

    /**
     * @covers ::resolve
     */
    public function testCheckoutSuccessUsesNoOrderManagement(): void
    {
        $this->checkoutApi->expects($this->once())->method('getOrder')->with(self::ID, 'SEK')
            ->willReturn(['is_successful' => true, 'status' => 'checkout_complete']);
        $this->omApi->expects($this->never())->method('getPlacedKlarnaOrder');

        $result = $this->resolver->resolve(self::ID, $this->quote);

        $this->assertSame(ResolvedSource::KIND_CHECKOUT, $result->getKind());
        $this->assertSame('checkout_complete', $result->getCheckoutStatus());
    }

    /**
     * Checkout errors other than 404 give no source: the processor then runs exactly like the push
     *
     * @covers ::resolve
     * @dataProvider checkoutErrorProvider
     *
     * @param array  $response
     * @param string $code
     */
    #[DataProvider('checkoutErrorProvider')]
    public function testOtherCheckoutErrorsGiveNoSource(array $response, string $code): void
    {
        $this->checkoutApi->method('getOrder')->willReturn($response);
        $this->omApi->expects($this->never())->method('getPlacedKlarnaOrder');

        $result = $this->resolver->resolve(self::ID, $this->quote);

        $this->assertSame(ResolvedSource::KIND_ERROR, $result->getKind());
        $this->assertSame(ResolvedSource::FAILED_CHECKOUT, $result->getFailedSource());
        $this->assertSame($code, $result->getStatusCode());
        $this->assertStringContainsString($code, (string)$result->getMessage());
    }

    /**
     * @return array
     */
    public static function checkoutErrorProvider(): array
    {
        return [
            'server error' => [['is_successful' => false, 'response_status_code' => 500], '500'],
            'unauthorized without status' => [['exception_code' => 401], '401'],
            'nothing known' => [[], 'unknown'],
        ];
    }

    /**
     * @covers ::resolve
     */
    public function testCheckoutExceptionGivesNoSource(): void
    {
        $this->checkoutApi->method('getOrder')->willThrowException(new KlarnaException(__('Boom')));

        $result = $this->resolver->resolve(self::ID, $this->quote);

        $this->assertSame(ResolvedSource::KIND_ERROR, $result->getKind());
        $this->assertSame(ResolvedSource::FAILED_CHECKOUT, $result->getFailedSource());
        $this->assertSame('Boom', $result->getMessage());
    }

    /**
     * @covers ::resolve
     * @dataProvider creatableStatusProvider
     *
     * @param string $status
     */
    #[DataProvider('creatableStatusProvider')]
    public function testCheckout404UsesOrderManagementForCreatableStatuses(string $status): void
    {
        $mapped = new DataObject(['order_id' => self::ID]);
        $omResponse = new DataObject(
            ['is_successful' => true, 'status' => $status, 'expires_at' => '2026-10-01T00:00:00Z']
        );
        $this->checkout404();
        $this->omApi->method('getPlacedKlarnaOrder')->with(self::ID)->willReturn($omResponse);
        $this->adapter->expects($this->once())->method('toCheckoutOrder')
            ->with($omResponse, self::ID, $this->quote)->willReturn($mapped);

        $result = $this->resolver->resolve(self::ID, $this->quote);

        $this->assertSame(ResolvedSource::KIND_ORDER_MANAGEMENT, $result->getKind());
        $this->assertSame($mapped, $result->getOrder());
        $this->assertSame($status, $result->getOmStatus());
        $this->assertSame('2026-10-01T00:00:00Z', $result->getExpiresAt());
    }

    /**
     * @return array
     */
    public static function creatableStatusProvider(): array
    {
        return [
            'authorized' => ['AUTHORIZED'],
            'part captured' => ['PART_CAPTURED'],
            'captured' => ['CAPTURED'],
            'cancelled' => ['CANCELLED'],
        ];
    }

    /**
     * Refused by status, also when expires_at is missing; the adapter is never called
     *
     * @covers ::resolve
     * @dataProvider refusedStatusProvider
     *
     * @param string $status
     */
    #[DataProvider('refusedStatusProvider')]
    public function testExpiredAndClosedAreRefusedByStatus(string $status): void
    {
        $this->checkout404();
        $this->omApi->method('getPlacedKlarnaOrder')->willReturn(
            new DataObject(['is_successful' => true, 'status' => $status])
        );
        $this->adapter->expects($this->never())->method('toCheckoutOrder');

        $result = $this->resolver->resolve(self::ID, $this->quote);

        $this->assertSame(ResolvedSource::KIND_REFUSED, $result->getKind());
        $this->assertNull($result->getOrder());
        $this->assertSame($status, $result->getOmStatus());
        $this->assertStringContainsString('Order Management status is ' . $status, (string)$result->getMessage());
        $this->assertStringContainsString('Nothing was created', (string)$result->getMessage());
    }

    /**
     * @return array
     */
    public static function refusedStatusProvider(): array
    {
        return ['expired' => ['EXPIRED'], 'closed' => ['CLOSED']];
    }

    /**
     * @covers ::resolve
     */
    public function testCapturedWithPastExpiryIsNotRefused(): void
    {
        $this->checkout404();
        $this->omApi->method('getPlacedKlarnaOrder')->willReturn(
            new DataObject(['is_successful' => true, 'status' => 'CAPTURED', 'expires_at' => '2020-01-01T00:00:00Z'])
        );
        $this->adapter->method('toCheckoutOrder')->willReturn(new DataObject());

        $result = $this->resolver->resolve(self::ID, $this->quote);

        $this->assertSame(ResolvedSource::KIND_ORDER_MANAGEMENT, $result->getKind());
        $this->assertSame('2020-01-01T00:00:00Z', $result->getExpiresAt());
    }

    /**
     * @covers ::resolve
     * @dataProvider unknownStatusProvider
     *
     * @param array $data
     */
    #[DataProvider('unknownStatusProvider')]
    public function testMissingOrUnknownStatusIsAnError(array $data): void
    {
        $this->checkout404();
        $this->omApi->method('getPlacedKlarnaOrder')->willReturn(new DataObject(['is_successful' => true] + $data));
        $this->adapter->expects($this->never())->method('toCheckoutOrder');

        $result = $this->resolver->resolve(self::ID, $this->quote);

        $this->assertSame(ResolvedSource::KIND_ERROR, $result->getKind());
        $this->assertSame(ResolvedSource::FAILED_ORDER_MANAGEMENT, $result->getFailedSource());
        $this->assertSame('Unknown Order Management status.', $result->getMessage());
        $this->assertSame($data['status'] ?? '', $result->getOmStatus());
    }

    /**
     * @return array
     */
    public static function unknownStatusProvider(): array
    {
        return [
            'missing' => [[]],
            'unknown' => [['status' => 'SOMETHING']],
            'lowercase' => [['status' => 'authorized']],
        ];
    }

    /**
     * @covers ::resolve
     */
    public function testOrderManagement404IsNotFound(): void
    {
        $this->checkout404();
        $this->omApi->method('getPlacedKlarnaOrder')->willReturn(
            new DataObject(['is_successful' => false, 'response_status_code' => 404])
        );

        $result = $this->resolver->resolve(self::ID, $this->quote);

        $this->assertSame(ResolvedSource::KIND_NOT_FOUND, $result->getKind());
        $this->assertStringContainsString('the purchase was never completed', (string)$result->getMessage());
    }

    /**
     * @covers ::resolve
     * @dataProvider omErrorProvider
     *
     * @param array  $data
     * @param string $code
     */
    #[DataProvider('omErrorProvider')]
    public function testOtherOrderManagementErrorsFailWithTheStatusCode(array $data, string $code): void
    {
        $this->checkout404();
        $this->omApi->method('getPlacedKlarnaOrder')->willReturn(new DataObject(['is_successful' => false] + $data));

        $result = $this->resolver->resolve(self::ID, $this->quote);

        $this->assertSame(ResolvedSource::KIND_ERROR, $result->getKind());
        $this->assertSame(ResolvedSource::FAILED_ORDER_MANAGEMENT, $result->getFailedSource());
        $this->assertSame(
            'The Kustom Order Management order could not be read (status code ' . $code . ').',
            $result->getMessage()
        );
    }

    /**
     * @return array
     */
    public static function omErrorProvider(): array
    {
        return [
            'server error' => [['response_status_code' => 500], '500'],
            'exception code' => [['exception_code' => 0], '0'],
            'nothing known' => [[], 'unknown'],
        ];
    }

    /**
     * @covers ::resolve
     */
    public function testAdapterFailureIsAnErrorWithItsMessage(): void
    {
        $this->checkout404();
        $this->omApi->method('getPlacedKlarnaOrder')->willReturn(
            new DataObject(['is_successful' => true, 'status' => 'AUTHORIZED'])
        );
        $this->adapter->method('toCheckoutOrder')->willThrowException(new KlarnaException(__('Cannot map')));

        $result = $this->resolver->resolve(self::ID, $this->quote);

        $this->assertSame(ResolvedSource::KIND_ERROR, $result->getKind());
        $this->assertSame(ResolvedSource::FAILED_ORDER_MANAGEMENT, $result->getFailedSource());
        $this->assertSame('Cannot map', $result->getMessage());
    }

    /**
     * @covers ::resolve
     */
    public function testOrderManagementExceptionIsAnError(): void
    {
        $this->checkout404();
        $this->omApi->method('getPlacedKlarnaOrder')->willThrowException(new KlarnaException(__('No credentials')));

        $result = $this->resolver->resolve(self::ID, $this->quote);

        $this->assertSame(ResolvedSource::KIND_ERROR, $result->getKind());
        $this->assertSame(ResolvedSource::FAILED_ORDER_MANAGEMENT, $result->getFailedSource());
        $this->assertSame('No credentials', $result->getMessage());
    }

    /**
     * @return void
     */
    private function checkout404(): void
    {
        $this->checkoutApi->method('getOrder')->willReturn(['is_successful' => false, 'response_status_code' => 404]);
    }
}
