<?php
/**
 * Copyright © Kustom AB
 *
 * For the full copyright and license information, please view the NOTICE
 * and LICENSE files that were distributed with this source code.
 */
declare(strict_types=1);

namespace Klarna\Kco\Test\Unit\Model\Order\Recovery;

use Klarna\Base\Exception as KlarnaException;
use Klarna\Kco\Model\Order\Recovery\OmOrderAdapter;
use Magento\Framework\DataObject;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Quote\Api\Data\CurrencyInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @coversDefaultClass \Klarna\Kco\Model\Order\Recovery\OmOrderAdapter
 */
class OmOrderAdapterTest extends TestCase
{
    private const ID = 'ee9f2c1a-0000-4000-8000-000000000001';

    /**
     * @var OmOrderAdapter
     */
    private OmOrderAdapter $adapter;

    protected function setUp(): void
    {
        $this->adapter = new OmOrderAdapter();
    }

    /**
     * @covers ::toCheckoutOrder
     */
    public function testWhitelistStatusAndDerivedTax(): void
    {
        $om = $this->omOrder();
        $om['national_identification_number'] = '1';
        $om['merchant_data'] = 'top';
        $om['merchant_reference2'] = 'ref2';
        $om['captures'] = [['x' => 1]];
        $om['status'] = 'AUTHORIZED';
        $om['is_successful'] = true;
        $om['customer']['national_identification_number'] = '123';
        $om['billing_address']['attention'] = 'attn';

        $result = $this->adapter->toCheckoutOrder(new DataObject($om), self::ID, $this->quote('SEK'));

        $this->assertSame('checkout_complete', $result->getData('status'));
        $this->assertSame(self::ID, $result->getData('order_id'));
        $this->assertSame(12500, $result->getData('order_amount'));
        $this->assertSame(2500, $result->getData('order_tax_amount'));
        $this->assertSame('sek', $result->getData('purchase_currency'));
        $this->assertSame('SE', $result->getData('purchase_country'));
        $this->assertSame('ref1', $result->getData('merchant_reference1'));
        foreach (['merchant_data', 'merchant_reference2', 'captures', 'is_successful', 'expires_at',
                     'national_identification_number', 'original_order_amount'] as $dropped) {
            $this->assertFalse($result->hasData($dropped), $dropped);
        }
        $this->assertArrayNotHasKey('attention', $result->getData('billing_address'));
        $this->assertArrayNotHasKey('national_identification_number', $result->getData('customer'));
        $this->assertSame('Given', $result->getData('shipping_address')['given_name']);
        $this->assertSame('organization', $result->getData('customer')['type']);
        $this->assertCount(2, $result->getData('order_lines'));
        $this->assertSame('physical', $result->getData('order_lines')[0]['type']);
    }

    /**
     * Zero values are kept, empty strings are kept, null values are dropped
     *
     * @covers ::toCheckoutOrder
     */
    public function testCopyRulesKeepZeroAndEmptyValuesAndDropNull(): void
    {
        $om = $this->omOrder();
        $om['order_lines'][0]['total_discount_amount'] = 0;
        $om['order_lines'][0]['product_url'] = null;
        $om['billing_address']['street_address2'] = '';
        $om['billing_address']['phone'] = null;
        $om['selected_shipping_option'] = ['id' => 'opt1', 'name' => 'Free', 'price' => 0, 'tax_amount' => 0,
            'tax_rate' => 0];

        $result = $this->adapter->toCheckoutOrder(new DataObject($om), self::ID, $this->quote('SEK'));

        $this->assertSame(0, $result->getData('order_lines')[0]['total_discount_amount']);
        $this->assertArrayNotHasKey('product_url', $result->getData('order_lines')[0]);
        $this->assertSame('', $result->getData('billing_address')['street_address2']);
        $this->assertArrayNotHasKey('phone', $result->getData('billing_address'));
        $option = $result->getData('selected_shipping_option');
        $this->assertSame(0, $option['price']);
        $this->assertSame(0, $option['tax_amount']);
        $this->assertSame(0, $option['tax_rate']);
    }

    /**
     * @covers ::toCheckoutOrder
     */
    public function testMissingLineTaxCountsAsZero(): void
    {
        $om = $this->omOrder();
        unset($om['order_lines'][1]['total_tax_amount']);

        $result = $this->adapter->toCheckoutOrder(new DataObject($om), self::ID, $this->quote('SEK'));

        $this->assertSame(2000, $result->getData('order_tax_amount'));
    }

    /**
     * @covers ::toCheckoutOrder
     */
    public function testCurrencyIsComparedCaseInsensitive(): void
    {
        $result = $this->adapter->toCheckoutOrder(new DataObject($this->omOrder()), self::ID, $this->quote('sEk'));

        $this->assertSame('checkout_complete', $result->getData('status'));
    }

    /**
     * @covers ::toCheckoutOrder
     */
    public function testAddressWithCountryAndOneOtherKeyIsMapped(): void
    {
        $om = $this->omOrder();
        $om['billing_address'] = ['country' => 'SE', 'postal_code' => '11122'];

        $result = $this->adapter->toCheckoutOrder(new DataObject($om), self::ID, $this->quote('SEK'));

        $this->assertEqualsCanonicalizing(['country' => 'SE', 'postal_code' => '11122'], $result->getData('billing_address'));
    }

