<?php

/**
 * Copyright © Kustom AB
 *
 * For the full copyright and license information, please view the NOTICE
 * and LICENSE files that were distributed with this source code.
 */

declare(strict_types=1);

namespace Klarna\Kco\Console\Command;

use Klarna\Backend\Model\Api\Factory as OrderManagementFactory;
use Klarna\Base\Exception as KlarnaException;
use Klarna\Kco\Api\ApiInterface as KcoApiInterface;
use Klarna\Kco\Model\Order\Order as CheckoutOrder;
use Klarna\Kco\Model\Order\PushProcessor;
use Klarna\Kco\Model\Order\PushProcessorFactory;
use Klarna\Kco\Model\Order\PushResult;
use Klarna\Kco\Model\Order\Recovery\ResolvedSource;
use Klarna\Kco\Model\Order\Recovery\SourceResolver;
use Klarna\Kco\Model\Payment\Kco;
use Klarna\Kco\Model\WorkflowProvider;
use Klarna\Logger\Api\LoggerInterface;
use Magento\Framework\App\Area;
use Magento\Framework\App\AreaList;
use Magento\Framework\App\State;
use Magento\Framework\Config\ScopeInterface as ConfigScopeInterface;
use Magento\Framework\Console\Cli;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Runs the push logic for one Kustom order by hand, with the same flow as the push callback. Prints the Kustom order
 * id, increment id, store code, data source, outcome and error message, never names, addresses, emails or tokens.
 *
 * The collaborators the console list would otherwise build on every bin/magento run are proxies (see di.xml).
 *
 * @internal
 */
class PushCommand extends Command
{
    public const ARGUMENT_KUSTOM_ORDER_ID = 'kustom_order_id';
    public const OPTION_DRY_RUN = 'dry-run';

    /**
     * Exit code when another request holds the creation lock (the push answers 503 here): retry later
     */
    public const RETURN_BUSY = 2;

    /**
     * Longest error message printed on the console; the log holds the full message
     */
    private const CONSOLE_MESSAGE_LIMIT = 300;

    /**
     * Data sources of the Kustom order. Order Management is only used when the Checkout API answers 404.
     */
    public const SOURCE_CHECKOUT = 'Checkout';
    public const SOURCE_ORDER_MANAGEMENT = 'Order Management (Checkout returned 404)';

    /**
     * @var PushProcessorFactory
     */
    private PushProcessorFactory $pushProcessorFactory;
    /**
     * @var WorkflowProvider
     */
    private WorkflowProvider $workflowProvider;
    /**
     * @var CheckoutOrder
     */
    private CheckoutOrder $checkoutOrder;
    /**
     * @var SourceResolver
     */
    private SourceResolver $sourceResolver;
    /**
     * @var StoreManagerInterface
     */
    private StoreManagerInterface $storeManager;
    /**
     * @var State
     */
    private State $appState;
    /**
     * @var AreaList
     */
    private AreaList $areaList;
    /**
     * @var ConfigScopeInterface
     */
    private ConfigScopeInterface $configScope;
    /**
     * @var OrderManagementFactory
     */
    private OrderManagementFactory $orderManagementFactory;
    /**
     * @var LoggerInterface
     */
    private LoggerInterface $logger;

    /**
     * @param PushProcessorFactory   $pushProcessorFactory
     * @param WorkflowProvider       $workflowProvider
     * @param CheckoutOrder          $checkoutOrder
     * @param SourceResolver         $sourceResolver
     * @param StoreManagerInterface  $storeManager
     * @param State                  $appState
     * @param AreaList               $areaList
     * @param ConfigScopeInterface   $configScope
     * @param OrderManagementFactory $orderManagementFactory
     * @param LoggerInterface        $logger
     * @param string|null            $name
     */
    public function __construct(
        PushProcessorFactory $pushProcessorFactory,
        WorkflowProvider $workflowProvider,
        CheckoutOrder $checkoutOrder,
        SourceResolver $sourceResolver,
        StoreManagerInterface $storeManager,
        State $appState,
        AreaList $areaList,
        ConfigScopeInterface $configScope,
        OrderManagementFactory $orderManagementFactory,
        LoggerInterface $logger,
        ?string $name = null
    ) {
        parent::__construct($name);
        $this->pushProcessorFactory = $pushProcessorFactory;
        $this->workflowProvider = $workflowProvider;
        $this->checkoutOrder = $checkoutOrder;
        $this->sourceResolver = $sourceResolver;
        $this->storeManager = $storeManager;
        $this->appState = $appState;
        $this->areaList = $areaList;
        $this->configScope = $configScope;
        $this->orderManagementFactory = $orderManagementFactory;
        $this->logger = $logger;
    }

