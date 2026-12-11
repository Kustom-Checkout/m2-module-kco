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
use Klarna\Kco\Api\RecurringResolverInterface;
use Klarna\Kco\Model\Cart\UpdateCart\CartItemUpdater;
use Klarna\Kco\Model\Cart\UpdateCart\ItemChange;
use Klarna\Kco\Model\Cart\UpdateCart\RequestParser;
use Klarna\Kco\Model\Cart\UpdateCart\UpdateRefusedException;
use Klarna\Kco\Model\Checkout\Kco\Initializer as KcoInitializer;
use Klarna\Kco\Model\Checkout\MutationGuard;
use Klarna\Kco\Model\Checkout\ValidatedMarker;
use Klarna\Kco\Model\WorkflowProvider;
use Klarna\Logger\Api\LoggerInterface;
use Klarna\Logger\Model\Api\Container;
use Klarna\Logger\Model\Api\Logger;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Quote\Model\ResourceModel\Quote as QuoteResource;

/**
 * Update cart callback of the full checkout: Kustom sends the cart lines the shopper wants (quantity change,
 * removal, undo); the quote is changed and the rebuilt order is answered, or the change is refused with a 400.
 *
 * A change is made in one database transaction: saving the quote, the check that the recurring mode stays the same,
 * building the answer and the locking re-read of the validate marker. Any failure rolls the cart back before the
 * failure is logged and answered, so the cart in Magento never differs from the one Kustom keeps.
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
     * @var QuoteResource
     */
    private QuoteResource $quoteResource;
    /**
     * @var RecurringResolverInterface
     */
    private RecurringResolverInterface $recurringResolver;
    /**
     * @var ValidatedMarker
     */
    private ValidatedMarker $validatedMarker;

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
     * @param QuoteResource $quoteResource
     * @param RecurringResolverInterface $recurringResolver
     * @param ValidatedMarker $validatedMarker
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
        RequestInterface $request,
        QuoteResource $quoteResource,
        RecurringResolverInterface $recurringResolver,
        ValidatedMarker $validatedMarker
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
        $this->quoteResource = $quoteResource;
        $this->recurringResolver = $recurringResolver;
        $this->validatedMarker = $validatedMarker;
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
            // The marker the guard sees (same cached instance): a different one at the end means a validate ran
            $seenMarker = $this->workflowProvider->getKcoQuote()->getValidatedAt();
            $this->mutationGuard->guardCallback($kustomId);
            // Also when nothing changes: an inactive quote or a store without the full checkout is never answered
            $this->cartItemUpdater->assertAllowed($quote);

            $changes = $this->requestParser->parse(json_decode((string) $this->request->getContent(), true), $quote);
            if ($changes !== []) {
                $response = $this->applyInTransaction($kustomId, $quote, $changes, $seenMarker);
            } else {
                $response = $this->buildResponse($quote);
            }
        } catch (UpdateRefusedException $e) {
            return $this->getRefusal($e, $e->getMessage());
        } catch (\Throwable $e) {
            // Kustom stores the answer, so the internal message is only logged
            return $this->getRefusal($e, CartItemUpdater::GENERIC_ERROR_TEXT);
        }

        // The change is committed: logging is best-effort and must never turn the answer into a failure
        try {
            $this->apiLogger->logCallback(
                $this->container,
                ApiInterface::ACTIONS['update_cart'],
                $this->request,
                $response
            );
            $this->logger->info('UpdateCart: success');
        } catch (\Throwable $e) {
            $this->logger->error('UpdateCart: logging the success failed: ' . get_class($e));
        }

        return $this->result->getJsonResult(200, $response);
    }

    /**
     * Saving the changes and building the answer in one transaction, rolled back on any failure
     *
     * The rollback happens here, before the caller logs: the logger writes on the same connection and would be
     * rolled back with the cart.
     *
     * @param string $kustomId
     * @param CartInterface $quote
     * @param ItemChange[] $changes
     * @param string|null $seenMarker validated_at as the guard saw it
     * @return array the rebuilt order
     * @throws UpdateRefusedException
     * @throws \Throwable
     */
    private function applyInTransaction(
        string $kustomId,
        CartInterface $quote,
        array $changes,
        ?string $seenMarker
    ): array {
        // The resource's own transaction methods keep Magento's commit-callback pool consistent
        $this->quoteResource->beginTransaction();
        try {
            $this->cartItemUpdater->apply($quote, $changes);
            $this->assertRecurringModeUnchanged($quote);
            $response = $this->buildResponse($quote);
            $this->assertCheckoutUnchanged($kustomId, $seenMarker);
            $this->quoteResource->commit();
        } catch (\Throwable $e) {
            try {
                $this->quoteResource->rollBack();
            } catch (\Throwable $rollbackError) {
                $this->logger->error('UpdateCart: rollback failed: ' . $rollbackError->getMessage());
            }
            throw $e;
        }

        return $response;
    }

    /**
     * The answer is built from the KCO session quote; without changes nothing else would set it
     *
     * @param CartInterface $quote
     * @return array
     */
    private function buildResponse(CartInterface $quote): array
    {
        $this->kcoInitializer->getKcoSession()->setQuote($quote);

        return $this->kcoInitializer->generatedUpdateRequest($quote->getStore());
    }

    /**
     * Refusing a change which flips the recurring mode
     *
     * The Kustom order can not be recreated inside this callback (Initializer::updateKlarnaCheckout does that on the
     * Magento page), so the mode of the cart must stay the one of the stored Kustom quote.
     *
     * @param CartInterface $quote
     * @return void
     * @throws UpdateRefusedException
     */
    private function assertRecurringModeUnchanged(CartInterface $quote): void
    {
        $stored = (bool) $this->workflowProvider->getKcoQuote()->getData('is_recurring');
        if ($this->recurringResolver->isRecurring($quote) !== $stored) {
            throw new UpdateRefusedException(__(
                "This change isn't possible here because it changes the subscription. "
                . 'Please change your cart in the shop.'
            ));
        }
    }

    /**
     * Locking re-read: refuses when a validate wrote its marker meanwhile or the Kustom quote is not active anymore
     *
     * @param string $kustomId
     * @param string|null $seenMarker
     * @return void
     * @throws UpdateRefusedException
     */
    private function assertCheckoutUnchanged(string $kustomId, ?string $seenMarker): void
    {
        $state = $this->validatedMarker->readForUpdate($kustomId);
        if ($state === null
            || $state['is_active'] !== 1
            || ($state['validated_at'] !== null && $state['validated_at'] !== $seenMarker)
        ) {
            throw new UpdateRefusedException(
                __('The checkout changed while the cart was being updated. Please try again.')
            );
        }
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
            try {
                $this->apiLogger->logCallbackException(
                    $this->container,
                    ApiInterface::ACTIONS['update_cart'],
                    $this->request,
                    $e
                );
            } catch (\Throwable $logError) {
                $this->logger->error('UpdateCart: logging the failure failed: ' . $logError->getMessage());
            }
        }

        return $this->result->getJsonResult(400, [
            'error_type' => 'approval_failed',
            'error_text' => $text
        ]);
    }
}
