<?php
/**
 * Copyright © Kustom AB
 *
 * For the full copyright and license information, please view the NOTICE
 * and LICENSE files that were distributed with this source code.
 */
declare(strict_types=1);

namespace Klarna\Kco\Test\Integration\Model\Checkout\Company;

use Klarna\Kco\Model\Checkout\Company\Update;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\DataObject;
use Magento\Framework\ObjectManagerInterface;
use Magento\Quote\Model\Quote;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\TestCase;

/**
 * KUSTOM-107: the business ID write-back must never crash or block the checkout.
 *
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class UpdateTest extends TestCase
{
    private const ATTRIBUTE = 'custom_attribute1';

    /**
     * @var ObjectManagerInterface|null
     */
    private ?ObjectManagerInterface $objectManager = null;
    /**
     * @var CustomerRepositoryInterface|null
     */
    private ?CustomerRepositoryInterface $customerRepository = null;
    /**
     * @var Update|null
     */
    private ?Update $update = null;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        $this->objectManager = Bootstrap::getObjectManager();
        $this->customerRepository = $this->objectManager->get(CustomerRepositoryInterface::class);
        $this->update = $this->objectManager->create(Update::class);
    }

    /**
     * Logged-in customer, setting is the admin placeholder "0": nothing happens.
     *
     * @magentoConfigFixture current_store checkout/klarna_kco/business_id_attribute 0
     * @magentoDataFixture Magento/Customer/_files/customer.php
     */
    public function testPlaceholderZeroDoesNotCrashAndDoesNotChangeCustomer(): void
    {
        $before = $this->customerRepository->getById(1);
        $this->update->updateCustomerBusinessIdFromRequest($this->request('556677-8899'), $this->quote(false));

        $this->assertCustomerUnchanged($before);
    }

    /**
     * @magentoConfigFixture current_store checkout/klarna_kco/business_id_attribute does_not_exist
     * @magentoDataFixture Magento/Customer/_files/customer.php
     */
    public function testUnknownAttributeCodeDoesNotCrash(): void
    {
        $before = $this->customerRepository->getById(1);
        $this->update->updateCustomerBusinessIdFromRequest($this->request('556677-8899'), $this->quote(false));

        $this->assertCustomerUnchanged($before);
    }

    /**
     * Real attribute, customer has no value yet (used to crash): the value is written.
     *
     * @magentoConfigFixture current_store checkout/klarna_kco/business_id_attribute custom_attribute1
     * @magentoDataFixture Magento/Customer/_files/attribute_user_defined_custom_attribute.php
     * @magentoDataFixture Magento/Customer/_files/customer.php
     */
    public function testValueIsWrittenWhenCustomerHasNone(): void
    {
        $this->update->updateCustomerBusinessIdFromRequest($this->request('556677-8899'), $this->quote(false));

        static::assertSame('556677-8899', $this->storedValue());
    }

    /**
     * @magentoConfigFixture current_store checkout/klarna_kco/business_id_attribute custom_attribute1
     * @magentoDataFixture Magento/Customer/_files/attribute_user_defined_custom_attribute.php
     * @magentoDataFixture Magento/Customer/_files/customer.php
     */
    public function testDifferentValueIsOverwritten(): void
    {
        $this->storeValue('old-value');

        $this->update->updateCustomerBusinessIdFromRequest($this->request('556677-8899'), $this->quote(false));

        static::assertSame('556677-8899', $this->storedValue());
    }

    /**
     * @magentoConfigFixture current_store checkout/klarna_kco/business_id_attribute custom_attribute1
     * @magentoDataFixture Magento/Customer/_files/attribute_user_defined_custom_attribute.php
     * @magentoDataFixture Magento/Customer/_files/customer.php
     */
    public function testMatchingValueStaysUntouched(): void
    {
        $this->storeValue('556677-8899');

        $this->update->updateCustomerBusinessIdFromRequest($this->request('556677-8899'), $this->quote(false));

        static::assertSame('556677-8899', $this->storedValue());
    }

    /**
     * @magentoConfigFixture current_store checkout/klarna_kco/business_id_attribute custom_attribute1
     * @magentoDataFixture Magento/Customer/_files/attribute_user_defined_custom_attribute.php
     * @magentoDataFixture Magento/Customer/_files/customer.php
     */
    public function testEmptyRequestCompanyIdIsNoOp(): void
    {
        $this->update->updateCustomerBusinessIdFromRequest($this->request(''), $this->quote(false));

        static::assertNull($this->storedValue());
    }

    /**
     * Guest quote: nothing is written, even though the customer exists.
     *
     * @magentoConfigFixture current_store checkout/klarna_kco/business_id_attribute custom_attribute1
     * @magentoDataFixture Magento/Customer/_files/attribute_user_defined_custom_attribute.php
     * @magentoDataFixture Magento/Customer/_files/customer.php
     */
    public function testGuestQuoteIsNoOp(): void
    {
        $this->update->updateCustomerBusinessIdFromRequest($this->request('556677-8899'), $this->quote(true));

        static::assertNull($this->storedValue());
    }

    /**
     * The customer was not saved: no business ID value and the same updated_at as before the call.
     *
     * @param CustomerInterface $before
     */
    private function assertCustomerUnchanged(CustomerInterface $before): void
    {
        $after = $this->customerRepository->getById(1);

        static::assertNull($this->storedValue());
        static::assertSame($before->getUpdatedAt(), $after->getUpdatedAt());
    }

    /**
     * @param bool $guest
     * @return Quote
     */
    private function quote(bool $guest): Quote
    {
        /** @var Quote $quote */
        $quote = $this->objectManager->create(Quote::class);
        $quote->setStoreId(1);
        $quote->setCustomerIsGuest($guest);
        if (!$guest) {
            $quote->setCustomer($this->customerRepository->getById(1));
        }

        return $quote;
    }

    /**
     * @param string $companyId
     * @return DataObject
     */
    private function request(string $companyId): DataObject
    {
        return new DataObject(['customer' => ['organization_registration_id' => $companyId]]);
    }

    /**
     * @param string $value
     */
    private function storeValue(string $value): void
    {
        $customer = $this->customerRepository->getById(1);
        $customer->setCustomAttribute(self::ATTRIBUTE, $value);
        $this->customerRepository->save($customer);
    }

    /**
     * @return string|null
     */
    private function storedValue(): ?string
    {
        $attribute = $this->customerRepository->getById(1)->getCustomAttribute(self::ATTRIBUTE);

        return $attribute === null ? null : (string) $attribute->getValue();
    }
}
