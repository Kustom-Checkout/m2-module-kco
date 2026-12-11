<?php
/**
 * Copyright © Kustom AB
 *
 * For the full copyright and license information, please view the NOTICE
 * and LICENSE files that were distributed with this source code.
 */
declare(strict_types=1);

namespace Klarna\Kco\Test\Integration\Model\Checkout;

use Klarna\Kco\Api\QuoteRepositoryInterface;
use Klarna\Kco\Model\Checkout\ValidatedMarker;
use Klarna\Kco\Exception\CheckoutLockedException;
use Klarna\Kco\Model\Api\Rest\Service\Checkout;
use Klarna\Kco\Model\Checkout\MutationGuard;
use Klarna\Kco\Model\Order\Order as CheckoutOrder;
use Klarna\Kco\Model\Quote as KustomQuote;
use Klarna\Logger\Api\LoggerInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * KUSTOM-128: the guard which protects the quote between validate and order creation (page changes only)
 *
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/quote_setup1_single_simple_product.php
 */
#[AllowMockObjectsWithoutExpectations]
class MutationGuardTest extends TestCase
{
    private const CHECKOUT_ID = '123456-1234-1234-1234-1234567890';

    /**
     * @var Checkout|MockObject
     */
    private $checkoutApi;

    /**
     * @var CheckoutOrder|MockObject
     */
    private $checkoutOrder;

    /**
     * @var QuoteRepositoryInterface
     */
    private $quoteRepository;

    protected function setUp(): void
    {
        $this->checkoutApi = $this->createMock(Checkout::class);
        $this->checkoutOrder = $this->createMock(CheckoutOrder::class);
        $this->checkoutOrder->method('isMagentoOrderExists')->willReturn(false);
        $this->quoteRepository = Bootstrap::getObjectManager()->get(QuoteRepositoryInterface::class);
    }

    public function testFrontendAllowedWithoutMarkerAndWithoutApiCall(): void
    {
        $this->checkoutApi->expects($this->never())->method('getOrder');

        $this->createGuard()->guardFrontend(self::CHECKOUT_ID);
        $this->assertNull($this->quoteRepository->getByCheckoutId(self::CHECKOUT_ID)->getValidatedAt());
    }

    public function testFrontendRefusedInsideWindowWithoutApiCall(): void
    {
        $this->setMarker(gmdate('Y-m-d H:i:s', time() - 10));
        $this->checkoutApi->expects($this->never())->method('getOrder');

        $this->expectException(CheckoutLockedException::class);
        $this->expectExceptionMessage('Your payment is being processed');
        $this->createGuard()->guardFrontend(self::CHECKOUT_ID);
    }

    public function testFrontendAllowedAndMarkerClearedWhenOlderThanWindowAndIncomplete(): void
    {
        $this->setMarker(gmdate('Y-m-d H:i:s', time() - 400));
        $this->checkoutApi->expects($this->once())->method('getOrder')
            ->willReturn(['status' => 'checkout_incomplete']);

        $this->createGuard()->guardFrontend(self::CHECKOUT_ID);
        $this->assertNull($this->quoteRepository->getByCheckoutId(self::CHECKOUT_ID)->getValidatedAt());
    }

    public function testFrontendRefusedWhenOlderThanWindowAndComplete(): void
    {
        $this->setMarker(gmdate('Y-m-d H:i:s', time() - 400));
        $this->checkoutApi->expects($this->once())->method('getOrder')
            ->willReturn(['status' => 'checkout_complete']);

        $this->expectException(CheckoutLockedException::class);
        $this->createGuard()->guardFrontend(self::CHECKOUT_ID);
    }

    public function testFrontendRefusedWhenStatusCheckFails(): void
    {
        $this->setMarker(gmdate('Y-m-d H:i:s', time() - 400));
        $this->checkoutApi->method('getOrder')->willThrowException(new \Exception('timeout'));

        $this->expectException(CheckoutLockedException::class);
        $this->createGuard()->guardFrontend(self::CHECKOUT_ID);
    }

