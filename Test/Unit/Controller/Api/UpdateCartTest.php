<?php
/**
 * Copyright © Kustom AB
 *
 * For the full copyright and license information, please view the NOTICE
 * and LICENSE files that were distributed with this source code.
 */
declare(strict_types=1);

namespace Klarna\Kco\Test\Unit\Controller\Api;

use Klarna\Base\Model\Responder\Result;
use Klarna\Kco\Api\RecurringResolverInterface;
use Klarna\Kco\Controller\Api\UpdateCart;
use Klarna\Kco\Exception\CheckoutLockedException;
use Klarna\Kco\Model\Cart\UpdateCart\CartItemUpdater;
use Klarna\Kco\Model\Cart\UpdateCart\ItemChange;
use Klarna\Kco\Model\Cart\UpdateCart\RequestParser;
use Klarna\Kco\Model\Cart\UpdateCart\UpdateRefusedException;
use Klarna\Kco\Model\Checkout\Kco\Initializer as KcoInitializer;
use Klarna\Kco\Model\Checkout\Kco\Session;
use Klarna\Kco\Model\Checkout\MutationGuard;
use Klarna\Kco\Model\Checkout\ValidatedMarker;
use Klarna\Kco\Model\Quote as KcoQuote;
use Klarna\Kco\Model\WorkflowProvider;
use Klarna\Logger\Api\LoggerInterface;
use Klarna\Logger\Model\Api\Container;
use Klarna\Logger\Model\Api\Logger;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\Json;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\ResourceModel\Quote as QuoteResource;
use Magento\Store\Api\Data\StoreInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * @coversDefaultClass \Klarna\Kco\Controller\Api\UpdateCart
 */
#[AllowMockObjectsWithoutExpectations]
class UpdateCartTest extends TestCase
{
    private const GENERIC_TEXT = CartItemUpdater::GENERIC_ERROR_TEXT;
    private const OLD = '2026-01-01 10:00:00';
    private const NEWER = '2026-01-01 11:00:00';

    /**
     * @var UpdateCart
     */
    private UpdateCart $controller;
    /**
     * @var LoggerInterface|MockObject
     */
    private $logger;
    /**
     * @var KcoInitializer|MockObject
     */
    private $kcoInitializer;
    /**
     * @var Session|MockObject
     */
    private $kcoSession;
    /**
     * @var Result|MockObject
     */
    private $result;
    /**
     * @var Logger|MockObject
     */
    private $apiLogger;
    /**
     * @var WorkflowProvider|MockObject
     */
    private $workflowProvider;
    /**
     * @var MutationGuard|MockObject
     */
    private $mutationGuard;
    /**
     * @var RequestParser|MockObject
     */
    private $requestParser;
    /**
     * @var CartItemUpdater|MockObject
     */
    private $cartItemUpdater;
    /**
     * @var Quote|MockObject
     */
    private $quote;
    /**
     * @var QuoteResource|MockObject
     */
    private $quoteResource;
    /**
     * @var RecurringResolverInterface|MockObject
     */
    private $recurringResolver;
    /**
     * @var ValidatedMarker|MockObject
     */
    private $validatedMarker;
    /**
     * @var KcoQuote|MockObject
     */
    private $kcoQuote;
    /**
     * @var array{code: int|null, data: array|null} what the controller answered
     */
    private array $answer = ['code' => null, 'data' => null];

