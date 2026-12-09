<?php
/**
 * Copyright © Kustom AB
 *
 * For the full copyright and license information, please view the NOTICE
 * and LICENSE files that were distributed with this source code.
 */
declare(strict_types=1);

namespace Klarna\Kco\Test\Unit\Model\Checkout\Kco;

use Klarna\Base\Exception as KlarnaException;
use Klarna\Kco\Api\ApiInterface;
use Klarna\Kco\Api\QuoteRepositoryInterface;
use Klarna\Kco\Api\RecurringResolverInterface;
use Klarna\Kco\Model\Api\Factory;
use Klarna\Kco\Model\Checkout\Kco\Initializer;
use Klarna\Kco\Model\Checkout\Kco\Session;
use Klarna\Kss\Model\Checkout\Update as KssUpdate;
use Klarna\Kss\Model\Factory as KssFactory;
use Klarna\Logger\Api\LoggerInterface;
use Magento\Framework\DataObject;
use Magento\Store\Api\Data\StoreInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * @coversDefaultClass \Klarna\Kco\Model\Checkout\Kco\Initializer
 */
class InitializerUseKlarnaCheckoutTest extends TestCase
{
    /**
     * @var ApiInterface|MockObject
     */
    private $api;
    /**
     * @var StoreInterface
     */
    private StoreInterface $store;
    /**
     * @var Initializer
     */
    private Initializer $initializer;

    protected function setUp(): void
    {
        $this->store = $this->createMock(StoreInterface::class);
        $this->api = $this->createMock(ApiInterface::class);
        $factory = $this->createMock(Factory::class);
        $factory->method('createApiInstance')->with($this->store)->willReturn($this->api);

        $this->initializer = new Initializer(
            $this->createMock(Session::class),
            $factory,
            $this->createMock(QuoteRepositoryInterface::class),
            $this->createMock(KssUpdate::class),
            $this->createMock(KssFactory::class),
            $this->createMock(RecurringResolverInterface::class),
            $this->createMock(LoggerInterface::class)
        );
    }

    /**
     * The object is cached (getKlarnaCheckout returns it without an API read) and set on the API instance only
     *
     * @covers ::useKlarnaCheckout
     */
    public function testSeedsTheCacheAndTheApiInstance(): void
    {
        $checkout = new DataObject(['order_id' => 'kustom-1']);
        $this->api->method('getKlarnaOrder')->willReturn(new DataObject());
        $this->api->expects($this->once())->method('setKlarnaOrder')->with($checkout);
        $this->api->expects($this->never())->method('retrieveOrder');
        $this->api->expects($this->never())->method('updateOrder');

        $this->initializer->useKlarnaCheckout($checkout, $this->store);

        $this->assertSame($checkout, $this->initializer->getKlarnaCheckout('kustom-1'));
    }

    /**
     * @covers ::useKlarnaCheckout
     */
    public function testSeedingTheSameOrderTwiceIsAllowed(): void
    {
        $checkout = new DataObject(['order_id' => 'kustom-1']);
        $this->api->method('getKlarnaOrder')->willReturn($checkout);

        $this->initializer->useKlarnaCheckout($checkout, $this->store);
        $this->initializer->useKlarnaCheckout(new DataObject(['order_id' => 'kustom-1']), $this->store);

        $this->addToAssertionCount(1);
    }

    /**
     * @covers ::useKlarnaCheckout
     * @dataProvider invalidSeedProvider
     *
     * @param array|null $apiHolds  data of the order the API instance already holds
     * @param array      $checkout  data of the order to seed
     */
    #[DataProvider('invalidSeedProvider')]
    public function testRefusesAnotherOrderOrNoOrderId(?array $apiHolds, array $checkout): void
    {
        $this->api->method('getKlarnaOrder')->willReturn(new DataObject($apiHolds ?? []));
        $this->api->expects($this->never())->method('setKlarnaOrder');

        $this->expectException(KlarnaException::class);

        $this->initializer->useKlarnaCheckout(new DataObject($checkout), $this->store);
    }

    /**
     * @return array
     */
    public static function invalidSeedProvider(): array
    {
        return [
            'api holds another order' => [['order_id' => 'other'], ['order_id' => 'kustom-1']],
            'no order id' => [null, []],
            'empty order id' => [null, ['order_id' => '']],
        ];
    }

    /**
     * @covers ::useKlarnaCheckout
     */
    public function testRefusesWhenTheCacheHoldsAnotherOrder(): void
    {
        $this->api->method('getKlarnaOrder')->willReturn(new DataObject());
        $this->initializer->useKlarnaCheckout(new DataObject(['order_id' => 'kustom-1']), $this->store);

        $this->expectException(KlarnaException::class);

        $this->initializer->useKlarnaCheckout(new DataObject(['order_id' => 'kustom-2']), $this->store);
    }
}