    public function testRefusedWithoutApiCallWhenOrderExists(): void
    {
        $order = $this->createMock(CheckoutOrder::class);
        $order->method('isMagentoOrderExists')->willReturn(true);
        $this->checkoutApi->expects($this->never())->method('getOrder');

        $this->expectException(CheckoutLockedException::class);
        $this->expectExceptionMessage('Your payment is being processed');
        $this->createGuard($order)->guardFrontend(self::CHECKOUT_ID);
    }

    public function testRefusedWhenStatusIsUnexpected(): void
    {
        $this->setMarker(gmdate('Y-m-d H:i:s', time() - 400));
        $this->checkoutApi->method('getOrder')->willReturn(['status' => 'something_else']);

        $this->expectException(CheckoutLockedException::class);
        $this->createGuard()->guardFrontend(self::CHECKOUT_ID);
    }

    public function testUnexpectedErrorInsideTheGuardFailsOpen(): void
    {
        $this->setMarker(gmdate('Y-m-d H:i:s', time() - 10));
        $order = $this->createMock(CheckoutOrder::class);
        $order->method('isMagentoOrderExists')->willThrowException(new \RuntimeException('db down'));

        $this->createGuard($order)->guardFrontend(self::CHECKOUT_ID);

        $this->addToAssertionCount(1);
    }

    public function testUnreadableMarkerTimestampFailsOpen(): void
    {
        $quote = $this->createMock(KustomQuote::class);
        $quote->method('getValidatedAt')->willReturn('not-a-date');
        $repository = $this->createMock(QuoteRepositoryInterface::class);
        $repository->method('getByCheckoutId')->willReturn($quote);
        $this->checkoutApi->expects($this->never())->method('getOrder');

        Bootstrap::getObjectManager()->create(MutationGuard::class, [
            'quoteRepository' => $repository,
            'checkoutOrder' => $this->checkoutOrder,
            'checkoutApi' => $this->checkoutApi,
        ])->guardFrontend(self::CHECKOUT_ID);

        $this->addToAssertionCount(1);
    }

    public function testClearMarkerFailureFailsOpen(): void
    {
        $this->setMarker(gmdate('Y-m-d H:i:s', time() - 400));
        $this->checkoutApi->method('getOrder')->willReturn(['status' => 'checkout_incomplete']);
        $marker = $this->createMock(ValidatedMarker::class);
        $marker->method('update')->willThrowException(new \RuntimeException('db down'));

        Bootstrap::getObjectManager()->create(MutationGuard::class, [
            'checkoutOrder' => $this->checkoutOrder,
            'checkoutApi' => $this->checkoutApi,
            'validatedMarker' => $marker,
        ])->guardFrontend(self::CHECKOUT_ID);

        $this->addToAssertionCount(1);
    }

    public function testRefusalIsLoggedAtInfoAndNoMarkerAtDebug(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('debug')
            ->with('Mutation guard: allowed, not validated: ' . self::CHECKOUT_ID);
        $logger->expects($this->once())->method('info')
            ->with($this->stringStartsWith('Mutation guard: refused, validated '));
        $guard = Bootstrap::getObjectManager()->create(MutationGuard::class, [
            'checkoutOrder' => $this->checkoutOrder,
            'checkoutApi' => $this->checkoutApi,
            'logger' => $logger,
        ]);

        $guard->guardFrontend(self::CHECKOUT_ID);
        $this->setMarker(gmdate('Y-m-d H:i:s', time() - 10));
        $this->expectException(CheckoutLockedException::class);
        $guard->guardFrontend(self::CHECKOUT_ID);
    }

