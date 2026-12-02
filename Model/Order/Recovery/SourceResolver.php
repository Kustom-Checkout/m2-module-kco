<?php
/**
 * Copyright © Kustom AB
 *
 * For the full copyright and license information, please view the NOTICE
 * and LICENSE files that were distributed with this source code.
 */
declare(strict_types=1);

namespace Klarna\Kco\Model\Order\Recovery;

use Klarna\Backend\Model\Api\Factory as OrderManagementFactory;
use Klarna\Kco\Api\ApiInterface as KcoApiInterface;
use Klarna\Kco\Model\Api\Rest\Service\Checkout;
use Klarna\Kco\Model\Payment\Kco;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Finds the source the order is created from: the Checkout API, or Order Management when the Checkout API answers
 * 404 (it does not return orders older than 48 hours).
 *
 * The Order Management status decides, never expires_at: that date is in the past for every order older than about
 * 30 days, also for captured ones.
 *
 * @internal
 */
class SourceResolver
{
    private const HTTP_NOT_FOUND = 404;

    private const CREATABLE_STATUSES = [
        KcoApiInterface::ORDER_STATUS_AUTHORIZED,
        KcoApiInterface::ORDER_STATUS_PART_CAPTURED,
        KcoApiInterface::ORDER_STATUS_CAPTURED,
        KcoApiInterface::ORDER_STATUS_CANCELLED,
    ];

    private const REFUSED_STATUSES = [
        KcoApiInterface::ORDER_STATUS_EXPIRED,
        KcoApiInterface::ORDER_STATUS_CLOSED,
    ];

    /**
     * @var Checkout
     */
    private Checkout $checkoutApi;
    /**
     * @var OrderManagementFactory
     */
    private OrderManagementFactory $orderManagementFactory;
    /**
     * @var OmOrderAdapter
     */
    private OmOrderAdapter $adapter;
    /**
     * @var StoreManagerInterface
     */
    private StoreManagerInterface $storeManager;

    /**
     * @param Checkout               $checkoutApi
     * @param OrderManagementFactory $orderManagementFactory
     * @param OmOrderAdapter         $adapter
     * @param StoreManagerInterface  $storeManager
     */
    public function __construct(
        Checkout $checkoutApi,
        OrderManagementFactory $orderManagementFactory,
        OmOrderAdapter $adapter,
        StoreManagerInterface $storeManager
    ) {
        $this->checkoutApi = $checkoutApi;
        $this->orderManagementFactory = $orderManagementFactory;
        $this->adapter = $adapter;
        $this->storeManager = $storeManager;
    }

    /**
     * Reads the Kustom order (read only) and says where the order creation gets its data from
     *
     * The Checkout read uses the current store, so the caller (PushCommand::runInStore) must have switched it to the
     * store of the quote.
     *
     * @param string        $id
     * @param CartInterface $quote
     * @return ResolvedSource
     */
    public function resolve(string $id, CartInterface $quote): ResolvedSource
    {
        $currency = (string)$quote->getCurrency()->getBaseCurrencyCode();

        try {
            $response = $this->checkoutApi->getOrder($id, $currency);
        } catch (LocalizedException $e) {
            return $this->error(ResolvedSource::FAILED_CHECKOUT, 'unknown', $e->getMessage());
        }

        if (!empty($response['is_successful'])) {
            return new ResolvedSource(
                ResolvedSource::KIND_CHECKOUT,
                null,
                null,
                null,
                null,
                null,
                null,
                (string)($response['status'] ?? '')
            );
        }
        if ((int)($response['response_status_code'] ?? 0) !== self::HTTP_NOT_FOUND) {
            return $this->error(
                ResolvedSource::FAILED_CHECKOUT,
                (string)($response['response_status_code'] ?? $response['exception_code'] ?? 'unknown')
            );
        }

        return $this->resolveFromOrderManagement($id, $quote, $currency);
    }

    /**
     * Reads the order from Order Management
     *
     * @param string        $id
     * @param CartInterface $quote
     * @param string        $currency
     * @return ResolvedSource
     */
    private function resolveFromOrderManagement(string $id, CartInterface $quote, string $currency): ResolvedSource
    {
        try {
            $om = $this->orderManagementFactory->createOmApi(
                Kco::METHOD_CODE,
                $currency,
                $this->storeManager->getStore($quote->getStoreId())
            )->getPlacedKlarnaOrder($id);
        } catch (LocalizedException $e) {
            return $this->error(ResolvedSource::FAILED_ORDER_MANAGEMENT, 'unknown', $e->getMessage());
        }

        if (!$om->getData('is_successful')) {
            if ((int)$om->getData('response_status_code') === self::HTTP_NOT_FOUND) {
                return new ResolvedSource(
                    ResolvedSource::KIND_NOT_FOUND,
                    null,
                    null,
                    null,
                    (string)self::HTTP_NOT_FOUND,
                    (string)__(
                        'Not found in the Checkout API (404) or Order Management (404): the purchase was never '
                        . 'completed. Nothing was created.'
                    )
                );
            }

            return $this->error(
                ResolvedSource::FAILED_ORDER_MANAGEMENT,
                (string)($om->getData('response_status_code') ?? $om->getData('exception_code') ?? 'unknown')
            );
        }

        $status = $om->getData('status');
        $status = is_string($status) ? $status : '';
        $expiresAt = $om->getData('expires_at');
        $expiresAt = is_string($expiresAt) && $expiresAt !== '' ? $expiresAt : null;

        if (in_array($status, self::REFUSED_STATUSES, true)) {
            return new ResolvedSource(
                ResolvedSource::KIND_REFUSED,
                null,
                $status,
                $expiresAt,
                null,
                (string)__(
                    'Order Management status is %1: the authorization is no longer valid. Nothing was created; '
                    . 'create the order by hand if it must exist.',
                    $status
                )
            );
        }
        if (!in_array($status, self::CREATABLE_STATUSES, true)) {
            return new ResolvedSource(
                ResolvedSource::KIND_ERROR,
                null,
                $status,
                $expiresAt,
                null,
                (string)__('Unknown Order Management status.'),
                ResolvedSource::FAILED_ORDER_MANAGEMENT
            );
        }

        try {
            $order = $this->adapter->toCheckoutOrder($om, $id, $quote);
        } catch (LocalizedException $e) {
            return new ResolvedSource(
                ResolvedSource::KIND_ERROR,
                null,
                $status,
                $expiresAt,
                null,
                $e->getMessage(),
                ResolvedSource::FAILED_ORDER_MANAGEMENT
            );
        }

        return new ResolvedSource(ResolvedSource::KIND_ORDER_MANAGEMENT, $order, $status, $expiresAt);
    }

    /**
     * Builds the error result; without a message the status code is put into the standard text
     *
     * @param string      $failedSource
     * @param string      $statusCode
     * @param string|null $message
     * @return ResolvedSource
     */
    private function error(string $failedSource, string $statusCode, ?string $message = null): ResolvedSource
    {
        if ($message === null) {
            $api = $failedSource === ResolvedSource::FAILED_CHECKOUT ? 'Checkout' : 'Order Management';
            $message = (string)__('The Kustom %1 order could not be read (status code %2).', $api, $statusCode);
        }

        return new ResolvedSource(
            ResolvedSource::KIND_ERROR,
            null,
            null,
            null,
            $statusCode,
            $message,
            $failedSource
        );
    }
}