    /**
     * @inheritDoc
     */
    protected function configure(): void
    {
        $this->setName('kustom:kco:push')
            ->setDescription(
                'Runs the push for a Kustom order: creates the Magento order when missing and updates its state'
            )
            ->addArgument(
                self::ARGUMENT_KUSTOM_ORDER_ID,
                InputArgument::REQUIRED,
                'Kustom order id'
            )
            ->addOption(
                self::OPTION_DRY_RUN,
                null,
                InputOption::VALUE_NONE,
                'Only reads (local lookup, Kustom Checkout or Order Management GET) and prints what the push would do'
            );
    }

    /**
     * @inheritDoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $kustomOrderId = trim((string)$input->getArgument(self::ARGUMENT_KUSTOM_ORDER_ID));
        if ($kustomOrderId === '') {
            $output->writeln('<error>The Kustom order id is empty.</error>');
            return Cli::RETURN_FAILURE;
        }
        $dryRun = (bool)$input->getOption(self::OPTION_DRY_RUN);

        // The push callback is a frontend request: observers and plugins of the frontend area must run
        $previousScope = $this->configScope->getCurrentScope();
        try {
            $this->areaList->getArea(Area::AREA_FRONTEND)->load(Area::PART_CONFIG);
            $this->configScope->setCurrentScope(Area::AREA_FRONTEND);

            return (int)$this->appState->emulateAreaCode(
                Area::AREA_FRONTEND,
                function () use ($kustomOrderId, $dryRun, $output): int {
                    return $this->runInStore($kustomOrderId, $dryRun, $output);
                }
            );
        } finally {
            $this->configScope->setCurrentScope($previousScope);
        }
    }

    /**
     * Runs with the store of the Kustom order as current store
     *
     * The API services read credentials and url of the current store. The previous store is restored afterwards.
     *
     * @param string          $kustomOrderId
     * @param bool            $dryRun
     * @param OutputInterface $output
     * @return int
     */
    private function runInStore(string $kustomOrderId, bool $dryRun, OutputInterface $output): int
    {
        $store = $this->resolveStore($kustomOrderId);
        $previousStoreId = null;
        if ($store !== null) {
            $previousStoreId = $this->storeManager->getStore()->getId();
            $this->storeManager->setCurrentStore($store->getId());
        }

        try {
            $this->printLine($output, 'Kustom order id', $kustomOrderId);
            $storeCode = $store === null ? '(not resolved)' : (string)$store->getCode();
            $this->printLine($output, 'Store', $storeCode);
            $this->logger->debug(
                'Push CLI: start ' . $kustomOrderId . ' dry-run=' . ($dryRun ? '1' : '0')
                . ' store=' . ($store === null ? 'unresolved' : $storeCode)
            );
            $exitCode = $dryRun ? $this->dryRun($kustomOrderId, $output) : $this->push($kustomOrderId, $output);
            $this->logger->debug('Push CLI: exit code ' . $exitCode);

            return $exitCode;
        } finally {
            if ($previousStoreId !== null) {
                $this->restoreStore($previousStoreId);
            }
        }
    }

    /**
     * Restores the previous current store. Best effort: the process ends right after this command.
     *
     * @param int|string $storeId
     * @return void
     */
    private function restoreStore($storeId): void
    {
        try {
            $this->storeManager->setCurrentStore($storeId);
        } catch (\Throwable $e) {
            return;
        }
    }