    /**
     * Callback guard (KUSTOM-114): no marker, the quote is allowed and Kustom is never asked
     *
     * @param bool $guest
     *
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testCallbackAllowedWithoutMarkerAndWithoutApiCall(bool $guest): void
    {
        $this->prepareCustomerType($guest);
        $this->checkoutApi->expects($this->never())->method('getOrder');

        $this->createGuard()->guardCallback(self::CHECKOUT_ID);

        $this->assertNull($this->quoteRepository->getByCheckoutId(self::CHECKOUT_ID)->getValidatedAt());
    }

    /**
     * A validate younger than the window refuses the cart change
     *
     * @param bool $guest
     *
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testCallbackRefusedInsideWindowWithoutApiCall(bool $guest): void
    {
        $this->prepareCustomerType($guest);
        $this->setMarker(gmdate('Y-m-d H:i:s', time() - 10));
        $this->checkoutApi->expects($this->never())->method('getOrder');

        $this->expectException(CheckoutLockedException::class);
        $this->createGuard()->guardCallback(self::CHECKOUT_ID);
    }

    /**
     * A marker older than the window: the status is read, incomplete allows the change and the marker stays
     *
     * @param bool $guest
     *
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testCallbackAllowedWhenMarkerIsOlderThanWindowAndCheckoutIncomplete(bool $guest): void
    {
        $this->prepareCustomerType($guest);
        $validatedAt = gmdate('Y-m-d H:i:s', time() - 400);
        $this->setMarker($validatedAt);
        $this->checkoutApi->expects($this->once())->method('getOrder')
            ->willReturn(['status' => 'checkout_incomplete']);

        $this->createGuard()->guardCallback(self::CHECKOUT_ID);

        $this->assertSame($validatedAt, $this->quoteRepository->getByCheckoutId(self::CHECKOUT_ID)->getValidatedAt());
    }

    /**
     * A marker older than the window and a completed checkout refuses the cart change
     *
     * @param bool $guest
     * @param string $status
     *
     * @dataProvider completedStatusProvider
     */
    #[DataProvider('completedStatusProvider')]
    public function testCallbackRefusedWhenMarkerIsOlderThanWindowAndCheckoutIsNotIncomplete(
        bool $guest,
        string $status
    ): void {
        $this->prepareCustomerType($guest);
        $this->setMarker(gmdate('Y-m-d H:i:s', time() - 400));
        $this->checkoutApi->expects($this->once())->method('getOrder')->willReturn(['status' => $status]);

        $this->expectException(CheckoutLockedException::class);
        $this->createGuard()->guardCallback(self::CHECKOUT_ID);
    }

