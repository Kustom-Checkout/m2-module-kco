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
use Klarna\Kco\Controller\Api\UpdateCart;
use Klarna\Kco\Exception\CheckoutLockedException;
use Klarna\Kco\Model\Cart\UpdateCart\CartItemUpdater;
use Klarna\Kco\Model\Cart\UpdateCart\ItemChange;
use Klarna\Kco\Model\Cart\UpdateCart\RequestParser;
use Klarna\Kco\Model\Cart\UpdateCart\UpdateRefusedException;
use Klarna\Kco\Model\Checkout\Kco\Initializer as KcoInitializer;
use Klarna\Kco\Model\Checkout\Kco\Session;
use Klarna\Kco\Model\Checkout\MutationGuard;
use Klarna\Kco\Model\WorkflowProvider;
use Klarna\Logger\Api\LoggerInterface;
use Klarna\Logger\Model\Api\Container;
use Klarna\Logger\Model\Api\Logger;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\Json;
use Magento\Quote\Model\Quote;
use Magento\Store\Api\Data\StoreInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * @coversDefaultClass \Klarna\Kco\Controller\Api\UpdateCart
 */
#[AllowMockObjectsWithoutExpectations]
class UpdateCartTest extends TestCase
{
    private const GENERIC_TEXT = CartItemUpdater::GENERIC_ERROR_TEXT;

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

        $request = $this->createMock(Http::class);
        $request->method('getParam')->willReturn('checkout-id-1');
        $request->method('getContent')->willReturn('{"order_lines":[]}');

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
            $request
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
            $request
        );
    }
}
