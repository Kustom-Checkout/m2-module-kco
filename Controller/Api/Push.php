<?php

/**
 * Copyright 2025 Kustom AB (Originally developed by Klarna Bank AB)
 *
 * For the full copyright and license information, please view the NOTICE
 * and LICENSE files that were distributed with this source code.
 */

declare(strict_types=1);

namespace Klarna\Kco\Controller\Api;

use Klarna\Kco\Api\ApiInterface;
use Klarna\Kco\Model\WorkflowProvider;
use Klarna\Logger\Api\LoggerInterface;
use Klarna\Base\Api\ServiceInterface;
use Klarna\Logger\Model\Api\Logger;
use Klarna\Logger\Model\Api\Container;
use Klarna\Base\Model\Responder\Result;
use Klarna\Kco\Model\Order\CreationLock;
use Klarna\Kco\Model\Order\Order as CheckoutOrder;
use Klarna\Kco\Model\Order\PushProcessor;
use Klarna\Kco\Model\Order\PushResult;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\DataObjectFactory;
use Klarna\Base\Controller\CsrfAbstract;

/**
 * API call to notify Magento that the order is now ready to receive order management calls
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 * @api
 */
class Push extends CsrfAbstract implements HttpPostActionInterface
{
    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @var Result
     */
    private $result;

    /**
     * @var Logger
     */
    private $apiLogger;

    /**
     * @var Container
     */
    private $container;

    /**
     * @var WorkflowProvider
     */
    private WorkflowProvider $workflowProvider;

    /**
     * @var RequestInterface
     */
    private RequestInterface $request;

    /**
     * @var PushProcessor
     */
    private PushProcessor $pushProcessor;

    /**
     * @param LoggerInterface $logger
     * @param CheckoutOrder $checkoutOrder
     * @param DataObjectFactory $dataObjectFactory
     * @param Result $result
     * @param Logger $apiLogger
     * @param Container $container
     * @param WorkflowProvider $workflowProvider
     * @param RequestInterface $request
     * @param CreationLock|null $creationLock
     * @param PushProcessor|null $pushProcessor
     */
    public function __construct(
        LoggerInterface $logger,
        CheckoutOrder $checkoutOrder,
        DataObjectFactory $dataObjectFactory, // To be removed as unused in next major release!
        Result $result,
        Logger $apiLogger,
        Container $container,
        WorkflowProvider $workflowProvider,
        RequestInterface $request,
        ?CreationLock $creationLock = null,
        ?PushProcessor $pushProcessor = null
    ) {
        $this->logger = $logger;
        $this->result = $result;
        $this->apiLogger = $apiLogger;
        $this->container = $container;
        $this->workflowProvider = $workflowProvider;
        $this->request = $request;
        $creationLock = $creationLock ?: ObjectManager::getInstance()->get(CreationLock::class);
        // Built from our own dependencies, so DI overrides or mocks of them still take effect
        $this->pushProcessor = $pushProcessor ?: ObjectManager::getInstance()->create(
            PushProcessor::class,
            [
                'logger' => $logger,
                'checkoutOrder' => $checkoutOrder,
                'workflowProvider' => $workflowProvider,
                'creationLock' => $creationLock,
            ]
        );
    }

    /**
     * Performing the push action logic
     *
     * @inheritDoc
     */
    public function execute()
    {
        $klarnaOrderId = $this->request->getParam('id');
        $this->workflowProvider->setKlarnaOrderId($klarnaOrderId);
        $this->logger->debug('Push: klarna order id: ' . $klarnaOrderId);

        $pushResult = $this->pushProcessor->process((string)$klarnaOrderId);

        if ($pushResult->isSuccessful()) {
            $this->container->setIncrementId($pushResult->getIncrementId());
            $this->container->setService(ServiceInterface::SERVICE_KCO);
            $this->apiLogger->logCallback($this->container, ApiInterface::ACTIONS['push'], $this->request, []);

            $this->logger->debug('Push: success');

            return $this->result->getJsonResult(200);
        }

        if ($pushResult->getOutcome() === PushResult::OUTCOME_BUSY) {
            $exception = $pushResult->getException();

            return $this->result->getJsonResult(
                503,
                ['error' => $exception !== null ? $exception->getMessage() : PushProcessor::BUSY_MESSAGE]
            );
        }

        // create_failed, update_failed and any outcome we do not know: safe failure
        $exception = $pushResult->getException();
        if ($exception !== null) {
            $this->apiLogger->logCallbackException(
                $this->container,
                ApiInterface::ACTIONS['push'],
                $this->request,
                $exception
            );
        }

        return $this->result->getJsonResult(
            500,
            [
                'error' => $pushResult->getOutcome() === PushResult::OUTCOME_CREATE_FAILED
                    ? 'Failed to create order'
                    : 'Failed to update order state'
            ]
        );
    }
}