    /**
     * Resolves the store of the Magento order, else of the Magento quote. Null when neither exists.
     *
     * @param string $kustomOrderId
     * @return StoreInterface|null
     */
    private function resolveStore(string $kustomOrderId): ?StoreInterface
    {
        $this->workflowProvider->setKlarnaOrderId($kustomOrderId);
        try {
            return $this->workflowProvider->getMagentoOrder()->getStore();
        } catch (KlarnaException $e) {
            // No Magento order yet: the store comes from the quote
            return $this->resolveQuoteStore();
        }
    }

    /**
     * Resolves the store of the Magento quote behind the Kustom order. Null when there is none.
     *
     * @return StoreInterface|null
     */
    private function resolveQuoteStore(): ?StoreInterface
    {
        try {
            return $this->workflowProvider->getMagentoQuote()->getStore();
        } catch (KlarnaException $e) {
            return null;
        }
    }

    /**
     * Runs the push logic and maps the outcome to the exit code
     *
     * A missing order is created from the Checkout API exactly like the push does. Only when the Checkout API answers
     * 404 the order is created from Order Management.
     *
     * @param string          $kustomOrderId
     * @param OutputInterface $output
     * @return int
     */
    private function push(string $kustomOrderId, OutputInterface $output): int
    {
        $source = null;
        $resolved = $this->resolveMissingOrder($kustomOrderId);
        if ($resolved !== null) {
            if ($resolved->getKind() === ResolvedSource::KIND_ORDER_MANAGEMENT) {
                $this->printLine($output, 'Source', self::SOURCE_ORDER_MANAGEMENT);
                $this->logSource($resolved);
                $this->printOrderManagementInfo($output, $resolved);
                $source = $resolved->getOrder();
            } elseif ($this->isCheckoutSource($resolved)) {
                // Also a failed Checkout read: the push flow runs unchanged and reports its own failure
                $this->printLine($output, 'Source', self::SOURCE_CHECKOUT);
                $this->logSource($resolved);
            } else {
                $this->logRefused($resolved->getKind(), (string)$resolved->getMessage());
                $this->logger->debug('Push CLI: ' . $resolved->getKind() . ' increment id -');
                $this->printLine($output, 'Increment id', '-');
                $this->printLine($output, 'Outcome', $resolved->getKind());
                $this->printLine($output, 'Error', (string)$resolved->getMessage());

                return Cli::RETURN_FAILURE;
            }
        }

        $result = $this->pushProcessorFactory->create()->process($kustomOrderId, $source);

        $this->logger->debug(
            'Push CLI: ' . $result->getOutcome() . ' increment id ' . ($result->getIncrementId() ?? '-')
        );
        $this->printLine($output, 'Increment id', $result->getIncrementId() ?? '-');
        $this->printLine($output, 'Outcome', $result->getOutcome());
        $exception = $result->getException();
        if ($exception !== null) {
            $this->logger->debug('Push CLI: error ' . $result->getOutcome() . ': ' . $exception->getMessage());
            $this->printLine($output, 'Error', $this->cutMessage($exception->getMessage()));
        } elseif ($result->getOutcome() === PushResult::OUTCOME_BUSY) {
            $this->printLine($output, 'Error', PushProcessor::BUSY_MESSAGE);
        }
        if ($result->getOutcome() === PushResult::OUTCOME_UPDATE_FAILED && $this->hasNoKustomOrderRow()) {
            // Order::createMagentoOrder returns the Magento order that uses the reserved increment id of the quote
            // without saving a Kustom order row; the state update then has no row to work on.
            $this->printLine(
                $output,
                'Note',
                'A Magento order with the reserved increment id of the quote already exists but has no Kustom '
                . 'order row. Nothing new was created; check that order by hand. An order email may have been sent '
                . 'again.'
            );
        }

        if ($result->isSuccessful()) {
            return Cli::RETURN_SUCCESS;
        }

        return $result->getOutcome() === PushResult::OUTCOME_BUSY ? self::RETURN_BUSY : Cli::RETURN_FAILURE;
    }

