<?php
/**
 * Copyright © Kustom AB
 *
 * For the full copyright and license information, please view the NOTICE
 * and LICENSE files that were distributed with this source code.
 */
declare(strict_types=1);

namespace Klarna\Kco\Model\Order\Recovery;

use Klarna\Base\Exception as KlarnaException;
use Magento\Framework\DataObject;
use Magento\Quote\Api\Data\CartInterface;

/**
 * Turns an Order Management getOrder response into the shape of a Checkout API read, so that the order creation
 * (validations against the quote, KSS shipping assignment, reservation id) can run on it unchanged.
 *
 * The status is set to checkout_complete because Order::createMagentoOrder (status check) and
 * FullUpdate::isKustomOrderCompleted (stored shipping-rate reuse) read the Checkout status.
 * The completion evidence is that Order Management returned the order (Order Management answers 404 for a purchase
 * that never completed); the Order Management status is kept outside of this object (see ResolvedSource).
 *
 * Whitelist copy only: nothing else of the Order Management response is passed on. Anything that cannot be mapped
 * throws before anything is written; no value is guessed.
 *
 * @internal
 */
class OmOrderAdapter
{
    private const CHECKOUT_STATUS = 'checkout_complete';

    /**
     * Order line types of Order Management that the Checkout API does not know
     */
    private const UNSUPPORTED_LINE_TYPES = ['return_fee', 'package'];

    private const ORDER_LINE_KEYS = [
        'type',
        'reference',
        'name',
        'quantity',
        'quantity_unit',
        'unit_price',
        'tax_rate',
        'total_amount',
        'total_discount_amount',
        'total_tax_amount',
        'merchant_data',
        'product_url',
        'image_url',
        'product_identifiers'
    ];

    private const ADDRESS_KEYS = [
        'given_name',
        'family_name',
        'email',
        'organization_name',
        'title',
        'street_address',
        'street_address2',
        'postal_code',
        'city',
        'region',
        'phone',
        'country'
    ];

    private const CUSTOMER_KEYS = ['type', 'date_of_birth', 'organization_registration_id', 'vat_id'];

    private const REQUIRED_OPTION_KEYS = ['id', 'name', 'price', 'tax_amount', 'tax_rate'];

    private const OPTIONAL_OPTION_KEYS = ['tms_reference', 'tos_id', 'selected_addons'];

    /**
     * Order Management key => Checkout delivery_details key
     */
    private const DELIVERY_DETAILS_MAP = [
        'carrier' => 'carrier',
        'class' => 'class',
        'carrier_product' => 'product',
        'location' => 'pickup_location',
        'timeslot' => 'timeslot'
    ];

    /**
     * Builds the Checkout-shaped order
     *
     * @param DataObject    $om    Order Management getOrder response
     * @param string        $id    Kustom order id given on the command line
     * @param CartInterface $quote
     * @return DataObject
     * @throws KlarnaException
     */
    public function toCheckoutOrder(DataObject $om, string $id, CartInterface $quote): DataObject
    {
        if (!is_string($om->getData('order_id')) || $om->getData('order_id') !== $id) {
            throw new KlarnaException(__('Order Management returned a different order id.'));
        }

        $orderAmount = $om->getData('order_amount');
        if (!is_int($orderAmount)) {
            throw new KlarnaException(__('The Order Management order has no order amount.'));
        }

        $currency = $om->getData('purchase_currency');
        if (!is_string($currency) || $currency === '') {
            throw new KlarnaException(__('The Order Management order has no purchase currency.'));
        }
        $baseCurrency = (string)$quote->getCurrency()->getBaseCurrencyCode();
        if (strcasecmp($currency, $baseCurrency) !== 0) {
            throw new KlarnaException(
                __('The Order Management currency differs from the base currency of the quote.')
            );
        }

        [$orderLines, $taxAmount] = $this->mapOrderLines($om->getData('order_lines'));

        $checkout = [
            'order_id' => $id,
            'status' => self::CHECKOUT_STATUS,
            'order_amount' => $orderAmount,
            'order_tax_amount' => $taxAmount,
            'purchase_currency' => $currency,
            'order_lines' => $orderLines,
            'billing_address' => $this->mapAddress($om->getData('billing_address'), 'billing'),
            'shipping_address' => $this->mapAddress($om->getData('shipping_address'), 'shipping'),
        ];

        foreach (['purchase_country', 'locale', 'merchant_reference1'] as $key) {
            if ($om->getData($key) !== null) {
                $checkout[$key] = $om->getData($key);
            }
        }

        $customer = $om->getData('customer');
        if (is_array($customer)) {
            $checkout['customer'] = $this->copyKeys($customer, self::CUSTOMER_KEYS);
        }

        $option = $this->mapShippingOption($om->getData('selected_shipping_option'));
        if ($option !== null) {
            $checkout['selected_shipping_option'] = $option;
        }

        return new DataObject($checkout);
    }

