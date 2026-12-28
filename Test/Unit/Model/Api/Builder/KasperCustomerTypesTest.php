<?php
/**
 * Copyright © Kustom AB
 *
 * For the full copyright and license information, please view the NOTICE
 * and LICENSE files that were distributed with this source code.
 */
declare(strict_types=1);

namespace Klarna\Kco\Test\Unit\Model\Api\Builder;

use Klarna\AdminSettings\Model\Configurations\Kco\Checkout;
use Klarna\Kco\Model\Api\Builder\Kasper;
use Klarna\Kco\Model\Checkout\B2b;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Quote\Model\Quote;
use Magento\Store\Model\Store;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * The customer types sent to Kustom follow the B2B setting
 *
 * @coversDefaultClass \Klarna\Kco\Model\Api\Builder\Kasper
 */
class KasperCustomerTypesTest extends TestCase
{
    /**
     * @param bool $b2bEnabled
     * @param bool $guest
     * @param bool $company
     * @param string[] $allowedTypes
     * @param array<string, string> $customerData
     *
     * @covers ::getOptions
     * @covers ::getCustomerData
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testCustomerTypesFollowTheB2bSetting(
        bool $b2bEnabled,
        bool $guest,
        bool $company,
        array $allowedTypes,
        array $customerData
    ): void {
        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getId')->willReturn('1');
        $quote = $this->createStub(Quote::class);
        $quote->method('getStore')->willReturn($this->createStub(Store::class));
        $quote->method('getCustomer')->willReturn($customer);
        $quote->method('getCustomerIsGuest')->willReturn($guest);

        $checkoutConfiguration = $this->createStub(Checkout::class);
        $checkoutConfiguration->method('isB2bEnabled')->willReturn($b2bEnabled);
        $checkoutConfiguration->method('getDesign')->willReturn([]);
        $b2b = $this->createStub(B2b::class);
        $b2b->method('isB2bCustomer')->willReturn($company);
        $b2b->method('getBusinessIdAttributeValue')->willReturn($company ? '556000-0000' : false);

        $model = $this->createModel($checkoutConfiguration, $b2b);

        static::assertSame($allowedTypes, $model->getOptions($quote)['allowed_customer_types'] ?? null);
        static::assertSame($customerData, $model->getCustomerData($quote));
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function customerTypeProvider(): array
    {
        $both = ['person', 'organization'];
        $person = ['person'];
        $organization = ['type' => 'organization', 'organization_registration_id' => '556000-0000'];

        return [
            'B2B on, guest' => [true, true, false, $both, []],
            'B2B on, logged-in without company' => [true, false, false, $both, []],
            'B2B on, logged-in with company' => [true, false, true, $both, $organization],
            'B2B off, guest' => [false, true, false, $person, []],
            'B2B off, logged-in without company' => [false, false, false, $person, []],
            'B2B off, logged-in with company' => [false, false, true, $person, []],
        ];
    }

    /**
     * Build the model with a mock for every constructor dependency
     *
     * @param Checkout&Stub $checkoutConfiguration
     * @param B2b&Stub $b2b
     * @return Kasper
     */
    private function createModel(Checkout $checkoutConfiguration, B2b $b2b): Kasper
    {
        $arguments = [];
        $constructor = (new \ReflectionClass(Kasper::class))->getConstructor();
        foreach ($constructor->getParameters() as $parameter) {
            $type = ltrim((string)$parameter->getType(), '?');
            $arguments[] = match ($type) {
                Checkout::class => $checkoutConfiguration,
                B2b::class => $b2b,
                default => $this->createStub($type),
            };
        }

        return new Kasper(...$arguments);
    }
}
