<?php
/**
 * Copyright © Kustom AB
 *
 * For the full copyright and license information, please view the NOTICE
 * and LICENSE files that were distributed with this source code.
 */
declare(strict_types=1);

namespace Klarna\Kco\Test\Unit\Model\Order;

use Klarna\AdminSettings\Model\Configurations\Kco\Checkout;
use Klarna\Backend\Model\Api\Factory;
use Klarna\Base\Exception as KlarnaException;
use Klarna\Base\Model\OrderRepository;
use Klarna\Kco\Model\Cart\Validations\Handler;
use Klarna\Kco\Model\Checkout\Kco\Initializer;
use Klarna\Kco\Model\Checkout\Kco\Session as KcoSession;
use Klarna\Kco\Model\Order\Order;
use Klarna\Kco\Model\Order\Shop\Action;
use Klarna\Kco\Model\PaymentStatus;
use Klarna\Kco\Model\Recurring\TokenPersister;
use Klarna\Kco\Model\WorkflowProvider;
use Klarna\Logger\Api\LoggerInterface;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\DataObject;
use Magento\Quote\Model\Quote;
use Magento\Sales\Api\InvoiceOrderInterface;
use Magento\Sales\Model\Order as SalesOrder;
use Magento\Sales\Model\Order\Email\Sender\OrderSender;
use Magento\Sales\Model\OrderRepository as MageOrderRepository;
use Magento\Store\Model\Store;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * @coversDefaultClass \Klarna\Kco\Model\Order\Order
 */
class OrderFromSourceTest extends TestCase
{
    /**
     * @var WorkflowProvider|MockObject
     */
    private $workflowProvider;
    /**
     * @var Initializer|MockObject
     */
    private $initializer;
    /**
     * @var Order|MockObject
     */
    private $model;

    protected function setUp(): void
    {
        $this->workflowProvider = $this->createMock(WorkflowProvider::class);
        $this->initializer = $this->createMock(Initializer::class);

        $this->model = $this->getMockBuilder(Order::class)
            ->setConstructorArgs([
                $this->createMock(KcoSession::class),
                $this->initializer,
                $this->createMock(LoggerInterface::class),
                $this->createMock(OrderRepository::class),
                $this->createMock(OrderSender::class),
                $this->workflowProvider,
                $this->createMock(Factory::class),
                $this->createMock(MageOrderRepository::class),
                $this->createMock(PaymentStatus::class),
                $this->createMock(Handler::class),
                $this->createMock(Action::class),
                $this->createMock(Checkout::class),
                $this->createMock(SearchCriteriaBuilder::class),
                $this->createMock(InvoiceOrderInterface::class),
                $this->createMock(TokenPersister::class),
            ])
            ->onlyMethods(['createMagentoOrder'])
            ->getMock();
    }

    /**
     * @covers ::createMagentoOrderFromSource
     */
    public function testSeedsTheInitializerThenRunsTheUnchangedCreation(): void
    {
        $source = new DataObject(['order_id' => 'kustom-1']);
        $store = $this->createMock(Store::class);
        $quote = $this->createMock(Quote::class);
        $quote->method('getStore')->willReturn($store);
        $this->workflowProvider->method('getMagentoQuote')->willReturn($quote);
        $this->workflowProvider->expects($this->once())->method('setKlarnaOrderId')->with('kustom-1');

        $calls = [];
        $this->initializer->expects($this->once())->method('useKlarnaCheckout')->with($source, $store)
            ->willReturnCallback(function () use (&$calls): void {
                $calls[] = 'seed';
            });
        $mageOrder = $this->createMock(SalesOrder::class);
        $this->model->expects($this->once())->method('createMagentoOrder')->with('kustom-1')
            ->willReturnCallback(function () use (&$calls, $mageOrder) {
                $calls[] = 'create';
                return $mageOrder;
            });

        $this->assertSame($mageOrder, $this->model->createMagentoOrderFromSource('kustom-1', $source));
        $this->assertSame(['seed', 'create'], $calls);
    }

    /**
     * @covers ::createMagentoOrderFromSource
     */
    public function testOtherOrderIdCreatesNothing(): void
    {
        $this->initializer->expects($this->never())->method('useKlarnaCheckout');
        $this->model->expects($this->never())->method('createMagentoOrder');

        $this->expectException(KlarnaException::class);

        $this->model->createMagentoOrderFromSource('kustom-1', new DataObject(['order_id' => 'kustom-2']));
    }

    /**
     * A refusal of the Initializer (another order already loaded) stops before the creation
     *
     * @covers ::createMagentoOrderFromSource
     */
    public function testInitializerRefusalStopsTheCreation(): void
    {
        $quote = $this->createMock(Quote::class);
        $quote->method('getStore')->willReturn($this->createMock(Store::class));
        $this->workflowProvider->method('getMagentoQuote')->willReturn($quote);
        $this->initializer->method('useKlarnaCheckout')
            ->willThrowException(new KlarnaException(__('Another Kustom order is already loaded.')));
        $this->model->expects($this->never())->method('createMagentoOrder');

        $this->expectException(KlarnaException::class);

        $this->model->createMagentoOrderFromSource('kustom-1', new DataObject(['order_id' => 'kustom-1']));
    }
}
