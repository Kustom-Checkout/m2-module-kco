<?php
/**
 * Copyright © Kustom AB
 *
 * For the full copyright and license information, please view the NOTICE
 * and LICENSE files that were distributed with this source code.
 */
declare(strict_types=1);

namespace Klarna\Kco\Controller\Api;

use Klarna\Base\Api\ServiceInterface;
use Klarna\Base\Controller\CsrfAbstract;
use Klarna\Base\Model\Responder\Result;
use Klarna\Kco\Api\ApiInterface;
use Klarna\Kco\Model\Cart\UpdateCart\CartItemUpdater;
use Klarna\Kco\Model\Cart\UpdateCart\RequestParser;
use Klarna\Kco\Model\Cart\UpdateCart\UpdateRefusedException;
use Klarna\Kco\Model\Checkout\Kco\Initializer as KcoInitializer;
use Klarna\Kco\Model\Checkout\MutationGuard;
use Klarna\Kco\Model\WorkflowProvider;
use Klarna\Logger\Api\LoggerInterface;
use Klarna\Logger\Model\Api\Container;
use Klarna\Logger\Model\Api\Logger;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json;

/**
 * Update cart callback of the full checkout: Kustom sends the cart lines the shopper wants (quantity change,
 * removal, undo); the quote is changed and the rebuilt order is answered, or the change is refused with a 400.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 * @api
 */
class UpdateCart extends CsrfAbstract implements HttpPostActionInterface
{
    /**
     * @var LoggerInterface
     */
    private LoggerInterface $logger;
    /**
     * @var KcoInitializer
     */
    private KcoInitializer $kcoInitializer;
    /**
     * @var Result
     */
    private Result $result;
    /**
     * @var Logger
     */
    private Logger $apiLogger;
    /**
     * @var Container
     */
    private Container $container;
    /**
     * @var WorkflowProvider
     */
    private WorkflowProvider $workflowProvider;
    /**
     * @var MutationGuard
     */
    private MutationGuard $mutationGuard;
    /**
     * @var RequestParser
     */
    private RequestParser $requestParser;
    /**
     * @var CartItemUpdater
     */
    private CartItemUpdater $cartItemUpdater;
    /**
     * @var RequestInterface
     */
    private RequestInterface $request;

    /**
     * @param LoggerInterface $logger
     * @param KcoInitializer $kcoInitializer
     * @param Result $result
     * @param Logger $apiLogger
     * @param Container $container
     * @param WorkflowProvider $workflowProvider
     * @param MutationGuard $mutationGuard
     * @param RequestParser $requestParser
     * @param CartItemUpdater $cartItemUpdater
     * @param RequestInterface $request
     * @SuppressWarnings(PHPMD.ExcessiveParameterList)
     * @codeCoverageIgnore
     */
    public function __construct(
        LoggerInterface $logger,
        KcoInitializer $kcoInitializer,
        Result $result,
        Logger $apiLogger,
        Container $container,
        WorkflowProvider $workflowProvider,
        MutationGuard $mutationGuard,
        RequestParser $requestParser,
        CartItemUpdater $cartItemUpdater,
        RequestInterface $request
    ) {
        $this->logger = $logger;
        $this->kcoInitializer = $kcoInitializer;
        $this->result = $result;
        $this->apiLogger = $apiLogger;
        $this->container = $container;
        $this->workflowProvider = $workflowProvider;
        $this->mutationGuard = $mutationGuard;
        $this->requestParser = $requestParser;
        $this->cartItemUpdater = $cartItemUpdater;
        $this->request = $request;
    }

    /**
     * API call to change the cart via callback from Kustom
     *
     * @return Json
     */
    public function execute()
    {
        $this->logger->info('UpdateCart: start');
        $this->container->setService(ServiceInterface::SERVICE_KCO);

        try {
            $kustomId = (string) $this->request->getParam('id', '');
            $this->workflowProvider->setKlarnaOrderId($kustomId);
            $quote = $this->workflowProvider->getMagentoQuote();
            $this->mutationGuard->guardCallback($kustomId);
            // Also when nothing changes: an inactive quote or a store without the full checkout is never answered
            $this->cartItemUpdater->assertAllowed($quote);

            $changes = $this->requestParser->parse(json_decode((string) $this->request->getContent(), true), $quote);
            if ($changes !== []) {
                $this->cartItemUpdater->apply($quote, $changes);
            }

            // The answer is built from the KCO session quote; without changes nothing else would set it
            $this->kcoInitializer->getKcoSession()->setQuote($quote);
            $response = $this->kcoInitializer->generatedUpdateRequest($quote->getStore());
        } catch (UpdateRefusedException $e) {
            return $this->getRefusal($e, $e->getMessage());
        } catch (\Throwable $e) {
            // Kustom stores the answer, so the internal message is only logged
            return $this->getRefusal($e, CartItemUpdater::GENERIC_ERROR_TEXT);
        }

        $this->apiLogger->logCallback(
            $this->container,
            ApiInterface::ACTIONS['update_cart'],
            $this->request,
            $response
        );
        $this->logger->info('UpdateCart: success');

        return $this->result->getJsonResult(200, $response);
    }

    /**
     * Logging the failure and answering with a 400 (never a 500)
     *
     * @param \Throwable $e
     * @param string $text
     * @return Json
     */
    private function getRefusal(\Throwable $e, string $text): Json
    {
        $this->logger->error('UpdateCart: ' . get_class($e) . ': ' . $e->getMessage());
        if ($e instanceof \Exception) {
            $this->apiLogger->logCallbackException(
                $this->container,
                ApiInterface::ACTIONS['update_cart'],
                $this->request,
                $e
            );
        }

        return $this->result->getJsonResult(400, [
            'error_type' => 'approval_failed',
            'error_text' => $text
        ]);
    }
}
