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
use Klarna\Kco\Model\ResourceModel\Quote as QuoteResource;
use Magento\Framework\App\ResourceConnection;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\TestCase;

/**
 * KUSTOM-114: the locking read of the marker and the active flag (database, never the cached instance)
 *
 * It has no customer or address logic, so the guest / logged-in split does not apply here.
 *
 * @covers \Klarna\Kco\Model\Checkout\ValidatedMarker
 * @covers \Klarna\Kco\Model\ResourceModel\Quote::getStateForUpdate
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/quote_setup1_single_simple_product.php
 */
class ValidatedMarkerTest extends TestCase
{
    private const CHECKOUT_ID = '123456-1234-1234-1234-1234567890';

    /**
     * @var ValidatedMarker|null
     */
    private ?ValidatedMarker $marker = null;

    protected function setUp(): void
    {
        $this->marker = Bootstrap::getObjectManager()->get(ValidatedMarker::class);
    }

    public function testUnknownCheckoutIdReturnsNull(): void
    {
        $this->assertNull($this->marker->readForUpdate('unknown-checkout-id'));
        $this->assertNull($this->marker->readForUpdate(''));
    }

    public function testStateOfAFreshRow(): void
    {
        $this->assertSame(
            [QuoteResource::COLUMN_VALIDATED_AT => null, 'is_active' => 1],
            $this->marker->readForUpdate(self::CHECKOUT_ID)
        );
    }

    public function testAWriteAfterTheRepositoryCachedTheRowIsReturned(): void
    {
        $objectManager = Bootstrap::getObjectManager();
        $repository = $objectManager->get(QuoteRepositoryInterface::class);
        $this->assertNull($repository->getByCheckoutId(self::CHECKOUT_ID)->getValidatedAt());

        $connection = $objectManager->get(ResourceConnection::class)->getConnection();
        $connection->update(
            $connection->getTableName('klarna_kco_quote'),
            [QuoteResource::COLUMN_VALIDATED_AT => '2030-01-02 03:04:05', 'is_active' => 0],
            ['klarna_checkout_id = ?' => self::CHECKOUT_ID]
        );

        $this->assertNull(
            $repository->getByCheckoutId(self::CHECKOUT_ID)->getValidatedAt(),
            'The repository still serves its cached copy'
        );
        $this->assertSame(
            [QuoteResource::COLUMN_VALIDATED_AT => '2030-01-02 03:04:05', 'is_active' => 0],
            $this->marker->readForUpdate(self::CHECKOUT_ID)
        );
    }
}
