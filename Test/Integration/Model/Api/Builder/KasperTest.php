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
use Magento\Customer\Api\AddressRepositoryInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\AddressInterfaceFactory;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\App\Config\MutableScopeConfigInterface;
use Magento\Framework\ObjectManagerInterface;
use Magento\Quote\Model\Quote;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class KasperTest extends TestCase
{
    /**
     * @var ObjectManagerInterface
     */
    private $objectManager;

    /**
     * @var Kasper
     */
    private $model;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        $this->objectManager = Bootstrap::getObjectManager();
        $this->model = $this->objectManager->create(Kasper::class);
    }

    /**
     * @magentoAppIsolation enabled
     * @magentoDbIsolation enabled
     * @magentoConfigFixture current_store checkout/klarna_kco/separate_address 1
     * @magentoConfigFixture current_store checkout/klarna_kco/phone_mandatory 1
     * @magentoConfigFixture current_store checkout/klarna_kco/national_identification_number_mandatory 1
     * @magentoConfigFixture current_store checkout/klarna_kco/dob_mandatory 1
     * @magentoConfigFixture current_store checkout/klarna_kco/title_mandatory 1
     * @magentoConfigFixture current_store checkout/klarna_kco/shipping_in_iframe 1
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 1
     * @magentoConfigFixture current_store checkout/klarna_kco/enable_b2b 1
     * @magentoConfigFixture current_store payment/klarna_kco/payment_action authorize_capture
     */
    public function testGetOptionsWithAllConfigsTurnedOn(): void
    {
        $expectedOptions = [
            'allow_separate_shipping_address' => true,
            'phone_mandatory' => true,
            'national_identification_number_mandatory' => true,
            'date_of_birth_mandatory' => true,
            'require_validate_callback_success' => true,
            'title_mandatory' => true,
            'shipping_in_iframe' => true,
            'full_checkout' => true,
            'allowed_customer_types' => ['person', 'organization'],
            'auto_capture' => true, // Config payment_action = authorize_capture activates auto_capture option
        ];

        /** @var Quote $quote */
        $quote = $this->objectManager->create(Quote::class);
        $options = $this->model->getOptions($quote);
        $this->assertEquals($expectedOptions, $options);
    }

    /**
     * @magentoAppIsolation enabled
     * @magentoDbIsolation enabled
     * @magentoConfigFixture current_store checkout/klarna_kco/separate_address 0
     * @magentoConfigFixture current_store checkout/klarna_kco/phone_mandatory 0
     * @magentoConfigFixture current_store checkout/klarna_kco/national_identification_number_mandatory 0
     * @magentoConfigFixture current_store checkout/klarna_kco/dob_mandatory 0
     * @magentoConfigFixture current_store checkout/klarna_kco/title_mandatory 0
     * @magentoConfigFixture current_store checkout/klarna_kco/shipping_in_iframe 0
     * @magentoConfigFixture current_store checkout/klarna_kco/use_full_checkout 0
     * @magentoConfigFixture current_store checkout/klarna_kco/enable_b2b 0
     * @magentoConfigFixture current_store payment/klarna_kco/payment_action capture
     */
    public function testGetOptionsWithAllConfigsTurnedOff(): void
    {
        $expectedOptions = [
            'allow_separate_shipping_address' => false,
            'phone_mandatory' => false,
            'national_identification_number_mandatory' => false,
            'date_of_birth_mandatory' => false,
            'require_validate_callback_success' => true, // Appears to be hardcoded
            'title_mandatory' => false,
            'shipping_in_iframe' => false,
            'full_checkout' => false,
            'allowed_customer_types' => ['person'],
        ];

        /** @var Quote $quote */
        $quote = $this->objectManager->create(Quote::class);
        $options = $this->model->getOptions($quote);
        $this->assertEquals($expectedOptions, $options);
    }

    /**
     * With B2B off Kustom is only offered private customers, also for a customer with a company
     *
     * @param bool $b2bEnabled
     * @param bool $guest
     * @param bool $company
     * @param string[] $allowedTypes
     * @param string|null $type
     *
     * @dataProvider customerTypeProvider
     * @magentoAppIsolation enabled
     * @magentoDbIsolation enabled
     * @magentoDataFixture Magento/Customer/_files/customer.php
     */
    #[DataProvider('customerTypeProvider')]
    public function testCustomerTypesFollowTheB2bSetting(
        bool $b2bEnabled,
        bool $guest,
        bool $company,
        array $allowedTypes,
        ?string $type
    ): void {
        $store = $this->objectManager->get(StoreManagerInterface::class)->getStore();
        $this->objectManager->get(MutableScopeConfigInterface::class)->setValue(
            'checkout/klarna_kco/enable_b2b',
            $b2bEnabled ? '1' : '0',
            ScopeInterface::SCOPE_STORE,
            $store->getCode()
        );

        /** @var Quote $quote */
        $quote = $this->objectManager->create(Quote::class);
        $quote->setStoreId($store->getId());
        $quote->setCustomerIsGuest($guest);
        if (!$guest) {
            $quote->setCustomer($this->getCustomer($company));
        }

        static::assertSame($allowedTypes, $this->model->getOptions($quote)['allowed_customer_types'] ?? null);
        static::assertSame($type, $this->model->getCustomerData($quote)['type'] ?? null);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function customerTypeProvider(): array
    {
        $both = ['person', 'organization'];
        $person = ['person'];

        return [
            'B2B on, guest' => [true, true, false, $both, null],
            'B2B on, logged-in without company' => [true, false, false, $both, null],
            'B2B on, logged-in with company' => [true, false, true, $both, 'organization'],
            'B2B off, guest' => [false, true, false, $person, null],
            'B2B off, logged-in without company' => [false, false, false, $person, null],
            'B2B off, logged-in with company' => [false, false, true, $person, null],
        ];
    }

    /**
     * Get the fixture customer, optionally with a company on the default billing address
     *
     * @param bool $company
     * @return CustomerInterface
     */
    private function getCustomer(bool $company): CustomerInterface
    {
        $repository = $this->objectManager->get(CustomerRepositoryInterface::class);
        $customer = $repository->get('customer@example.com');
        if (!$company) {
            return $customer;
        }

        $address = $this->objectManager->get(AddressInterfaceFactory::class)->create();
        $address->setCustomerId($customer->getId())
            ->setFirstname('Firstname')
            ->setLastname('Lastname')
            ->setCompany('Company')
            ->setStreet(['Street'])
            ->setCity('City')
            ->setRegionId(12)
            ->setPostcode('36104')
            ->setCountryId('US')
            ->setTelephone('040123456')
            ->setIsDefaultBilling(true);
        $this->objectManager->get(AddressRepositoryInterface::class)->save($address);

        return $repository->get('customer@example.com');
    }
}
