<?php
/**
 * Copyright © Kustom AB
 *
 * For the full copyright and license information, please view the NOTICE
 * and LICENSE files that were distributed with this source code.
 */
declare(strict_types=1);

namespace Klarna\Kco\Test\Unit\Model\Api;

use Klarna\AdminSettings\Model\Configurations\Api as ApiConfiguration;
use Klarna\Base\Model\Api\Rest\Service;
use Klarna\Kco\Model\Api\Builder\Kasper as KasperBuilder;
use Klarna\Kco\Model\Api\Kasper;
use Klarna\Kco\Model\Api\Rest\Service\Checkout;
use Klarna\Kco\Model\Checkout\Kco\Session;
use Klarna\Logger\Api\LoggerInterface;
use Magento\Framework\DataObject;
use Magento\Framework\DataObjectFactory;
use Magento\Store\Api\Data\StoreInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * @coversDefaultClass \Klarna\Kco\Model\Api\Kasper
 */
#[AllowMockObjectsWithoutExpectations]
class KasperUpdateOrderTest extends TestCase
{
    /**
     * @covers ::updateOrder
     */
    public function testUpdateOrderClearsShippingOptionsWhenBuilderSendsNone(): void
    {
        $sent = $this->runUpdateOrder([]);

        static::assertSame([], $sent['shipping_options']);
    }

    /**
     * @covers ::updateOrder
     */
    public function testUpdateOrderKeepsShippingOptionsFromBuilder(): void
    {
        $sent = $this->runUpdateOrder(['shipping_options' => [['id' => 'kss']]]);

        static::assertSame([['id' => 'kss']], $sent['shipping_options']);
    }

    /**
     * @covers ::updateOrder
     */
    public function testUpdateOrderSendsEmptyShippingOptionsFromBuilderAsIs(): void
    {
        $sent = $this->runUpdateOrder(['shipping_options' => []]);

        static::assertSame([], $sent['shipping_options']);
    }

    /**
     * Kustom answers 404 (expired checkout): the order is created again, the guard must not get in the way
     *
     * @covers ::updateOrder
     */
    public function testUpdateOrderCreatesOrderWhenKustomAnswersNotFound(): void
    {
        $store = $this->createStub(StoreInterface::class);
        $quote = new DataObject(['store' => $store, 'base_currency_code' => 'EUR']);

        $notFound = new DataObject(['response_status_code' => Service::HTTP_NOT_FOUND]);
        $created = new DataObject(['is_successful' => true, 'order_id' => 'new']);
        $factory = $this->createStub(DataObjectFactory::class);
        $factory->method('create')->willReturn($notFound);

        $captured = null;
        $checkout = $this->createMock(Checkout::class);
        $checkout->expects(static::once())
            ->method('updateOrder')
            ->willReturnCallback(function ($id, $data) use (&$captured) {
                $captured = $data;
                return [];
            });

        $model = $this->getMockBuilder(Kasper::class)
            ->setConstructorArgs([
                $this->createStub(Session::class),
                $checkout,
                $factory,
                $this->createStub(KasperBuilder::class),
                ['quote' => $quote],
                $this->createStub(LoggerInterface::class),
                $this->createStub(ApiConfiguration::class)
            ])
            ->onlyMethods(['getGeneratedUpdateRequest', 'createOrder'])
            ->getMock();
        $model->method('getGeneratedUpdateRequest')->willReturn([]);
        $model->expects(static::once())->method('createOrder')->willReturn($created);

        $result = $model->updateOrder('abc');

        static::assertSame([], $captured['shipping_options']);
        static::assertSame($created, $result);
    }

    /**
     * Runs updateOrder and returns the request data handed to the checkout API
     *
     * @param array $builderData
     * @return array
     */
    private function runUpdateOrder(array $builderData): array
    {
        $store = $this->createStub(StoreInterface::class);
        $quote = new DataObject(['store' => $store, 'base_currency_code' => 'EUR']);

        $order = new DataObject(['is_successful' => true]);
        $factory = $this->createStub(DataObjectFactory::class);
        $factory->method('create')->willReturn($order);

        $captured = null;
        $checkout = $this->createMock(Checkout::class);
        $checkout->expects(static::once())
            ->method('updateOrder')
            ->willReturnCallback(function ($id, $data) use (&$captured) {
                $captured = $data;
                return [];
            });

        $model = $this->getMockBuilder(Kasper::class)
            ->setConstructorArgs([
                $this->createStub(Session::class),
                $checkout,
                $factory,
                $this->createStub(KasperBuilder::class),
                ['quote' => $quote],
                $this->createStub(LoggerInterface::class),
                $this->createStub(ApiConfiguration::class)
            ])
            ->onlyMethods(['getGeneratedUpdateRequest'])
            ->getMock();
        $model->method('getGeneratedUpdateRequest')->willReturn($builderData);

        $model->updateOrder('abc');

        return $captured;
    }
}
