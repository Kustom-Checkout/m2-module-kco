<?php
/**
 * Copyright © Kustom AB
 *
 * For the full copyright and license information, please view the NOTICE
 * and LICENSE files that were distributed with this source code.
 */
declare(strict_types=1);

namespace Klarna\Kco\Test\Unit\Model\Checkout\Company;

use Klarna\Kco\Model\Checkout\Company\DataProvider;
use Klarna\Kco\Model\Checkout\Company\Update;
use Klarna\Logger\Api\LoggerInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\Api\AttributeInterface;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\InputException;
use Magento\Quote\Model\Quote;
use Magento\Store\Api\Data\StoreInterface;
use PHPUnit\Framework\Attributes\DataProvider as DataProviderAttribute;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * @coversDefaultClass \Klarna\Kco\Model\Checkout\Company\Update
 */
class UpdateTest extends TestCase
{
    /**
     * @var Update|null
     */
    private ?Update $model = null;
    /**
     * @var DataProvider|MockObject|null
     */
    private $dataProvider = null;
    /**
     * @var CustomerRepositoryInterface|MockObject|null
     */
    private $customerRepository = null;
    /**
     * @var LoggerInterface|MockObject|null
     */
    private $logger = null;
    /**
     * @var CustomerInterface|MockObject|null
     */
    private $customer = null;
    /**
     * @var Quote|MockObject|null
     */
    private $quote = null;

    /**
     * @return array
     */
    public static function currentValueProvider(): array
    {
        return [
            'no attribute value on the customer' => [null, true],
            'empty value' => ['', true],
            'different value' => ['other', true],
            'matching value' => ['556677-8899', false],
        ];
    }

    /**
     * Guest and logged-in (customer assigned quote): only the logged-in customer is written.
     *
     * @covers ::updateCustomerBusinessIdFromRequest
     * @dataProvider currentValueProvider
     * @param string|null $currentValue
     * @param bool $expectSave
     */
    #[DataProviderAttribute('currentValueProvider')]
    public function testLoggedInCustomerIsSavedOnlyWhenValueDiffers(?string $currentValue, bool $expectSave): void
    {
        $customer = $this->createMock(CustomerInterface::class);
        $repository = $this->createMock(CustomerRepositoryInterface::class);
        $logger = $this->createMock(LoggerInterface::class);
        $this->prepare('556677-8899', 'company_id', false, $customer, $repository, $logger);

        $current = null;
        if ($currentValue !== null) {
            $current = $this->createStub(AttributeInterface::class);
            $current->method('getValue')->willReturn($currentValue);
        }

        if ($expectSave) {
            $written = $this->createStub(AttributeInterface::class);
            $customer->method('getCustomAttribute')->with('company_id')
                ->willReturnOnConsecutiveCalls($current, $written);
            $customer->expects(static::once())->method('setCustomAttribute')
                ->with('company_id', '556677-8899');
            $repository->expects(static::once())->method('save')->with($customer);
        } else {
            $customer->method('getCustomAttribute')->with('company_id')->willReturn($current);
            $customer->expects(static::never())->method('setCustomAttribute');
            $repository->expects(static::never())->method('save');
        }
        $logger->expects(static::never())->method('warning');
        $repository->method('getById')->willReturn($customer);

        $this->model->updateCustomerBusinessIdFromRequest($this->request('556677-8899'), $this->quote);
    }

    /**
     * @covers ::updateCustomerBusinessIdFromRequest
     */
    public function testGuestDoesNothing(): void
    {
        $repository = $this->createMock(CustomerRepositoryInterface::class);
        $this->prepare('556677-8899', 'company_id', true, null, $repository);
        $repository->expects(static::never())->method('getById');

        $this->model->updateCustomerBusinessIdFromRequest($this->request('556677-8899'), $this->quote);
    }

    /**
     * @covers ::updateCustomerBusinessIdFromRequest
     */
    public function testEmptyAttributeCodeDoesNothing(): void
    {
        $repository = $this->createMock(CustomerRepositoryInterface::class);
        $this->prepare('556677-8899', '', false, null, $repository);
        $repository->expects(static::never())->method('getById');

        $this->model->updateCustomerBusinessIdFromRequest($this->request('556677-8899'), $this->quote);
    }

    /**
     * @covers ::updateCustomerBusinessIdFromRequest
     */
    public function testEmptyRequestCompanyIdDoesNothing(): void
    {
        $repository = $this->createMock(CustomerRepositoryInterface::class);
        $this->prepare('', 'company_id', false, null, $repository);
        $repository->expects(static::never())->method('getById');

        $this->model->updateCustomerBusinessIdFromRequest($this->request(''), $this->quote);
    }

