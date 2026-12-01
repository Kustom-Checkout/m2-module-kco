<?php

/**
 * Copyright © Kustom AB
 *
 * For the full copyright and license information, please view the NOTICE
 * and LICENSE files that were distributed with this source code.
 */

declare(strict_types=1);

namespace Klarna\Kco\Model\Order;

use Magento\Framework\Exception\LocalizedException;

/**
 * Outcome of the push logic, free of any HTTP concern
 */
class PushResult
{
    /**
     * The Magento order was created by this run and its state was updated
     */
    public const OUTCOME_CREATED = 'created';

    /**
     * No order was created by this run: a concurrent request or an earlier run created it. State was updated
     */
    public const OUTCOME_ALREADY_EXISTED = 'already_existed';

    /**
     * The Magento order existed before this run and only its state was updated (acknowledge, cancel, capture)
     */
    public const OUTCOME_UPDATED = 'updated';

    /**
     * Another request holds the creation lock or the cart is locked: retry later
     */
    public const OUTCOME_BUSY = 'busy';

    /**
     * The order creation failed
     */
    public const OUTCOME_CREATE_FAILED = 'create_failed';

    /**
     * The order exists but updating its state (acknowledge, cancel, capture) failed
     */
    public const OUTCOME_UPDATE_FAILED = 'update_failed';

    /**
     * @var string
     */
    private string $outcome;

    /**
     * @var string|null
     */
    private ?string $incrementId;

    /**
     * @var \Exception|null
     */
    private ?\Exception $exception;

    /**
     * @param string $outcome One of the OUTCOME_* constants
     * @param string|null $incrementId Increment id of the Magento order, when known
     * @param \Exception|null $exception The exception that caused a busy or failed outcome
     */
    public function __construct(string $outcome, ?string $incrementId = null, ?\Exception $exception = null)
    {
        $this->outcome = $outcome;
        $this->incrementId = $incrementId;
        $this->exception = $exception;
    }

    /**
     * Getting back the outcome
     *
     * @return string
     */
    public function getOutcome(): string
    {
        return $this->outcome;
    }

    /**
     * Getting back the increment id of the Magento order, null when there is none (yet)
     *
     * @return string|null
     */
    public function getIncrementId(): ?string
    {
        return $this->incrementId;
    }

    /**
     * Getting back the exception behind a busy or failed outcome
     *
     * @return \Exception|null
     */
    public function getException(): ?\Exception
    {
        return $this->exception;
    }

    /**
     * Returns true when the push can be acknowledged: the order exists and its state was updated
     *
     * @return bool
     */
    public function isSuccessful(): bool
    {
        return in_array(
            $this->outcome,
            [self::OUTCOME_CREATED, self::OUTCOME_ALREADY_EXISTED, self::OUTCOME_UPDATED],
            true
        );
    }
}
