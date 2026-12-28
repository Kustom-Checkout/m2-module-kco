<?php
/**
 * Copyright © Kustom AB
 *
 * For the full copyright and license information, please view the NOTICE
 * and LICENSE files that were distributed with this source code.
 */
declare(strict_types=1);

namespace Klarna\Kco\Test\Unit\Model\Order\Shop;

use Klarna\Base\Api\OrderInterface;
use Klarna\Kco\Api\QuoteInterface;
use Klarna\Kco\Model\Checkout\Checkbox\Dispatcher;
use Klarna\Kco\Model\Order\Shop\Action;
use Klarna\Kco\Model\Order\Shop\Placement;
use Klarna\Kco\Model\Order\Shop\Validator;
use Klarna\Logger\Api\LoggerInterface;
use Magento\Framework\DataObject;
use Magento\Quote\Model\Quote;
use Magento\Sales\Model\Order;
use Magento\Store\Model\Store;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ActionTest extends TestCase
{
    /**
     * The B2B flag is set from the customer type of the Kustom order, before the order is placed
     *
     * @param array<string, mixed> $response
     * @param bool $expected
     *
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testCreateOrderSetsTheB2bFlagBeforePlacingTheOrder(array $response, bool $expected): void
    {
        $calls = [];
        $klarnaOrder = $this->createMock(OrderInterface::class);
        $klarnaOrder->expects(static::once())->method('setIsB2b')
            ->with(static::identicalTo($expected))
            ->willReturnCallback(function () use (&$calls, $klarnaOrder) {
                $calls[] = 'setIsB2b';

                return $klarnaOrder;
            });
        $magentoOrder = $this->createMock(Order::class);
        $placement = $this->createMock(Placement::class);
        $placement->expects(static::once())->method('placeOrder')
            ->willReturnCallback(function () use (&$calls, $magentoOrder) {
                $calls[] = 'placeOrder';

                return $magentoOrder;
            });
        $quote = $this->createMock(Quote::class);
        $quote->method('getStore')->willReturn($this->createMock(Store::class));
        $action = new Action(
            $placement,
            $this->createMock(Dispatcher::class),
            $this->createMock(Validator::class),
            $this->createMock(LoggerInterface::class)
        );

        $result = $action->createOrder(
            $quote,
            $this->createMock(QuoteInterface::class),
            $klarnaOrder,
            new DataObject($response)
        );

        static::assertSame($magentoOrder, $result);
        static::assertSame(['setIsB2b', 'placeOrder'], $calls);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function customerTypeProvider(): array
    {
        return [
            'organization' => [['customer' => ['type' => 'organization']], true],
            'person' => [['customer' => ['type' => 'person']], false],
            'missing type' => [['customer' => []], false],
            'missing customer' => [[], false],
            'null customer' => [['customer' => null], false],
            'null type' => [['customer' => ['type' => null]], false],
            'person with organization data' => [
                [
                    'customer' => [
                        'type' => 'person',
                        'organization_name' => 'Company',
                        'organization_registration_id' => '556000-0000',
                    ],
                ],
                false,
            ],
        ];
    }
}