    protected function setUp(): void
    {
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->kcoInitializer = $this->createMock(KcoInitializer::class);
        $this->kcoSession = $this->createMock(Session::class);
        $this->kcoInitializer->method('getKcoSession')->willReturn($this->kcoSession);
        $this->result = $this->createMock(Result::class);
        $this->result->method('getJsonResult')->willReturnCallback(function (int $code, array $data = []): Json {
            $this->answer = ['code' => $code, 'data' => $data];
            return $this->createMock(Json::class);
        });
        $this->apiLogger = $this->createMock(Logger::class);
        $this->workflowProvider = $this->createMock(WorkflowProvider::class);
        $this->quote = $this->createMock(Quote::class);
        $this->quote->method('getStore')->willReturn($this->createMock(StoreInterface::class));
        $this->workflowProvider->method('getMagentoQuote')->willReturn($this->quote);
        $this->mutationGuard = $this->createMock(MutationGuard::class);
        $this->requestParser = $this->createMock(RequestParser::class);
        $this->cartItemUpdater = $this->createMock(CartItemUpdater::class);

        $quoteResource = $this->createMock(QuoteResource::class);
        $this->quoteResource = $quoteResource;
        $this->recurringResolver = $this->createMock(RecurringResolverInterface::class);
        $this->recurringResolver->method('isRecurring')->willReturn(false);
        $this->validatedMarker = $this->createMock(ValidatedMarker::class);
        $this->validatedMarker->method('readForUpdate')
            ->willReturn(['validated_at' => null, 'is_active' => 1]);
        $this->kcoQuote = $this->createMock(KcoQuote::class);
        $this->kcoQuote->method('getValidatedAt')->willReturn(null);
        $this->kcoQuote->method('getData')->willReturn(0);
        $this->workflowProvider->method('getKcoQuote')->willReturn($this->kcoQuote);

        $request = $this->createMock(Http::class);
        $request->method('getParam')->willReturn('checkout-id-1');
        $request->method('getContent')->willReturn('{"order_lines":[]}');

        $this->quoteResource = $quoteResource;
        $this->controller = new UpdateCart(
            $this->logger,
            $this->kcoInitializer,
            $this->result,
            $this->apiLogger,
            $this->createMock(Container::class),
            $this->workflowProvider,
            $this->mutationGuard,
            $this->requestParser,
            $this->cartItemUpdater,
            $request,
            $quoteResource,
            $this->recurringResolver,
            $this->validatedMarker
        );
    }

    public function testSuccessWithChangesAppliesThemAndAnswersWithTheRebuiltOrder(): void
    {
        $changes = [new ItemChange('A', 2, 10)];
        $order = ['order_lines' => [['reference' => 'A']], 'order_amount' => 100];
        $this->requestParser->method('parse')->with(['order_lines' => []], $this->quote)->willReturn($changes);
        $this->workflowProvider->expects($this->once())->method('setKlarnaOrderId')->with('checkout-id-1');
        $this->mutationGuard->expects($this->once())->method('guardCallback')->with('checkout-id-1');
        $this->cartItemUpdater->expects($this->once())->method('apply')->with($this->quote, $changes);
        $this->kcoSession->expects($this->once())->method('setQuote')->with($this->quote);
        $this->kcoInitializer->method('generatedUpdateRequest')->willReturn($order);
        $this->apiLogger->expects($this->once())->method('logCallback');
        $this->apiLogger->expects($this->never())->method('logCallbackException');

        $this->controller->execute();

        $this->assertSame(['code' => 200, 'data' => $order], $this->answer);
    }

    public function testSuccessWithoutChangesDoesNotApplyButStillSetsTheQuote(): void
    {
        $this->requestParser->method('parse')->willReturn([]);
        $this->cartItemUpdater->expects($this->never())->method('apply');
        $this->kcoSession->expects($this->once())->method('setQuote')->with($this->quote);
        $this->kcoInitializer->method('generatedUpdateRequest')->willReturn(['order_amount' => 5]);

        $this->controller->execute();

        $this->assertSame(200, $this->answer['code']);
        $this->assertSame(['order_amount' => 5], $this->answer['data']);
    }

    public function testNotAllowedQuoteIsRefusedBeforeTheRequestIsParsedEvenWithoutChanges(): void
    {
        $this->cartItemUpdater->expects($this->once())->method('assertAllowed')->with($this->quote)
            ->willThrowException(new UpdateRefusedException(__('The cart can not be changed in this checkout.')));
        $this->requestParser->expects($this->never())->method('parse');
        $this->cartItemUpdater->expects($this->never())->method('apply');
        $this->kcoInitializer->expects($this->never())->method('generatedUpdateRequest');

        $this->controller->execute();

        $this->assertSame(400, $this->answer['code']);
        $this->assertSame('The cart can not be changed in this checkout.', $this->answer['data']['error_text']);
    }