    /**
     * Resolves where the order is created from
     *
     * Null when no order is to be created (the Magento order or the Kustom order row exists) or when there is no
     * quote: the processor then runs exactly like the push.
     *
     * @param string $kustomOrderId
     * @return ResolvedSource|null
     */
    private function resolveMissingOrder(string $kustomOrderId): ?ResolvedSource
    {
        if ($this->checkoutOrder->isMagentoOrderExists($kustomOrderId) || $this->kustomOrderRowExists()) {
            return null;
        }

        try {
            $quote = $this->workflowProvider->getMagentoQuote();
        } catch (KlarnaException $e) {
            return null;
        }

        return $this->sourceResolver->resolve($kustomOrderId, $quote);
    }

    /**
     * Whether the push flow itself reads the Checkout API for this result
     *
     * That is a Checkout read that succeeded or failed with anything but 404.
     *
     * @param ResolvedSource $resolved
     * @return bool
     */
    private function isCheckoutSource(ResolvedSource $resolved): bool
    {
        return $resolved->getKind() === ResolvedSource::KIND_CHECKOUT
            || ($resolved->getKind() === ResolvedSource::KIND_ERROR
                && $resolved->getFailedSource() === ResolvedSource::FAILED_CHECKOUT);
    }

    /**
     * Prints the expiry and the notes about what Order Management cannot supply
     *
     * @param OutputInterface $output
     * @param ResolvedSource  $resolved
     * @return void
     */
    private function printOrderManagementInfo(OutputInterface $output, ResolvedSource $resolved): void
    {
        $expiresAt = $resolved->getExpiresAt();
        if ($expiresAt !== null) {
            $this->printLine($output, 'Expires at', $expiresAt);
            if ($this->isAuthorizationExpired($resolved)) {
                $this->printLine(
                    $output,
                    'Warning',
                    'the Kustom authorization expired at ' . $expiresAt . '; no payment may be capturable.'
                );
            }
        }

        $this->printLine($output, 'Note', 'checkbox choices not available from Order Management.');
        if ($this->isRecurringQuote()) {
            $this->printLine($output, 'Note', 'recurring token not available from Order Management.');
        }
    }

