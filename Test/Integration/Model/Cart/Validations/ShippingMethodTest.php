<?php
/**
 * Copyright © Kustom AB
 *
 * For the full copyright and license information, please view the NOTICE
 * and LICENSE files that were distributed with this source code.
 */
declare(strict_types=1);

namespace Klarna\Kco\Test\Integration\Model\Cart\Validations;

use Klarna\Base\Exception as KlarnaException;
use Klarna\Kco\Model\Cart\Validations\ShippingMethod;
use Klarna\Kss\Api\ShippingMethodGatewayRepositoryInterface;
use Klarna\Kss\Model\ShippingMethodGatewayFactory;
use Magento\Catalog\Model\Product;
use Magento\Framework\DataObject;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Framework\ObjectManagerInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteFactory;
use Magento\Store\Model\StoreManagerInterface;
use Magento\TestFramework\Helper\Bootstrap;
use Magento\TestFramework\Quote\Model\GetQuoteByReservedOrderId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * KUSTOM-130: an active Kustom Shipping Assistant (KSS) gateway row left from a checkout session that started
 * before KSS was turned off must not override the shipping method Kustom sends. With KSS on it still must.
 *
 * Customer types are set on the fixture quote in memory: the validation reads only the quote shipping method,
 * the store and the virtual flag, so no saved customer is needed.
 *
 * @magentoAppArea frontend
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class ShippingMethodTest extends TestCase
{
    private const KLARNA_ORDER_ID = '123456-1234-1234-1234-1234567890';
    private const MAGENTO_METHOD = 'flatrate_flatrate';

    /**
     * @var ObjectManagerInterface
     */
    private $objectManager;

    /**
     * @var ShippingMethod
     */
    private $validator;

    protected function setUp(): void
    {
        $this->objectManager = Bootstrap::getObjectManager();
        if (!$this->objectManager->get(ModuleManager::class)->isEnabled('Klarna_Kss')) {
            $this->markTestSkipped('Klarna_Kss is not enabled');
        }
        $this->validator = $this->objectManager->create(ShippingMethod::class);
    }

    /**
     * @magentoConfigFixture current_store payment/klarna_kss/enabled 0
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/quote_setup1_single_simple_product.php
     * @dataProvider customerTypeProvider
     * @param string $customerType
     */
    #[DataProvider('customerTypeProvider')]
    public function testKssOffIgnoresLeftoverActiveGatewayRow(string $customerType): void
    {
        $this->createGatewayRow(true);
        $quote = $this->getQuote($customerType);

        $this->validator->validate($this->buildRequest(self::MAGENTO_METHOD), $quote);

        static::assertSame(self::MAGENTO_METHOD, $quote->getShippingAddress()->getShippingMethod());
    }

    /**
     * @magentoConfigFixture current_store payment/klarna_kss/enabled 0
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/quote_setup1_single_simple_product.php
     */
    public function testKssOffStillRejectsRealMismatch(): void
    {
        $this->createGatewayRow(true);

        $this->expectException(KlarnaException::class);
        $this->validator->validate($this->buildRequest('tablerate_bestway'), $this->getQuote('guest'));
    }

    /**
     * @magentoConfigFixture current_store payment/klarna_kss/enabled 1
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/quote_setup1_single_simple_product.php
     * @dataProvider customerTypeProvider
     * @param string $customerType
     */
    #[DataProvider('customerTypeProvider')]
    public function testKssOnWithActiveRowExpectsGatewayMethod(string $customerType): void
    {
        $this->createGatewayRow(true);

        // Quote still holds the real carrier while Kustom says KSS: mismatch, as before the fix
        try {
            $this->validator->validate(
                $this->buildRequest(self::MAGENTO_METHOD),
                $this->getQuote($customerType)
            );
            static::fail('Expected a shipping method mismatch');
        } catch (KlarnaException $e) {
            static::assertStringContainsString('klarna_shipping_method_gateway', (string)$e->getMessage());
        }

        $quote = $this->getQuote($customerType);
        $quote->getShippingAddress()->setShippingMethod('klarna_shipping_method_gateway');
        $this->validator->validate($this->buildRequest(self::MAGENTO_METHOD), $quote);

        static::assertSame('klarna_shipping_method_gateway', $quote->getShippingAddress()->getShippingMethod());
    }

    /**
     * @magentoConfigFixture current_store payment/klarna_kss/enabled 0
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/product_virtual.php
     */
    public function testVirtualOnlyQuoteIsNotValidated(): void
    {
        $this->createGatewayRow(true);
        $quote = $this->objectManager->create(QuoteFactory::class)->create();
        $quote->setStore($this->objectManager->get(StoreManagerInterface::class)->getStore());
        $quote->addProduct($this->objectManager->create(Product::class)->load(99995), 1);
        static::assertTrue($quote->isVirtual());

        $this->validator->validate($this->buildRequest('anything'), $quote);

        static::assertTrue($quote->isVirtual());
    }

    /**
     * @return array
     */
    public static function customerTypeProvider(): array
    {
        return [
            'guest' => ['guest'],
            'logged-in customer, saved address' => ['saved'],
            'logged-in customer, new address typed in Kustom' => ['new'],
        ];
    }

    /**
     * @param string $customerType guest|saved|new
     * @return Quote
     */
    private function getQuote(string $customerType): Quote
    {
        $quote = $this->objectManager->create(GetQuoteByReservedOrderId::class)->execute('100000001');
        $quote->getShippingAddress()->setShippingMethod(self::MAGENTO_METHOD);

        if ($customerType === 'guest') {
            $quote->setCustomerId(null);
            $quote->setCustomerIsGuest(true);
            return $quote;
        }

        $quote->setCustomerId(1);
        $quote->setCustomerIsGuest(false);
        $quote->getShippingAddress()->setCustomerAddressId($customerType === 'saved' ? 1 : null);

        return $quote;
    }

    /**
     * @param bool $active
     */
    private function createGatewayRow(bool $active): void
    {
        $gateway = $this->objectManager->create(ShippingMethodGatewayFactory::class)->create();
        $gateway->setKlarnaSessionId(self::KLARNA_ORDER_ID);
        $gateway->setIsActive($active);
        $gateway->setShippingMethodId('kss-delivery-1');
        $gateway->setName('KSS delivery');
        $gateway->setShippingAmount(5.0);
        $gateway->setTaxAmount(0);
        $gateway->setTaxRate(0);
        $gateway->setPickUpPointFlag(false);
        $gateway->setPickUpPointName('');
        $this->objectManager->get(ShippingMethodGatewayRepositoryInterface::class)->save($gateway);
    }

    /**
     * @param string $method
     * @return DataObject
     */
    private function buildRequest(string $method): DataObject
    {
        return new DataObject([
            'order_id' => self::KLARNA_ORDER_ID,
            'order_lines' => [[
                'type' => 'shipping_fee',
                'reference' => $method,
            ]],
        ]);
    }
}