    public function testSuccessCommitsTheTransaction(): void
    {
        $this->requestParser->method('parse')->willReturn([new ItemChange('A', 2, 10)]);
        $this->kcoInitializer->method('generatedUpdateRequest')->willReturn(['order_amount' => 1]);
        $this->quoteResource->expects($this->once())->method('beginTransaction');
        $this->quoteResource->expects($this->once())->method('commit');
        $this->quoteResource->expects($this->never())->method('rollBack');

        $this->controller->execute();

        $this->assertSame(200, $this->answer['code']);
    }

    public function testNoTransactionWithoutChanges(): void
    {
        $this->requestParser->method('parse')->willReturn([]);
        $this->kcoInitializer->method('generatedUpdateRequest')->willReturn(['order_amount' => 1]);
        $this->quoteResource->expects($this->never())->method('beginTransaction');
        $this->quoteResource->expects($this->never())->method('commit');
        $this->quoteResource->expects($this->never())->method('rollBack');

        $this->controller->execute();

        $this->assertSame(200, $this->answer['code']);
    }

    public function testResponseBuildFailureRollsBackBeforeLogging(): void
    {
        $this->requestParser->method('parse')->willReturn([new ItemChange('A', 2, 10)]);
        $this->kcoInitializer->method('generatedUpdateRequest')->willThrowException(new \RuntimeException('boom'));
        $events = [];
        $this->quoteResource->method('beginTransaction')->willReturnCallback(function () use (&$events) {
            $events[] = 'begin';
            return $this->quoteResource;
        });
        $this->quoteResource->expects($this->never())->method('commit');
        $this->quoteResource->method('rollBack')->willReturnCallback(function () use (&$events) {
            $events[] = 'rollback';
            return $this->quoteResource;
        });
        $this->apiLogger->method('logCallbackException')->willReturnCallback(function () use (&$events) {
            $events[] = 'log';
        });

        $this->controller->execute();

        $this->assertSame(['begin', 'rollback', 'log'], $events);
        $this->assertSame(400, $this->answer['code']);
        $this->assertSame(self::GENERIC_TEXT, $this->answer['data']['error_text']);
    }

    public function testRollbackFailureDoesNotMaskTheOriginalError(): void
    {
        $this->requestParser->method('parse')->willReturn([new ItemChange('A', 2, 10)]);
        $this->kcoInitializer->method('generatedUpdateRequest')->willThrowException(new \RuntimeException('boom'));
        $this->quoteResource->method('rollBack')->willThrowException(new \RuntimeException('rollback failed'));
        $this->logger->expects($this->atLeastOnce())->method('error');

        $this->controller->execute();

        $this->assertSame(400, $this->answer['code']);
        $this->assertSame(self::GENERIC_TEXT, $this->answer['data']['error_text']);
    }

    public function testFailingFailureLoggerStillAnswers400(): void
    {
        $this->requestParser->method('parse')->willReturn([new ItemChange('A', 2, 10)]);
        $this->kcoInitializer->method('generatedUpdateRequest')->willThrowException(new \RuntimeException('boom'));
        $this->apiLogger->method('logCallbackException')->willThrowException(new \RuntimeException('db gone'));

        $this->controller->execute();

        $this->assertSame(400, $this->answer['code']);
        $this->assertSame(self::GENERIC_TEXT, $this->answer['data']['error_text']);
    }

    public function testFailingSuccessLoggerAfterCommitStillAnswers200WithoutRollback(): void
    {
        $order = ['order_amount' => 1];
        $this->requestParser->method('parse')->willReturn([new ItemChange('A', 2, 10)]);
        $this->kcoInitializer->method('generatedUpdateRequest')->willReturn($order);
        $this->apiLogger->method('logCallback')->willThrowException(new \RuntimeException('db gone'));
        $this->quoteResource->expects($this->once())->method('commit');
        $this->quoteResource->expects($this->never())->method('rollBack');
        $this->logger->expects($this->atLeastOnce())->method('error');

        $this->controller->execute();

        $this->assertSame(['code' => 200, 'data' => $order], $this->answer);
    }

