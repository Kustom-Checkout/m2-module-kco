<?php
/**
 * Copyright © Kustom AB
 *
 * For the full copyright and license information, please view the NOTICE
 * and LICENSE files that were distributed with this source code.
 */
declare(strict_types=1);

namespace Klarna\Kco\Model\Checkout\Company;

use Klarna\Logger\Api\LoggerInterface;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\DataObject;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Quote\Api\Data\CartInterface;

/**
 * @internal
 */
class Update
{
    /**
     * @var DataProvider
     */
    private DataProvider $dataProvider;
    /**
     * @var CustomerRepositoryInterface
     */
    private CustomerRepositoryInterface $customerRepository;
    /**
     * @var LoggerInterface
     */
    private LoggerInterface $logger;

    /**
     * @param DataProvider $dataProvider
     * @param CustomerRepositoryInterface $customerRepository
     * @param LoggerInterface|null $logger
     * @codeCoverageIgnore
     */
    public function __construct(
        DataProvider $dataProvider,
        CustomerRepositoryInterface $customerRepository,
        ?LoggerInterface $logger = null
    ) {
        $this->dataProvider = $dataProvider;
        $this->customerRepository = $customerRepository;
        $this->logger = $logger ?: ObjectManager::getInstance()->get(LoggerInterface::class);
    }

    /**
     * Setting company ID into quote and customer session
     *
     * @param DataObject    $request
     * @param CartInterface $quote
     */
    public function updateCustomerBusinessIdFromRequest(DataObject $request, CartInterface $quote): void
    {
        if ($quote->getCustomerIsGuest()) {
            return;
        }

        $klarnaCompanyId = $this->dataProvider->getKlarnaRequestCompanyId($request);
        if ($klarnaCompanyId === '') {
            return;
        }

        $storeCompanyIdAttributeCode = $this->dataProvider->getStoreCompanyIdAttributeCode($quote->getStore());
        if ($storeCompanyIdAttributeCode === '') {
            return;
        }

        // Best effort: a failing write-back must not block the checkout.
        try {
            $customer = $this->customerRepository->getById($quote->getCustomer()->getId());
            $attribute = $customer->getCustomAttribute($storeCompanyIdAttributeCode);
            $customerCompanyId = $attribute !== null ? (string) $attribute->getValue() : '';

            if ($customerCompanyId !== '' && $customerCompanyId === $klarnaCompanyId) {
                return;
            }

            $customer->setCustomAttribute($storeCompanyIdAttributeCode, $klarnaCompanyId);
            if ($customer->getCustomAttribute($storeCompanyIdAttributeCode) === null) {
                $this->logger->warning(
                    'Business ID write-back skipped, unknown customer attribute "'
                    . $storeCompanyIdAttributeCode . '"'
                );
                return;
            }
            $this->customerRepository->save($customer);
        } catch (\Throwable $e) {
            // PHP errors (TypeError) take the same non-blocking path. The exception message is not logged: it can contain the organization number.
            $this->logger->warning(
                'Business ID write-back to the customer failed for attribute "'
                . $storeCompanyIdAttributeCode . '" (' . get_class($e) . ')'
            );
        }
    }
}
