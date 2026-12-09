<?php
/**
 * Copyright © Kustom AB
 *
 * For the full copyright and license information, please view the NOTICE
 * and LICENSE files that were distributed with this source code.
 */
declare(strict_types=1);

namespace Klarna\Kco\Test\Integration\Model\Api;

use Klarna\Kco\Model\Api\Kasper;
use Klarna\Kco\Model\Api\Rest\Service\Checkout;
use Magento\Framework\ObjectManagerInterface;
use Magento\TestFramework\Helper\Bootstrap;
use Magento\TestFramework\Quote\Model\GetQuoteByReservedOrderId;
use PHPUnit\Framework\TestCase;

/**
 * KUSTOM-130: the update request of a real quote, built by the real builder, with a stubbed Checkout API.
 * Without shipping in the iframe the request must clear `shipping_options` of an earlier KSS checkout.
 *
 * @magentoAppArea frontend
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 * @magentoConfigFixture current_store payment/klarna_kss/enabled 0
 * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/quote_setup1_single_simple_product.php
 */
class KasperUpdateOrderTest extends TestCase
{
    /**
     * @var ObjectManagerInterface
     */
    private $objectManager;

    protected function setUp(): void
    {
        $this->objectManager = Bootstrap::getObjectManager();
    }

    /**
     * @magentoConfigFixture current_store checkout/klarna_kco/shipping_in_iframe 0
     */
    public function testShippingNotInIframeSendsEmptyShippingOptions(): void
    {
        $sent = $this->runUpdateOrder();

        static::assertArrayHasKey('shipping_options', $sent);
        static::assertSame([], $sent['shipping_options']);
    }

    /**
     * @magentoConfigFixture current_store checkout/klarna_kco/shipping_in_iframe 1
     */
    public function testShippingInIframeKeepsMagentoShippingOptions(): void
    {
        $sent = $this->runUpdateOrder();

        static::assertArrayHasKey('shipping_options', $sent);
        static::assertNotEmpty($sent['shipping_options']);
    }

    /**
     * @return array request data handed to the Checkout API
     */
    private function runUpdateOrder(): array
    {
        $captured = [];
        $checkout = $this->createMock(Checkout::class);
        $checkout->expects(static::once())
            ->method('updateOrder')
            ->willReturnCallback(function ($id, $data) use (&$captured) {
                $captured = $data;
                return ['is_successful' => true, 'order_id' => $id];
            });

        $quote = $this->objectManager->create(GetQuoteByReservedOrderId::class)->execute('100000001');
        $model = $this->objectManager->create(
            Kasper::class,
            ['checkout' => $checkout, 'data' => ['quote' => $quote]]
        );
        $model->updateOrder('123456-1234-1234-1234-1234567890');

        return $captured;
    }
}