    /**
     * The log names the attribute and the exception class, never the exception message (may hold the org number).
     *
     * @covers ::updateCustomerBusinessIdFromRequest
     */
    public function testFailingSaveIsLoggedWithoutExceptionMessageAndDoesNotThrow(): void
    {
        $repository = $this->createStub(CustomerRepositoryInterface::class);
        $logger = $this->createMock(LoggerInterface::class);
        $this->prepare('556677-8899', 'company_id', false, null, $repository, $logger);
        $this->customer->method('getCustomAttribute')->willReturnOnConsecutiveCalls(
            null,
            $this->createStub(AttributeInterface::class)
        );
        $repository->method('getById')->willReturn($this->customer);
        $repository->method('save')->willThrowException(new InputException(__('secret-556677-8899')));
        $logger->expects(static::once())->method('warning')->with(
            static::logicalAnd(
                static::stringContains('company_id'),
                static::stringContains(InputException::class),
                static::logicalNot(static::stringContains('secret-556677-8899'))
            )
        );

        $this->model->updateCustomerBusinessIdFromRequest($this->request('556677-8899'), $this->quote);
    }

    /**
     * Unknown attribute code: setCustomAttribute leaves it unset, so nothing is saved and a warning is logged.
     *
     * @covers ::updateCustomerBusinessIdFromRequest
     */
    public function testUnknownAttributeCodeIsNotSavedAndWarningLogged(): void
    {
        $repository = $this->createMock(CustomerRepositoryInterface::class);
        $logger = $this->createMock(LoggerInterface::class);
        $this->prepare('556677-8899', 'does_not_exist', false, null, $repository, $logger);
        $this->customer->method('getCustomAttribute')->willReturn(null);
        $repository->method('getById')->willReturn($this->customer);
        $repository->expects(static::never())->method('save');
        $logger->expects(static::once())->method('warning')->with(static::stringContains('does_not_exist'));

        $this->model->updateCustomerBusinessIdFromRequest($this->request('556677-8899'), $this->quote);
    }

    /**
     * @covers ::updateCustomerBusinessIdFromRequest
     */
    public function testFailingLoadIsLoggedAndDoesNotThrow(): void
    {
        $repository = $this->createStub(CustomerRepositoryInterface::class);
        $logger = $this->createMock(LoggerInterface::class);
        $this->prepare('556677-8899', 'company_id', false, null, $repository, $logger);
        $repository->method('getById')->willThrowException(new \Exception('gone'));
        $logger->expects(static::once())->method('warning');

        $this->model->updateCustomerBusinessIdFromRequest($this->request('556677-8899'), $this->quote);
    }

    /**
     * PHP errors (e.g. a TypeError from a custom attribute) must also stay on the non-blocking path.
     *
     * @covers ::updateCustomerBusinessIdFromRequest
     */
    public function testPhpErrorDuringWriteBackIsLoggedAndDoesNotThrow(): void
    {
        $repository = $this->createStub(CustomerRepositoryInterface::class);
        $logger = $this->createMock(LoggerInterface::class);
        $this->prepare('556677-8899', 'company_id', false, null, $repository, $logger);
        $repository->method('getById')->willThrowException(new \TypeError('secret-556677-8899'));
        $logger->expects(static::once())->method('warning')->with(
            static::logicalAnd(
                static::stringContains('company_id'),
                static::stringContains(\TypeError::class),
                static::logicalNot(static::stringContains('secret-556677-8899'))
            )
        );

        $this->model->updateCustomerBusinessIdFromRequest($this->request('556677-8899'), $this->quote);
    }

    /**
     * Doubles without expectations are stubs; pass mocks only where the test sets expects().
     *
     * @param string $requestCompanyId
     * @param string $attributeCode
     * @param bool $isGuest
     * @param CustomerInterface|null $customer
     * @param CustomerRepositoryInterface|null $repository
     * @param LoggerInterface|null $logger
     */
    private function prepare(
        string $requestCompanyId,
        string $attributeCode,
        bool $isGuest,
        ?CustomerInterface $customer = null,
        ?CustomerRepositoryInterface $repository = null,
        ?LoggerInterface $logger = null
    ): void {
        $dataProvider = $this->createStub(DataProvider::class);
        $dataProvider->method('getKlarnaRequestCompanyId')->willReturn($requestCompanyId);
        $dataProvider->method('getStoreCompanyIdAttributeCode')->willReturn($attributeCode);

        $this->customer = $customer ?? $this->createStub(CustomerInterface::class);
        $this->customer->method('getId')->willReturn(5);
        if ($repository === null) {
            $repository = $this->createStub(CustomerRepositoryInterface::class);
            $repository->method('getById')->willReturn($this->customer);
        }

        $this->quote = $this->createStub(Quote::class);
        $this->quote->method('getCustomerIsGuest')->willReturn($isGuest);
        $this->quote->method('getStore')->willReturn($this->createStub(StoreInterface::class));
        $this->quote->method('getCustomer')->willReturn($this->customer);

        $this->model = new Update($dataProvider, $repository, $logger ?? $this->createStub(LoggerInterface::class));
    }

    /**
     * @param string $companyId
     * @return DataObject
     */
    private function request(string $companyId): DataObject
    {
        return new DataObject(['customer' => ['organization_registration_id' => $companyId]]);
    }
}
