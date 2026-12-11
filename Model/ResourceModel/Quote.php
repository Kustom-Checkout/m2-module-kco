<?php
/**
 * Copyright © Kustom AB
 *
 * For the full copyright and license information, please view the NOTICE
 * and LICENSE files that were distributed with this source code.
 */
declare(strict_types=1);

namespace Klarna\Kco\Model\ResourceModel;

use Magento\Framework\Model\AbstractModel;
use Magento\Framework\Model\ResourceModel\Db\AbstractDb;

/**
 * @internal
 */
class Quote extends AbstractDb
{
    /**
     * KUSTOM-128: column which is only written by updateValidatedAt(), never by a whole-row save
     */
    public const COLUMN_VALIDATED_AT = 'validated_at';

    /**
     * Single-column UPDATE of validated_at (set or clear)
     *
     * @param int|string $kcoQuoteId
     * @param string|null $value UTC Y-m-d H:i:s, null clears
     * @return void
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    public function updateValidatedAt($kcoQuoteId, ?string $value): void
    {
        $this->getConnection()->update(
            $this->getMainTable(),
            [self::COLUMN_VALIDATED_AT => $value],
            [$this->getIdFieldName() . ' = ?' => $kcoQuoteId]
        );
    }

    /**
     * KUSTOM-114: locking read (SELECT ... FOR UPDATE) of the marker and the active flag of a Kustom quote row
     *
     * Must run inside a transaction to hold the lock until its end. Reads the database, never a cached instance.
     *
     * @param string $checkoutId
     * @return array{validated_at: string|null, is_active: int}|null null if there is no row for the checkout id
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    public function getStateForUpdate(string $checkoutId): ?array
    {
        $connection = $this->getConnection();
        $select = $connection->select()
            ->from($this->getMainTable(), [self::COLUMN_VALIDATED_AT, 'is_active'])
            ->where('klarna_checkout_id = ?', $checkoutId)
            ->forUpdate(true);
        $row = $connection->fetchRow($select);
        if (!is_array($row)) {
            return null;
        }

        return [
            self::COLUMN_VALIDATED_AT => $row[self::COLUMN_VALIDATED_AT] !== null
                ? (string) $row[self::COLUMN_VALIDATED_AT]
                : null,
            'is_active' => (int) $row['is_active']
        ];
    }

    /**
     * Whole-row saves must never write validated_at on updates (inserts keep NULL)
     *
     * @param AbstractModel $object
     * @return array
     */
    protected function prepareDataForUpdate($object)
    {
        $data = parent::prepareDataForUpdate($object);
        unset($data[self::COLUMN_VALIDATED_AT]);
        return $data;
    }

    /**
     * Constructor
     *
     * @codeCoverageIgnore
     */
    protected function _construct()
    {
        $this->_init('klarna_kco_quote', 'kco_quote_id');
    }
}
