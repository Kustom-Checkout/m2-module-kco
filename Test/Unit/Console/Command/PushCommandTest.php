<?php
/**
 * Copyright © Kustom AB
 *
 * For the full copyright and license information, please view the NOTICE
 * and LICENSE files that were distributed with this source code.
 */
declare(strict_types=1);

namespace Klarna\Kco\Test\Unit\Console\Command;

use Klarna\Backend\Model\Api\Factory as OrderManagementFactory;
use Klarna\Base\Exception as KlarnaException;
use Klarna\Kco\Console\Command\PushCommand;
use Klarna\Kco\Model\Order\Order as CheckoutOrder;
use Klarna\Kco\Model\Quote as KcoQuote;
use Klarna\Kco\Model\Order\PushProcessor;
use Klarna\Kco\Model\Order\PushProcessorFactory;
use Klarna\Kco\Model\Order\PushResult;
use Klarna\Kco\Model\Order\Recovery\ResolvedSource;
use Klarna\Kco\Model\Order\Recovery\SourceResolver;
use Klarna\Kco\Model\WorkflowProvider;
use Klarna\Logger\Api\LoggerInterface;
use Magento\Framework\App\Area;
use Magento\Framework\App\AreaList;
use Magento\Framework\App\State;
use Magento\Framework\Config\ScopeInterface as ConfigScopeInterface;
use Magento\Framework\Phrase;
use Magento\Quote\Model\Quote;
use Magento\Sales\Model\Order;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @coversDefaultClass \Klarna\Kco\Console\Command\PushCommand
 */
class PushCommandTest extends TestCase
{
    private const KUSTOM_ORDER_ID = 'kustom-order-1';

    /**
     * @var WorkflowProvider|MockObject
     */
    private $workflowProvider;
    /**
     * @var CheckoutOrder|MockObject
     */
    private $checkoutOrder;
    /**
     * @var SourceResolver|MockObject
     */
    private $sourceResolver;
    /**
     * @var PushProcessor|MockObject
     */
    private $pushProcessor;
    /**
     * @var KcoQuote|MockObject
     */
    private $kcoQuote;
    /**
     * @var bool
     */
    private bool $kcoQuoteMissing = false;
    /**
     * @var string[]
     */
    private array $logged = [];
    /**
     * @var CommandTester
     */
    private CommandTester $tester;

    protected function setUp(): void
    {
        $this->logged = [];
        $this->kcoQuoteMissing = false;
        $this->kcoQuote = $this->createMock(KcoQuote::class);
        $this->workflowProvider = $this->createMock(WorkflowProvider::class);
        $this->checkoutOrder = $this->createMock(CheckoutOrder::class);
        $this->sourceResolver = $this->createMock(SourceResolver::class);
        $this->pushProcessor = $this->createMock(PushProcessor::class);

        $store = $this->createMock(StoreInterface::class);
        $store->method('getId')->willReturn(1);
        $store->method('getCode')->willReturn('default');
        $magentoOrder = $this->createMock(Order::class);
        $magentoOrder->method('getStore')->willReturn($store);
        $this->workflowProvider->method('getMagentoOrder')->willReturn($magentoOrder);
        $this->workflowProvider->method('getMagentoQuote')->willReturn($this->createMock(Quote::class));
        $this->workflowProvider->method('getKcoQuote')->willReturnCallback(function () {
            if ($this->kcoQuoteMissing) {
                throw new KlarnaException(new Phrase('no quote'));
            }

            return $this->kcoQuote;
        });

        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);
        $areaList = $this->createMock(AreaList::class);
        $areaList->method('getArea')->willReturn($this->createMock(Area::class));
        $state = $this->createMock(State::class);
        $state->method('emulateAreaCode')->willReturnCallback(
            static fn(string $area, callable $callback) => $callback()
        );
        $factory = $this->createMock(PushProcessorFactory::class);
        $factory->method('create')->willReturn($this->pushProcessor);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('debug')->willReturnCallback(function ($message): void {
            $this->logged[] = (string)$message;
        });