    public function testRecurringFlipIsRefusedAndRolledBack(): void
    {
        $resolver = $this->createMock(RecurringResolverInterface::class);
        $resolver->method('isRecurring')->willReturn(true);
        $this->recurringResolver = $resolver;
        $this->requestParser->method('parse')->willReturn([new ItemChange('A', 0, 10)]);
        $this->quoteResource->expects($this->once())->method('rollBack');
        $this->quoteResource->expects($this->never())->method('commit');

        $this->buildWith($this->workflowProvider)->execute();

        $this->assertSame(400, $this->answer['code']);
        $this->assertStringContainsString('subscription', $this->answer['data']['error_text']);
    }

    public function testRecurringCartStaysAllowedWhenTheModeIsUnchanged(): void
    {
        $resolver = $this->createMock(RecurringResolverInterface::class);
        $resolver->method('isRecurring')->willReturn(true);
        $kcoQuote = $this->createMock(KcoQuote::class);
        $kcoQuote->method('getValidatedAt')->willReturn(null);
        $kcoQuote->method('getData')->willReturn(1);
        $workflowProvider = $this->createMock(WorkflowProvider::class);
        $workflowProvider->method('getMagentoQuote')->willReturn($this->quote);
        $workflowProvider->method('getKcoQuote')->willReturn($kcoQuote);
        $this->recurringResolver = $resolver;
        $this->requestParser->method('parse')->willReturn([new ItemChange('A', 2, 10)]);
        $this->kcoInitializer->method('generatedUpdateRequest')->willReturn(['order_amount' => 1]);
        $this->quoteResource->expects($this->once())->method('commit');

        $this->buildWith($workflowProvider)->execute();

        $this->assertSame(200, $this->answer['code']);
    }

    /**
     * @param array|null $state
     * @param string|null $seen
     * @param bool $refused
     *
     * @dataProvider markerStateProvider
     */
    #[DataProvider('markerStateProvider')]
    public function testLockedReReadDecidesBetweenCommitAndRollback(?array $state, ?string $seen, bool $refused): void
    {
        $validatedMarker = $this->createMock(ValidatedMarker::class);
        $validatedMarker->method('readForUpdate')->willReturn($state);
        $this->validatedMarker = $validatedMarker;
        $kcoQuote = $this->createMock(KcoQuote::class);
        $kcoQuote->method('getValidatedAt')->willReturn($seen);
        $kcoQuote->method('getData')->willReturn(0);
        $workflowProvider = $this->createMock(WorkflowProvider::class);
        $workflowProvider->method('getMagentoQuote')->willReturn($this->quote);
        $workflowProvider->method('getKcoQuote')->willReturn($kcoQuote);
        $this->requestParser->method('parse')->willReturn([new ItemChange('A', 2, 10)]);
        $this->kcoInitializer->method('generatedUpdateRequest')->willReturn(['order_amount' => 1]);
        $this->quoteResource->expects($refused ? $this->never() : $this->once())->method('commit');
        $this->quoteResource->expects($refused ? $this->once() : $this->never())->method('rollBack');

        $this->buildWith($workflowProvider)->execute();

        $this->assertSame($refused ? 400 : 200, $this->answer['code']);
    }

    /**
     * @return array
     */
    public static function markerStateProvider(): array
    {
        return [
            'unchanged, no marker' => [['validated_at' => null, 'is_active' => 1], null, false],
            'same old marker' => [['validated_at' => self::OLD, 'is_active' => 1], self::OLD, false],
            'validate ran meanwhile' => [['validated_at' => self::OLD, 'is_active' => 1], null, true],
            'newer marker' => [['validated_at' => self::NEWER, 'is_active' => 1], self::OLD, true],
            'row inactive' => [['validated_at' => null, 'is_active' => 0], null, true],
            'row gone' => [null, null, true],
        ];
    }

    public function testRefusalAnswers400WithItsMessage(): void
    {
        $this->requestParser->method('parse')->willReturn([new ItemChange('A', 0, 10)]);
        $this->cartItemUpdater->method('apply')
            ->willThrowException(new UpdateRefusedException(__('The last item of the cart can not be removed.')));
        $this->kcoSession->expects($this->never())->method('setQuote');
        $this->kcoInitializer->expects($this->never())->method('generatedUpdateRequest');
        $this->logger->expects($this->once())->method('error')
            ->with($this->stringContains('The last item of the cart can not be removed.'));
        $this->apiLogger->expects($this->once())->method('logCallbackException');
        $this->apiLogger->expects($this->never())->method('logCallback');

        $this->controller->execute();

        $this->assertSame([
            'code' => 400,
            'data' => [
                'error_type' => 'approval_failed',
                'error_text' => 'The last item of the cart can not be removed.'
            ]
        ], $this->answer);
    }