    /**
     * Copies the order lines and sums their tax
     *
     * @param mixed $lines
     * @return array [lines, tax sum]
     * @throws KlarnaException
     */
    private function mapOrderLines($lines): array
    {
        if (!is_array($lines) || $lines === []) {
            throw new KlarnaException(__('The Order Management order has no order lines.'));
        }

        $mapped = [];
        $taxSum = 0;
        foreach ($lines as $line) {
            if (!is_array($line) || !isset($line['type']) || !is_string($line['type']) || $line['type'] === '') {
                throw new KlarnaException(__('An Order Management order line has no type.'));
            }
            if (in_array($line['type'], self::UNSUPPORTED_LINE_TYPES, true)) {
                throw new KlarnaException(
                    __('The Order Management order line type "%1" is not supported.', $line['type'])
                );
            }
            $lineTax = $line['total_tax_amount'] ?? 0;
            if (!is_int($lineTax)) {
                throw new KlarnaException(__('An Order Management order line has an invalid tax amount.'));
            }
            $taxSum += $lineTax;
            $mapped[] = $this->copyKeys($line, self::ORDER_LINE_KEYS);
        }

        return [$mapped, $taxSum];
    }

    /**
     * Copies the address keys read by the order creation
     *
     * @param mixed  $address
     * @param string $label
     * @return array
     * @throws KlarnaException
     */
    private function mapAddress($address, string $label): array
    {
        $mapped = is_array($address) ? $this->copyKeys($address, self::ADDRESS_KEYS) : [];
        // A country-only address is refused too: the cart update skips importing it and the order would be
        // created from the addresses already on the quote.
        if (!isset($mapped['country']) || $mapped['country'] === '' || count($mapped) <= 1) {
            throw new KlarnaException(__('The Order Management order has no %1 address.', $label));
        }

        return $mapped;
    }

    /**
     * Maps selected_shipping_option; null when Order Management has none
     *
     * @param mixed $option
     * @return array|null
     * @throws KlarnaException
     */
    private function mapShippingOption($option): ?array
    {
        if ($option === null || $option === []) {
            return null;
        }
        if (!is_array($option)) {
            throw new KlarnaException(__('The Order Management shipping option is invalid.'));
        }

        $mapped = [];
        foreach (self::REQUIRED_OPTION_KEYS as $key) {
            if (!isset($option[$key])) {
                throw new KlarnaException(__('The Order Management shipping option has no "%1".', $key));
            }
            $mapped[$key] = $option[$key];
        }
        $mapped += $this->copyKeys($option, self::OPTIONAL_OPTION_KEYS);

        if (isset($option['method']) && (!is_string($option['method']))) {
            throw new KlarnaException(__('The Order Management shipping method is invalid.'));
        }
        if (isset($option['method']) && $option['method'] !== '') {
            $mapped['shipping_method'] = $option['method'];
            $mapped['delivery_details'] = $this->mapDeliveryDetails($option);
        }

        return $mapped;
    }

    /**
     * Maps the Order Management delivery keys to the Checkout delivery_details
     *
     * @param array $option
     * @return array
     * @throws KlarnaException
     */
    private function mapDeliveryDetails(array $option): array
    {
        $details = [];
        foreach (self::DELIVERY_DETAILS_MAP as $omKey => $checkoutKey) {
            if (isset($option[$omKey])) {
                $details[$checkoutKey] = $option[$omKey];
            }
        }

        if (array_key_exists('pickup_location', $details)
            && (!is_array($details['pickup_location'])
                || !isset($details['pickup_location']['address'])
                || !is_array($details['pickup_location']['address']))
        ) {
            throw new KlarnaException(__('The Order Management pickup location has no address.'));
        }

        return $details;
    }

    /**
     * Copies the given keys when present (and not null)
     *
     * @param array $source
     * @param array $keys
     * @return array
     */
    private function copyKeys(array $source, array $keys): array
    {
        $result = [];
        foreach ($keys as $key) {
            if (isset($source[$key])) {
                $result[$key] = $source[$key];
            }
        }

        return $result;
    }
}