    public function testNoShippingOptionOmitsTheKey(): void
    {
        $result = $this->adapter->toCheckoutOrder(new DataObject($this->omOrder()), self::ID, $this->quote('SEK'));

        $this->assertFalse($result->hasData('selected_shipping_option'));
    }

    /**
     * @covers ::toCheckoutOrder
     */
    public function testNonKssOptionKeepsPlainKeysOnly(): void
    {
        $om = $this->omOrder();
        $om['selected_shipping_option'] = $this->plainOption() + ['type' => 'shipping', 'other' => 'x'];

        $option = $this->adapter->toCheckoutOrder(new DataObject($om), self::ID, $this->quote('SEK'))
            ->getData('selected_shipping_option');

        $this->assertSame($this->plainOption(), $option);
    }

    /**
     * @covers ::toCheckoutOrder
     */
    public function testKssOptionIsMappedToTheCheckoutShape(): void
    {
        $location = ['id' => 'loc1', 'name' => 'Pickup', 'address' => ['city' => 'Stockholm']];
        $timeslot = ['id' => 't1', 'start' => 's', 'end' => 'e'];
        $om = $this->omOrder();
        $om['selected_shipping_option'] = $this->plainOption() + [
            'type' => 'pickup',
            'method' => 'PickUpStore',
            'carrier' => 'dhl',
            'class' => 'economy',
            'carrier_product' => ['identifier' => 'p1', 'name' => 'Product'],
            'location' => $location,
            'timeslot' => $timeslot,
            'tms_reference' => 'tms',
            'tos_id' => 'tos',
            'selected_addons' => [['type' => 'a']],
        ];

        $option = $this->adapter->toCheckoutOrder(new DataObject($om), self::ID, $this->quote('SEK'))
            ->getData('selected_shipping_option');

        $this->assertSame('PickUpStore', $option['shipping_method']);
        $this->assertSame([
            'carrier' => 'dhl',
            'class' => 'economy',
            'product' => ['identifier' => 'p1', 'name' => 'Product'],
            'pickup_location' => $location,
            'timeslot' => $timeslot,
        ], $option['delivery_details']);
        $this->assertSame('tms', $option['tms_reference']);
        $this->assertSame('tos', $option['tos_id']);
        $this->assertSame([['type' => 'a']], $option['selected_addons']);
        foreach (['type', 'method', 'carrier', 'location', 'timeslot', 'carrier_product', 'class'] as $dropped) {
            $this->assertArrayNotHasKey($dropped, $option, $dropped);
        }
        $this->assertSame(500, $option['price']);
    }

    /**
     * @covers ::toCheckoutOrder
     */
    public function testKssOptionWithoutLocationHasNoPickupLocation(): void
    {
        $om = $this->omOrder();
        $om['selected_shipping_option'] = $this->plainOption() + ['method' => 'HomeDelivery', 'carrier' => 'dhl'];

        $option = $this->adapter->toCheckoutOrder(new DataObject($om), self::ID, $this->quote('SEK'))
            ->getData('selected_shipping_option');

        $this->assertSame(['carrier' => 'dhl'], $option['delivery_details']);
    }

    /**
     * @covers ::toCheckoutOrder
     */
    public function testKssOptionWithoutDeliveryKeysHasEmptyDeliveryDetails(): void
    {
        $om = $this->omOrder();
        $om['selected_shipping_option'] = $this->plainOption() + ['method' => 'HomeDelivery'];

        $option = $this->adapter->toCheckoutOrder(new DataObject($om), self::ID, $this->quote('SEK'))
            ->getData('selected_shipping_option');

        $this->assertSame([], $option['delivery_details']);
    }

    /**
     * @covers ::toCheckoutOrder
     * @dataProvider failureProvider
     *
     * @param callable $mutate   receives the OM array, returns the changed array
     * @param string   $message  expected exception message
     * @param string   $baseCurrency
     */
    #[DataProvider('failureProvider')]
    public function testMappingFailuresThrow(callable $mutate, string $message, string $baseCurrency = 'SEK'): void
    {
        $this->expectException(KlarnaException::class);
        $this->expectExceptionMessage($message);

        $this->adapter->toCheckoutOrder(
            new DataObject($mutate($this->omOrder())),
            self::ID,
            $this->quote($baseCurrency)
        );
    }