    public function testParserRefusalAnswers400WithItsMessage(): void
    {
        $this->requestParser->method('parse')
            ->willThrowException(new UpdateRefusedException(__('The cart update request is not valid.')));
        $this->cartItemUpdater->expects($this->never())->method('apply');

        $this->controller->execute();

        $this->assertSame(400, $this->answer['code']);
        $this->assertSame('The cart update request is not valid.', $this->answer['data']['error_text']);
    }

    public function testOtherExceptionAnswers400WithGenericTextAndLogsTheRealError(): void
    {
        $this->requestParser->method('parse')->willReturn([new ItemChange('A', 2, 10)]);
        $this->cartItemUpdater->method('apply')->willThrowException(new \RuntimeException('SQLSTATE secret detail'));
        $this->logger->expects($this->once())->method('error')
            ->with($this->stringContains('SQLSTATE secret detail'));
        $this->apiLogger->expects($this->once())->method('logCallbackException');

        $this->controller->execute();

        $this->assertSame(400, $this->answer['code']);
        $this->assertSame([
            'error_type' => 'approval_failed',
            'error_text' => self::GENERIC_TEXT
        ], $this->answer['data']);
        $this->assertStringNotContainsString('SQLSTATE', (string) json_encode($this->answer));
    }

    public function testErrorIsHandledLikeAnyOtherThrowableWithoutExceptionLogging(): void
    {
        $this->requestParser->method('parse')->willThrowException(new \TypeError('type problem'));
        $this->logger->expects($this->once())->method('error')->with($this->stringContains('type problem'));
        $this->apiLogger->expects($this->never())->method('logCallbackException');

        $this->controller->execute();

        $this->assertSame(400, $this->answer['code']);
        $this->assertSame(self::GENERIC_TEXT, $this->answer['data']['error_text']);
    }

    public function testLockedCheckoutIsAnswered400WithGenericTextAndNothingIsChanged(): void
    {
        $this->mutationGuard->method('guardCallback')->willThrowException(new CheckoutLockedException());
        $this->requestParser->expects($this->never())->method('parse');
        $this->cartItemUpdater->expects($this->never())->method('apply');
        $this->kcoSession->expects($this->never())->method('setQuote');

        $this->controller->execute();

        $this->assertSame(400, $this->answer['code']);
        $this->assertSame(self::GENERIC_TEXT, $this->answer['data']['error_text']);
    }

    public function testUnknownCheckoutIdIsAnswered400(): void
    {
        $workflowProvider = $this->createMock(WorkflowProvider::class);
        $workflowProvider->method('getMagentoQuote')
            ->willThrowException(new \Magento\Framework\Exception\NoSuchEntityException(__('No such quote')));
        $this->requestParser->expects($this->never())->method('parse');
        $controller = $this->buildWith($workflowProvider);

        $controller->execute();

        $this->assertSame(400, $this->answer['code']);
        $this->assertSame(self::GENERIC_TEXT, $this->answer['data']['error_text']);
    }

    /**
     * @param WorkflowProvider $workflowProvider
     * @return UpdateCart
     */
    private function buildWith(WorkflowProvider $workflowProvider): UpdateCart
    {
        $request = $this->createMock(Http::class);
        $request->method('getParam')->willReturn('unknown');
        $request->method('getContent')->willReturn('{}');

        return new UpdateCart(
            $this->logger,
            $this->kcoInitializer,
            $this->result,
            $this->apiLogger,
            $this->createMock(Container::class),
            $workflowProvider,
            $this->mutationGuard,
            $this->requestParser,
            $this->cartItemUpdater,
            $request,
            $this->quoteResource,
            $this->recurringResolver,
            $this->validatedMarker
        );
    }
}