    /**
     * A marker older than the window and a failing status call refuses the cart change (fail safe)
     *
     * @param bool $guest
     *
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testCallbackRefusedWhenMarkerIsOlderThanWindowAndStatusCallFails(bool $guest): void
    {
        $this->prepareCustomerType($guest);
        $this->setMarker(gmdate('Y-m-d H:i:s', time() - 400));
        $this->checkoutApi->method('getOrder')->willThrowException(new \Exception('timeout'));

        $this->expectException(CheckoutLockedException::class);
        $this->createGuard()->guardCallback(self::CHECKOUT_ID);
    }

    /**
     * An existing Magento order refuses the cart change, with or without a marker
     *
     * @param bool $guest
     *
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testCallbackRefusedWhenOrderExistsWithoutApiCall(bool $guest): void
    {
        $this->prepareCustomerType($guest);
        $order = $this->createMock(CheckoutOrder::class);
        $order->method('isMagentoOrderExists')->willReturn(true);
        $this->checkoutApi->expects($this->never())->method('getOrder');

        $this->expectException(CheckoutLockedException::class);
        $this->createGuard($order)->guardCallback(self::CHECKOUT_ID);
    }

    /**
     * A problem inside the callback guard refuses the callback (fail-closed) and is logged as an error
     *
     * @param bool $guest
     *
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testCallbackUnexpectedErrorFailsClosedAndIsLogged(bool $guest): void
    {
        $this->prepareCustomerType($guest);
        $this->setMarker(gmdate('Y-m-d H:i:s', time() - 10));
        $order = $this->createMock(CheckoutOrder::class);
        $order->method('isMagentoOrderExists')->willThrowException(new \RuntimeException('db down'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')
            ->with($this->stringStartsWith('Mutation guard: callback check failed, request refused'));
        $this->checkoutApi->expects($this->never())->method('getOrder');

        $this->expectException(CheckoutLockedException::class);
        Bootstrap::getObjectManager()->create(MutationGuard::class, [
            'checkoutOrder' => $order,
            'checkoutApi' => $this->checkoutApi,
            'logger' => $logger,
        ])->guardCallback(self::CHECKOUT_ID);
    }

    /**
     * A checkout id without a Kustom quote row is refused by the callback guard
     *
     * @param bool $guest
     *
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testCallbackRefusedWhenThereIsNoKustomQuoteRow(bool $guest): void
    {
        $this->prepareCustomerType($guest);
        $this->checkoutApi->expects($this->never())->method('getOrder');

        $this->expectException(CheckoutLockedException::class);
        $this->createGuard()->guardCallback('unknown-checkout-id');
    }

    /**
     * The old row of a recreated checkout is inactive: the callback is refused while the new active row has no marker.
     * The frontend guard is not touched by this check.
     *
     * @param bool $guest
     *
     * @dataProvider customerTypeProvider
     */
    #[DataProvider('customerTypeProvider')]
    public function testCallbackRefusedForAnInactiveRowWhileTheNewRowIsActiveAndUnmarked(bool $guest): void
    {
        // The rows are changed before the repository (which caches by checkout id) loads them
        $connection = Bootstrap::getObjectManager()->get(ResourceConnection::class)->getConnection();
        $table = $connection->getTableName('klarna_kco_quote');
        $quoteId = (int) $connection->fetchOne(
            $connection->select()->from($table, ['quote_id'])->where('klarna_checkout_id = ?', self::CHECKOUT_ID)
        );
        $connection->update($table, ['is_active' => 0], ['klarna_checkout_id = ?' => self::CHECKOUT_ID]);
        $connection->insert($table, [
            'klarna_checkout_id' => 'new-checkout-id',
            'quote_id' => $quoteId,
            'is_active' => 1
        ]);
        $this->prepareCustomerType($guest);
        $this->checkoutApi->expects($this->never())->method('getOrder');

        $this->createGuard()->guardCallback('new-checkout-id');
        $this->createGuard()->guardFrontend(self::CHECKOUT_ID);
        $this->expectException(CheckoutLockedException::class);
        $this->createGuard()->guardCallback(self::CHECKOUT_ID);
    }

    /**
     * @return array
     */
    public static function completedStatusProvider(): array
    {
        $result = [];
        foreach (['checkout_complete', 'created', '', 'something_else'] as $status) {
            $result['guest: ' . ($status ?: 'no status')] = [true, $status];
            $result['logged-in: ' . ($status ?: 'no status')] = [false, $status];
        }

        return $result;
    }

    /**
     * @return array
     */
    public static function customerTypeProvider(): array
    {
        return [
            'guest' => [true],
            'logged-in customer' => [false],
        ];
    }

    /**
     * The fixture quote belongs to a customer: for the guest variant it is turned into a guest quote
     *
     * @param bool $guest
     * @return void
     */
    private function prepareCustomerType(bool $guest): void
    {
        $cartRepository = Bootstrap::getObjectManager()->get(CartRepositoryInterface::class);
        $kustomQuote = $this->quoteRepository->getByCheckoutId(self::CHECKOUT_ID);
        $quote = $cartRepository->get($kustomQuote->getQuoteId());

        if ($guest) {
            $quote->setCustomerId(null)->setCustomerIsGuest(true)->setCustomerGroupId(0);
            $cartRepository->save($quote);
        }
        $this->assertSame($guest, !$quote->getCustomerId());
    }

    private function createGuard(?CheckoutOrder $order = null): MutationGuard
    {
        return Bootstrap::getObjectManager()->create(MutationGuard::class, [
            'checkoutOrder' => $order ?: $this->checkoutOrder,
            'checkoutApi' => $this->checkoutApi,
        ]);
    }

    private function setMarker(string $validatedAt): void
    {
        Bootstrap::getObjectManager()->get(ValidatedMarker::class)->update(self::CHECKOUT_ID, $validatedAt);
    }
}
