<?php
/**
 * Copyright © Kustom AB
 *
 * For the full copyright and license information, please view the NOTICE
 * and LICENSE files that were distributed with this source code.
 */
declare(strict_types=1);

namespace Klarna\Kco\Test\Integration\Model\Api\Builder;

use Klarna\Kco\Model\Api\Builder\Kasper;
use Magento\Framework\ObjectManagerInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Klarna\Kco\Model\Api\Builder\Kasper::processMerchantUrls
 */
class KasperMerchantUrlsTest extends TestCase
{
    /**
     * @var ObjectManagerInterface
     */
    private $objectManager;

    /**
     * @var Kasper
     */
    private $builder;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        $this->objectManager = Bootstrap::getObjectManager();
        $this->builder = $this->objectManager->get(Kasper::class);
    }

    /**
     * @magentoAppArea frontend
     * @magentoAppIsolation enabled
     * @magentoDbIsolation enabled
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @magentoConfigFixture current_store checkout/klarna_kco/shipping_in_iframe 1
     */
    public function testUpdateCartUrlIsSentWithFullCheckoutOn(): void
    {
        $result = $this->getMerchantUrls();

        $this->assertArrayHasKey('update_cart', $result);
        $this->assertStringEndsWith('/kco/api/updateCart/id/{checkout.order.id}', $result['update_cart']);
        $this->assertArrayHasKey('shipping_option_update', $result);
    }

    /**
     * Full checkout means KSS, and the KSS plugin forces shipping in the iframe even if the flag is off
     *
     * @magentoAppArea frontend
     * @magentoAppIsolation enabled
     * @magentoDbIsolation enabled
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @magentoConfigFixture current_store checkout/klarna_kco/shipping_in_iframe 0
     */
    public function testUpdateCartUrlIsSentWithFullCheckoutOnAndShippingInIframeOff(): void
    {
        $result = $this->getMerchantUrls();

        $this->assertArrayHasKey('update_cart', $result);
        $this->assertArrayHasKey('shipping_option_update', $result);
    }

    /**
     * @magentoAppArea frontend
     * @magentoAppIsolation enabled
     * @magentoDbIsolation enabled
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 0
     * @magentoConfigFixture current_store checkout/klarna_kco/shipping_in_iframe 1
     */
    public function testUpdateCartUrlIsNotSentWithFullCheckoutOff(): void
    {
        $result = $this->getMerchantUrls();

        $this->assertArrayNotHasKey('update_cart', $result);
        $this->assertArrayHasKey('shipping_option_update', $result);
    }

    /**
     * @return array
     */
    private function getMerchantUrls(): array
    {
        $store = $this->objectManager->get(StoreManagerInterface::class)->getStore();

        return $this->builder->processMerchantUrls($store, []);
    }
}
