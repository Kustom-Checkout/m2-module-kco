<?php

/**
 * Copyright © Kustom AB
 *
 * For the full copyright and license information, please view the NOTICE
 * and LICENSE files that were distributed with this source code.
 */

declare(strict_types=1);

namespace Klarna\Kco\Model\Order;

use Klarna\Base\Exception as KlarnaException;
use Klarna\Kco\Model\Order\Order as CheckoutOrder;
use Klarna\Kco\Model\WorkflowProvider;
use Klarna\Logger\Api\LoggerInterface;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\AlreadyExistsException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\CartLockedException;

/**
 * The push logic (create the Magento order when missing, then update its state), without any HTTP concern
 *
 * Shared by the push controller and other entry points. It never talks to the HTTP layer and never writes the
 * API log: the caller maps the PushResult to its own response and logging.
 */
class PushProcessor
{
    /**
     * Message used when the creation lock is held by a concurrent request
     */
    public const BUSY_MESSAGE = 'Order creation is in progress. Please try again later.';

    /**
     * @var LoggerInterface
     */
    private LoggerInterface $logger;

    /**
     * @var CheckoutOrder
     */
    private CheckoutOrder $checkoutOrder;

    /**
     * @var WorkflowProvider
     */
    private WorkflowProvider $workflowProvider;

    /**
     * @var CreationLock
     */
    private CreationLock $creationLock;

    /**
     * @param LoggerInterface $logger
     * @param CheckoutOrder $checkoutOrder
     * @param WorkflowProvider $workflowProvider
     * @param CreationLock $creationLock
     */
    public function __construct(
        LoggerInterface $logger,
        CheckoutOrder $checkoutOrder,
        WorkflowProvider $workflowProvider,
        CreationLock $creationLock
    ) {
        $this->logger = $logger;
        $this->checkoutOrder = $checkoutOrder;
        $this->workflowProvider = $workflowProvider;
        $this->creationLock = $creationLock;
    }

    /**
     * Running the push logic for the given Kustom order id
     *
     * @param string $id Kustom order id
     * @param DataObject|null $source Checkout-shaped Kustom order to create the order from instead of reading the
     *                                Checkout API (null: the push flow reads the Checkout API)
     * @return PushResult
     */
    public function process(string $id, ?DataObject $source = null): PushResult
    {
        $this->workflowProvider->setKlarnaOrderId($id);

        $outcome = PushResult::OUTCOME_UPDATED;
        if ($this->canCreateOrder()) {
            $creation = $this->createOrder($id, $source);
            if (!$creation->isSuccessful()) {
                return $creation;
            }

            $outcome = $creation->getOutcome();
        }

        return $this->updateOrderState($id, $outcome);
    }

    /**
     * Checking whether the Magento order and the Kustom order row are both missing
     *
     * @return bool
     */
    private function canCreateOrder(): bool
    {
        // TODO: We shouldn't need to rely on exception + it can result in false positives, let's eventually add
        // possibility to figure out existence of these instances by something more simplified

        try {
            $this->workflowProvider->getMagentoOrder();
            $this->workflowProvider->getKlarnaOrder();

            return false;
        } catch (KlarnaException $exception) {
            return true;
        }
    }

    /**
     * Creating the order. A successful result means the order exists and the push can continue.
     *
     * @param string          $klarnaOrderId
     * @param DataObject|null $source
     * @return PushResult
     */
    private function createOrder(string $klarnaOrderId, ?DataObject $source): PushResult
    {
        $this->logger->debug('Push: Attempting to create order by id ' . $klarnaOrderId);

        if (!$this->creationLock->acquire($klarnaOrderId)) {
            $this->logger->debug('Push: Order creation in progress by concurrent request: ' . $klarnaOrderId);

            return new PushResult(PushResult::OUTCOME_BUSY);
        }

        try {
            if ($this->checkoutOrder->isMagentoOrderExists($klarnaOrderId)) {
                $this->logger->debug('Push: Order already created by concurrent request: ' . $klarnaOrderId);

                return new PushResult(PushResult::OUTCOME_ALREADY_EXISTED);
            }

            if ($source === null) {
                $this->checkoutOrder->createMagentoOrder($klarnaOrderId);
            } else {
                $this->checkoutOrder->createMagentoOrderFromSource($klarnaOrderId, $source);
            }
        } catch (AlreadyExistsException $exception) {
            $this->logger->debug('Push: Order already exists for this Klarna order id: ' . $klarnaOrderId);

            return new PushResult(PushResult::OUTCOME_ALREADY_EXISTED);
        } catch (CartLockedException $exception) {
            $this->logger->debug('Push: Retry order ' . $klarnaOrderId . ' - Exception: ' . $exception->getMessage());

            return new PushResult(PushResult::OUTCOME_BUSY, null, $exception);
        } catch (LocalizedException $e) {
            if ($this->checkoutOrder->isMagentoOrderExists($klarnaOrderId)) {
                $this->logger->debug('Push: Order already created by concurrent request: ' . $klarnaOrderId);

                return new PushResult(PushResult::OUTCOME_ALREADY_EXISTED);
            }

            $this->logger->debug('Push: Order creation failed: ' . $e->getMessage());

            return new PushResult(PushResult::OUTCOME_CREATE_FAILED, null, $e);
        } finally {
            $this->creationLock->release($klarnaOrderId);
        }

        $this->checkoutOrder->sendCustomerMail();
        $this->logger->debug('Push: Order created successfully by id ' . $klarnaOrderId);

        return new PushResult(PushResult::OUTCOME_CREATED);
    }

    /**
     * Updating the state of the existing order (acknowledge, cancel, capture)
     *
     * @param string $klarnaOrderId
     * @param string $successOutcome
     * @return PushResult
     */
    private function updateOrderState(string $klarnaOrderId, string $successOutcome): PushResult
    {
        try {
            $this->checkoutOrder->updateOrderState($klarnaOrderId);
        } catch (LocalizedException $e) {
            return new PushResult(PushResult::OUTCOME_UPDATE_FAILED, null, $e);
        }

        $incrementId = $this->checkoutOrder->getMagentoOrder()->getIncrementId();

        return new PushResult($successOutcome, $incrementId === null ? null : (string)$incrementId);
    }
}