        $this->tester = new CommandTester(new PushCommand(
            $factory,
            $this->workflowProvider,
            $this->checkoutOrder,
            $this->sourceResolver,
            $storeManager,
            $state,
            $areaList,
            $this->createMock(ConfigScopeInterface::class),
            $this->createMock(OrderManagementFactory::class),
            $logger
        ));
    }

    /**
     * @covers ::execute
     */
    public function testRealRunLogsStartOutcomeAndExitCode(): void
    {
        $this->checkoutOrder->method('isMagentoOrderExists')->willReturn(true);
        $this->pushProcessor->method('process')
            ->willReturn(new PushResult(PushResult::OUTCOME_ALREADY_EXISTED, '100000001'));

        $this->assertSame(0, $this->tester->execute(['kustom_order_id' => self::KUSTOM_ORDER_ID]));

        $this->assertSame(
            [
                'Push CLI: start kustom-order-1 dry-run=0 store=default',
                'Push CLI: already_existed increment=100000001',
            ],
            $this->logged
        );
    }

    /**
     * @covers ::execute
     */
    public function testRealRunLogsCheckoutSourceAndFailureMessage(): void
    {
        $this->missingOrder(new ResolvedSource(ResolvedSource::KIND_CHECKOUT, null, null, null, null, null, null, ''));
        $this->pushProcessor->method('process')->willReturn(
            new PushResult(PushResult::OUTCOME_CREATE_FAILED, null, new \Exception('Quote is not valid'))
        );

        $this->assertSame(1, $this->tester->execute(['kustom_order_id' => self::KUSTOM_ORDER_ID]));

        $this->assertContains('Push CLI: source=checkout', $this->logged);
        $this->assertContains('Push CLI: create_failed increment=-', $this->logged);
        $this->assertContains('Push CLI: error create_failed: Quote is not valid', $this->logged);
    }

    /**
     * @covers ::execute
     */
    public function testRealRunLogsRefusal(): void
    {
        $this->missingOrder(new ResolvedSource(
            ResolvedSource::KIND_REFUSED,
            null,
            'EXPIRED',
            null,
            null,
            'Order Management status is EXPIRED'
        ));
        $this->pushProcessor->expects($this->never())->method('process');

        $this->assertSame(1, $this->tester->execute(['kustom_order_id' => self::KUSTOM_ORDER_ID]));

        $this->assertSame(
            [
                'Push CLI: start kustom-order-1 dry-run=0 store=default',
                'Push CLI: refused: Order Management status is EXPIRED',
            ],
            $this->logged
        );
    }

    /**
     * @covers ::execute
     */
    public function testDryRunLogsOrderManagementSourceAndResult(): void
    {
        $this->missingOrder(new ResolvedSource(
            ResolvedSource::KIND_ORDER_MANAGEMENT,
            null,
            'AUTHORIZED'
        ));
        $this->pushProcessor->expects($this->never())->method('process');

        $this->assertSame(
            0,
            $this->tester->execute(['kustom_order_id' => self::KUSTOM_ORDER_ID, '--dry-run' => true])
        );

        $this->assertSame('Push CLI: start kustom-order-1 dry-run=1 store=default', $this->logged[0]);
        $this->assertContains(
            'Push CLI: source=order_management om-status=AUTHORIZED',
            $this->logged
        );
        $this->assertStringContainsString(
            'Dry run: The push would attempt to create the order from Order Management',
            $this->tester->getDisplay()
        );
        $this->assertCount(2, $this->logged, 'A dry run logs only the start and the source');
    }

    /**
     * @param string $status
     * @param string $expectedText
     * @param string $unexpectedText
     *
     * @covers ::execute
     * @dataProvider omMissingOrderDryRunProvider
     */
    #[DataProvider('omMissingOrderDryRunProvider')]
    public function testDryRunOfMissingOrderDescribesStateUpdateByStatus(
        string $status,
        string $expectedText,
        string $unexpectedText
    ): void {
        $this->missingOrder(new ResolvedSource(ResolvedSource::KIND_ORDER_MANAGEMENT, null, $status));
        $this->pushProcessor->expects($this->never())->method('process');

        $this->assertSame(
            0,
            $this->tester->execute(['kustom_order_id' => self::KUSTOM_ORDER_ID, '--dry-run' => true])
        );

        $display = $this->tester->getDisplay();
        $this->assertStringContainsString('quote validation not checked), then ' . $expectedText, $display);
        $this->assertStringNotContainsString($unexpectedText, $display);
        $this->assertStringContainsString('No order data was written.', $display);
    }

    /**
     * @return array<string, array<int, string>>
     */
    public static function omMissingOrderDryRunProvider(): array
    {
        return [
            'authorized' => [
                'AUTHORIZED',
                'send the merchant references, acknowledge the order. No order data',
                'cancel the Magento order'
            ],
            'captured' => [
                'CAPTURED',
                'send the merchant references, acknowledge the order, create the invoice when the order can be '
                . 'invoiced. No order data',
                'cancel the Magento order'
            ],
            'cancelled' => [
                'CANCELLED',
                'cancel the Magento order when it can be cancelled. No order data',
                'acknowledge'
            ],
        ];
    }

    /**
     * @covers ::execute
     */
    public function testRealRunCutsLongErrorMessageOnConsoleButLogsItFully(): void
    {
        $this->missingOrder(new ResolvedSource(ResolvedSource::KIND_CHECKOUT, null, null, null, null, null, null, ''));
        $message = str_repeat('a', 250) . str_repeat('b', 100);
        $this->pushProcessor->method('process')->willReturn(
            new PushResult(PushResult::OUTCOME_CREATE_FAILED, null, new \Exception($message))
        );

        $this->assertSame(1, $this->tester->execute(['kustom_order_id' => self::KUSTOM_ORDER_ID]));

        $display = $this->tester->getDisplay();
        $this->assertStringContainsString(
            'Error: ' . str_repeat('a', 250) . str_repeat('b', 50) . ' ... (cut, full message in var/log/klarna.log)',
            $display
        );
        $this->assertStringNotContainsString(str_repeat('b', 51), $display);
        $this->assertContains('Push CLI: error create_failed: ' . $message, $this->logged);
    }

    /**
     * @covers ::execute
     */
    public function testRealRunKeepsShortErrorMessageOnConsole(): void
    {
        $this->missingOrder(new ResolvedSource(ResolvedSource::KIND_CHECKOUT, null, null, null, null, null, null, ''));
        $message = str_repeat('c', 300);
        $this->pushProcessor->method('process')->willReturn(
            new PushResult(PushResult::OUTCOME_CREATE_FAILED, null, new \Exception($message))
        );

        $this->tester->execute(['kustom_order_id' => self::KUSTOM_ORDER_ID]);

        $display = $this->tester->getDisplay();
        $this->assertStringContainsString('Error: ' . $message, $display);
        $this->assertStringNotContainsString('(cut', $display);
    }

    /**
     * @covers ::execute
     */
    public function testDryRunLogsRefusalWhenResolverThrows(): void
    {
        $this->checkoutOrder->method('isMagentoOrderExists')->willReturn(false);
        $this->workflowProvider->method('getKlarnaOrder')->willThrowException(new KlarnaException(new Phrase('none')));
        $this->sourceResolver->method('resolve')->willThrowException(new KlarnaException(new Phrase('no quote')));

        $this->assertSame(
            1,
            $this->tester->execute(['kustom_order_id' => self::KUSTOM_ORDER_ID, '--dry-run' => true])
        );

        $this->assertContains('Push CLI: error: no quote', $this->logged);
        $this->assertStringContainsString(
            'Dry run: The push would fail: no order can be created.',
            $this->tester->getDisplay()
        );
    }

    /**
     * @covers ::execute
     * @dataProvider runModeProvider
     * @param bool $dryRun
     * @return void
     */
    #[DataProvider('runModeProvider')]
    public function testOrderManagementSourceNotesMissingRecurringTokenForRecurringQuote(bool $dryRun): void
    {
        $this->kcoQuote->method('getData')->with('is_recurring')->willReturn(1);
        $output = $this->executeWithOrderManagementSource($dryRun);

        $this->assertStringContainsString('Note: recurring token not available from Order Management.', $output);
    }

    /**
     * @covers ::execute
     * @dataProvider runModeProvider
     * @param bool $dryRun
     * @return void
     */
    #[DataProvider('runModeProvider')]
    public function testOrderManagementSourceHasNoRecurringNoteForNormalQuote(bool $dryRun): void
    {
        $this->kcoQuote->method('getData')->with('is_recurring')->willReturn(null);
        $output = $this->executeWithOrderManagementSource($dryRun);

        $this->assertStringContainsString('Note: checkbox choices not available from Order Management.', $output);
        $this->assertStringNotContainsString('recurring token', $output);
    }

    /**
     * @covers ::execute
     * @dataProvider runModeProvider
     * @param bool $dryRun
     * @return void
     */
    #[DataProvider('runModeProvider')]
    public function testOrderManagementSourceHasNoRecurringNoteWhenQuoteIsMissing(bool $dryRun): void
    {
        $this->kcoQuoteMissing = true;
        $output = $this->executeWithOrderManagementSource($dryRun);

        $this->assertStringContainsString('Source: Order Management (Checkout returned 404)', $output);
        $this->assertStringNotContainsString('recurring token', $output);
    }

    /**
     * @return array<string, array<int, bool>>
     */
    public static function runModeProvider(): array
    {
        return ['real run' => [false], 'dry run' => [true]];
    }

    /**
     * Runs the command for an order that only Order Management can still read
     *
     * @param bool $dryRun
     * @return string The console output
     */
    private function executeWithOrderManagementSource(bool $dryRun): string
    {
        $this->missingOrder(new ResolvedSource(ResolvedSource::KIND_ORDER_MANAGEMENT, null, 'AUTHORIZED'));
        $this->pushProcessor->method('process')->willReturn(new PushResult(PushResult::OUTCOME_CREATED, '100000001'));
        $this->tester->execute(['kustom_order_id' => self::KUSTOM_ORDER_ID, '--dry-run' => $dryRun]);

        return $this->tester->getDisplay();
    }

    /**
     * No Magento order and no Kustom order row, so the source resolver is asked
     *
     * @param ResolvedSource $resolved
     * @return void
     */
    private function missingOrder(ResolvedSource $resolved): void
    {
        $this->checkoutOrder->method('isMagentoOrderExists')->willReturn(false);
        $this->workflowProvider->method('getKlarnaOrder')->willThrowException(new KlarnaException(new Phrase('none')));
        $this->sourceResolver->method('resolve')->willReturn($resolved);
    }
}