    /**
     * Only a status that still holds an authorization is warned about: a captured order has a past expires_at normally
     *
     * @param ResolvedSource $resolved
     * @return bool
     */
    private function isAuthorizationExpired(ResolvedSource $resolved): bool
    {
        if (!in_array(
            $resolved->getOmStatus(),
            [KcoApiInterface::ORDER_STATUS_AUTHORIZED, KcoApiInterface::ORDER_STATUS_PART_CAPTURED],
            true
        )) {
            return false;
        }

        try {
            return new \DateTimeImmutable((string)$resolved->getExpiresAt())
                < new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Whether the checkout of the quote was started as a recurring one
     *
     * @return bool
     */
    private function isRecurringQuote(): bool
    {
        try {
            return (bool)$this->workflowProvider->getKcoQuote()->getData('is_recurring');
        } catch (KlarnaException $e) {
            return false;
        }
    }

    /**
     * Whether no Kustom order row (klarna_core_order) exists, read fresh
     *
     * @return bool
     */
    private function hasNoKustomOrderRow(): bool
    {
        $this->workflowProvider->clearKlarnaOrder();

        return !$this->kustomOrderRowExists();
    }

    /**
     * Prints what the push would do. Reads only: no lock, no order, no Kustom order row, no acknowledge.
     *
     * @param string          $kustomOrderId
     * @param OutputInterface $output
     * @return int
     */
    private function dryRun(string $kustomOrderId, OutputInterface $output): int
    {
        if ($this->checkoutOrder->isMagentoOrderExists($kustomOrderId)) {
            $incrementId = $this->workflowProvider->getMagentoOrder()->getIncrementId();
            $this->printLine($output, 'Increment id', $incrementId === null ? '-' : (string)$incrementId);

            return $this->dryRunExistingOrder($kustomOrderId, $output);
        }

        if ($this->kustomOrderRowExists()) {
            $this->printLine($output, 'Increment id', '-');
            $this->printDryRun(
                $output,
                'The Kustom order row exists but the Magento order does not. The push would create nothing and '
                . 'fail to update the order state.'
            );

            return Cli::RETURN_FAILURE;
        }

        $this->printLine($output, 'Increment id', '-');

        try {
            $resolved = $this->sourceResolver->resolve($kustomOrderId, $this->workflowProvider->getMagentoQuote());
        } catch (KlarnaException $e) {
            $this->logRefused('error', $e->getMessage());
            $this->printDryRun($output, 'The push would fail: no order can be created.');
            $this->printLine($output, 'Error', $e->getMessage());

            return Cli::RETURN_FAILURE;
        }

        return $this->dryRunMissingOrder($resolved, $output);
    }

    /**
     * Prints what the push would do for a missing order, from the resolved source
     *
     * @param ResolvedSource  $resolved
     * @param OutputInterface $output
     * @return int
     */
    private function dryRunMissingOrder(ResolvedSource $resolved, OutputInterface $output): int
    {
        switch ($resolved->getKind()) {
            case ResolvedSource::KIND_CHECKOUT:
                $this->printLine($output, 'Source', self::SOURCE_CHECKOUT);
                $this->logSource($resolved);

                return $this->dryRunCheckoutStatus((string)$resolved->getCheckoutStatus(), $output);
            case ResolvedSource::KIND_ORDER_MANAGEMENT:
                $this->printLine($output, 'Source', self::SOURCE_ORDER_MANAGEMENT);
                $this->printLine($output, 'OM status', (string)$resolved->getOmStatus());
                $this->logSource($resolved);
                $this->printOrderManagementInfo($output, $resolved);
                $this->printDryRun(
                    $output,
                    'The push would attempt to create the order from Order Management (quote validation not checked), '
                    . 'then ' . $this->describeStateUpdate((string)$resolved->getOmStatus(), false, false)
                    . '. No order data was written.'
                );

                return Cli::RETURN_SUCCESS;
            default:
                if ($this->isCheckoutSource($resolved)) {
                    $this->printLine($output, 'Source', self::SOURCE_CHECKOUT);
                    $this->logSource($resolved);
                }
                if ($resolved->getOmStatus() !== null) {
                    $this->printLine($output, 'OM status', $resolved->getOmStatus());
                }
                $this->logRefused($resolved->getKind(), (string)$resolved->getMessage());
                $this->printDryRun($output, 'The push would fail: no order can be created.');
                $this->printLine($output, 'Error', (string)$resolved->getMessage());

                return Cli::RETURN_FAILURE;
        }
    }

    /**
     * Prints what the push would do with the status of the Checkout order
     *
     * @param string          $status
     * @param OutputInterface $output
     * @return int
     */
    private function dryRunCheckoutStatus(string $status, OutputInterface $output): int
    {
        if ($status !== 'checkout_complete' && $status !== 'created') {
            $this->printDryRun($output, 'The push would fail: the Kustom checkout is not complete.');
            $this->printLine($output, 'Kustom status', $status);

            return Cli::RETURN_FAILURE;
        }

        $this->printDryRun(
            $output,
            'The Kustom checkout is complete; the push would attempt to create the order (quote validation not '
            . 'checked), then update its state from the Kustom Order Management status (usually send the merchant '
            . 'references and acknowledge the order; cancel the Magento order when Kustom reports CANCELLED, '
            . 'create the invoice when it reports CAPTURED). No order data was written.'
        );

        return Cli::RETURN_SUCCESS;
    }

    /**
     * Cuts a long error message for the console; the log holds the full message
     *
     * @param string $message
     * @return string
     */
    private function cutMessage(string $message): string
    {
        if (mb_strlen($message) <= self::CONSOLE_MESSAGE_LIMIT) {
            return $message;
        }

        return mb_substr($message, 0, self::CONSOLE_MESSAGE_LIMIT) . ' ... (cut, full message in var/log/klarna.log)';
    }

    /**
     * Whether a Kustom order row exists for the Kustom order id
     *
     * @return bool
     */
    private function kustomOrderRowExists(): bool
    {
        try {
            $this->workflowProvider->getKlarnaOrder();

            return true;
        } catch (KlarnaException $e) {
            return false;
        }
    }

    /**
     * Reads the Order Management status (read only) and prints what the state update of the push would do
     *
     * @param string          $kustomOrderId
     * @param OutputInterface $output
     * @return int
     */
    private function dryRunExistingOrder(string $kustomOrderId, OutputInterface $output): int
    {
        try {
            $magentoOrder = $this->workflowProvider->getMagentoOrder();
            $omApi = $this->orderManagementFactory->createOmApi(
                (string)($magentoOrder->getPayment()->getMethod() ?: Kco::METHOD_CODE),
                (string)$magentoOrder->getOrderCurrencyCode(),
                $magentoOrder->getStore()
            );
            $omOrder = $omApi->getPlacedKlarnaOrder($kustomOrderId);
            if (!$omOrder->getData('is_successful')) {
                $code = $omOrder->getData('response_status_code') ?? $omOrder->getData('exception_code') ?? 'unknown';
                throw new KlarnaException(
                    __('The Kustom Order Management order could not be read (status code %1).', $code)
                );
            }
            $status = (string)$omOrder->getStatus();
        } catch (LocalizedException $e) {
            $this->logRefused('error', $e->getMessage());
            $this->printDryRun($output, 'The push would fail: the Kustom order could not be read.');
            $this->printLine($output, 'Error', $e->getMessage());

            return Cli::RETURN_FAILURE;
        }

        $this->printLine($output, 'OM status', $status);
        $actions = $this->describeStateUpdate(
            $status,
            (bool)$this->workflowProvider->getKlarnaOrder()->getIsAcknowledged(),
            (bool)$magentoOrder->isCanceled()
        );
        $this->printDryRun(
            $output,
            'The Magento order exists. The push would create nothing and would ' . $actions
            . '. No order data was written.'
        );

        return Cli::RETURN_SUCCESS;
    }

    /**
     * Describes what the state update of the push does for an Order Management status
     *
     * Mirrors Klarna\Kco\Model\Order\Order::updateOrderState.
     *
     * @param string $omStatus
     * @param bool   $acknowledged
     * @param bool   $magentoCanceled
     * @return string
     */
    private function describeStateUpdate(string $omStatus, bool $acknowledged, bool $magentoCanceled): string
    {
        if ($omStatus === KcoApiInterface::ORDER_STATUS_CANCELLED) {
            return 'cancel the Magento order when it can be cancelled';
        }

        $actions = 'send the merchant references';
        $actions .= $acknowledged
            ? ', skip the acknowledge (already acknowledged)'
            : ', acknowledge the order';
        if ($magentoCanceled) {
            $actions .= ', cancel the Kustom order (the Magento order is canceled)';
        }
        if ($omStatus === KcoApiInterface::ORDER_STATUS_CAPTURED) {
            $actions .= ', create the invoice when the order can be invoiced';
        }

        return $actions;
    }

    /**
     * Prints the "Dry run" line and writes the same result to the log
     *
     * @param OutputInterface $output
     * @param string          $text
     * @return void
     */
    private function printDryRun(OutputInterface $output, string $text): void
    {
        $this->logger->debug('Push CLI: dry-run result ' . $text);
        $this->printLine($output, 'Dry run', $text);
    }

    /**
     * Logs the data source the order is created from
     *
     * @param ResolvedSource $resolved
     * @return void
     */
    private function logSource(ResolvedSource $resolved): void
    {
        if ($resolved->getKind() === ResolvedSource::KIND_ORDER_MANAGEMENT) {
            $this->logger->debug(
                'Push CLI: source ' . self::SOURCE_ORDER_MANAGEMENT . ' om-status=' . (string)$resolved->getOmStatus()
            );
            return;
        }
        $this->logger->debug('Push CLI: source ' . self::SOURCE_CHECKOUT);
    }

    /**
     * Logs a refusal or failure with its message (no customer data)
     *
     * @param string $kind
     * @param string $message
     * @return void
     */
    private function logRefused(string $kind, string $message): void
    {
        $this->logger->debug('Push CLI: ' . $kind . ': ' . $message);
    }

    /**
     * Prints one "label: value" line. The value is escaped so that it is never read as console formatting.
     *
     * @param OutputInterface $output
     * @param string          $label
     * @param string          $value
     * @return void
     */
    private function printLine(OutputInterface $output, string $label, string $value): void
    {
        $output->writeln($label . ': ' . OutputFormatter::escape($value));
    }
}