    /**
     * @return array
     */
    public static function failureProvider(): array
    {
        return [
            'id mismatch' => [
                static function (array $om): array {
                    $om['order_id'] = 'other';
                    return $om;
                },
                'Order Management returned a different order id.'
            ],
            'missing order amount' => [
                static function (array $om): array {
                    unset($om['order_amount']);
                    return $om;
                },
                'The Order Management order has no order amount.'
            ],
            'missing currency' => [
                static function (array $om): array {
                    unset($om['purchase_currency']);
                    return $om;
                },
                'The Order Management order has no purchase currency.'
            ],
            'currency mismatch' => [
                static function (array $om): array {
                    return $om;
                },
                'differs from the base currency',
                'EUR'
            ],
            'missing billing address' => [
                static function (array $om): array {
                    unset($om['billing_address']);
                    return $om;
                },
                'no billing address'
            ],
            'empty shipping address' => [
                static function (array $om): array {
                    $om['shipping_address'] = [];
                    return $om;
                },
                'no shipping address'
            ],
            'address without country' => [
                static function (array $om): array {
                    unset($om['billing_address']['country']);
                    return $om;
                },
                'no billing address'
            ],
            'billing address with country only' => [
                static function (array $om): array {
                    $om['billing_address'] = ['country' => 'SE'];
                    return $om;
                },
                'no billing address'
            ],
            'shipping address with country only' => [
                static function (array $om): array {
                    $om['shipping_address'] = ['country' => 'SE', 'attention' => 'x'];
                    return $om;
                },
                'no shipping address'
            ],
            'address with unknown keys only' => [
                static function (array $om): array {
                    $om['shipping_address'] = ['attention' => 'x'];
                    return $om;
                },
                'no shipping address'
            ],
            'line tax not an integer' => [
                static function (array $om): array {
                    $om['order_lines'][0]['total_tax_amount'] = '2000';
                    return $om;
                },
                'invalid tax amount'
            ],
            'shipping method not a string' => [
                static function (array $om): array {
                    $om['selected_shipping_option'] = self::plainOption() + ['method' => ['x']];
                    return $om;
                },
                'shipping method is invalid'
            ],
            'pickup address not an array' => [
                static function (array $om): array {
                    $om['selected_shipping_option'] = self::plainOption()
                        + ['method' => 'PickUpStore', 'location' => ['id' => 'l', 'address' => 'Street 1']];
                    return $om;
                },
                'pickup location has no address'
            ],
            'no order lines' => [
                static function (array $om): array {
                    $om['order_lines'] = [];
                    return $om;
                },
                'has no order lines'
            ],
            'line without type' => [
                static function (array $om): array {
                    unset($om['order_lines'][0]['type']);
                    return $om;
                },
                'order line has no type'
            ],
            'return_fee line' => [
                static function (array $om): array {
                    $om['order_lines'][0]['type'] = 'return_fee';
                    return $om;
                },
                'not supported'
            ],
            'package line' => [
                static function (array $om): array {
                    $om['order_lines'][0]['type'] = 'package';
                    return $om;
                },
                'not supported'
            ],
            'option without price' => [
                static function (array $om): array {
                    $option = self::plainOption();
                    unset($option['price']);
                    $om['selected_shipping_option'] = $option;
                    return $om;
                },
                'shipping option has no "price"'
            ],
            'location without address' => [
                static function (array $om): array {
                    $om['selected_shipping_option'] = self::plainOption()
                        + ['method' => 'PickUpStore', 'location' => ['id' => 'loc1']];
                    return $om;
                },
                'pickup location has no address'
            ],
        ];
    }

    /**
     * @return array
     */
    private static function plainOption(): array
    {
        return ['id' => 'opt1', 'name' => 'Standard', 'price' => 500, 'tax_amount' => 100, 'tax_rate' => 2500];
    }

    /**
     * @return array
     */
    private function omOrder(): array
    {
        $address = [
            'given_name' => 'Given',
            'family_name' => 'Family',
            'email' => 'buyer@example.com',
            'street_address' => 'Street 1',
            'postal_code' => '11111',
            'city' => 'City',
            'country' => 'SE',
        ];

        return [
            'order_id' => self::ID,
            'order_amount' => 12500,
            'original_order_amount' => 12500,
            'purchase_currency' => 'sek',
            'purchase_country' => 'SE',
            'locale' => 'sv-se',
            'merchant_reference1' => 'ref1',
            'expires_at' => '2026-01-01T00:00:00Z',
            'billing_address' => $address,
            'shipping_address' => $address,
            'customer' => ['type' => 'organization', 'vat_id' => 'SE123'],
            'order_lines' => [
                [
                    'type' => 'physical',
                    'reference' => 'sku1',
                    'name' => 'Item',
                    'quantity' => 1,
                    'unit_price' => 10000,
                    'tax_rate' => 2500,
                    'total_amount' => 10000,
                    'total_tax_amount' => 2000,
                ],
                [
                    'type' => 'shipping_fee',
                    'name' => 'Shipping',
                    'quantity' => 1,
                    'unit_price' => 2500,
                    'tax_rate' => 2500,
                    'total_amount' => 2500,
                    'total_tax_amount' => 500,
                ],
            ],
        ];
    }

    /**
     * @param string $baseCurrency
     * @return CartInterface
     */
    private function quote(string $baseCurrency): CartInterface
    {
        $currency = $this->createMock(CurrencyInterface::class);
        $currency->method('getBaseCurrencyCode')->willReturn($baseCurrency);
        $quote = $this->createMock(CartInterface::class);
        $quote->method('getCurrency')->willReturn($currency);

        return $quote;
    }
}
