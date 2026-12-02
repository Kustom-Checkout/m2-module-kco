<?php
/**
 * Copyright © Kustom AB
 *
 * For the full copyright and license information, please view the NOTICE
 * and LICENSE files that were distributed with this source code.
 */
declare(strict_types=1);

namespace Klarna\Kco\Model\Order\Recovery;

use Magento\Framework\DataObject;

/**
 * Result of SourceResolver::resolve(): where the Kustom order can be read from, or why it cannot
 *
 * @internal
 */
class ResolvedSource
{
    public const KIND_CHECKOUT = 'checkout';
    public const KIND_ORDER_MANAGEMENT = 'order_management';
    public const KIND_REFUSED = 'refused';
    public const KIND_NOT_FOUND = 'not_found';
    public const KIND_ERROR = 'error';

    /**
     * The API that failed, for the kind "error"
     */
    public const FAILED_CHECKOUT = 'checkout';
    public const FAILED_ORDER_MANAGEMENT = 'order_management';

    /**
     * @var string
     */
    private string $kind;
    /**
     * @var DataObject|null
     */
    private ?DataObject $order;
    /**
     * @var string|null
     */
    private ?string $omStatus;
    /**
     * @var string|null
     */
    private ?string $expiresAt;
    /**
     * @var string|null
     */
    private ?string $statusCode;
    /**
     * @var string|null
     */
    private ?string $message;
    /**
     * @var string|null
     */
    private ?string $failedSource;
    /**
     * @var string|null
     */
    private ?string $checkoutStatus;

    /**
     * @param string          $kind
     * @param DataObject|null $order
     * @param string|null     $omStatus
     * @param string|null     $expiresAt
     * @param string|null     $statusCode
     * @param string|null     $message
     * @param string|null     $failedSource
     * @param string|null     $checkoutStatus
     */
    public function __construct(
        string $kind,
        ?DataObject $order = null,
        ?string $omStatus = null,
        ?string $expiresAt = null,
        ?string $statusCode = null,
        ?string $message = null,
        ?string $failedSource = null,
        ?string $checkoutStatus = null
    ) {
        $this->kind = $kind;
        $this->order = $order;
        $this->omStatus = $omStatus;
        $this->expiresAt = $expiresAt;
        $this->statusCode = $statusCode;
        $this->message = $message;
        $this->failedSource = $failedSource;
        $this->checkoutStatus = $checkoutStatus;
    }

    /**
     * One of the KIND_* constants
     *
     * @return string
     */
    public function getKind(): string
    {
        return $this->kind;
    }

    /**
     * Checkout-shaped order, only for the kind "order_management"
     *
     * @return DataObject|null
     */
    public function getOrder(): ?DataObject
    {
        return $this->order;
    }

    /**
     * Order Management status, when Order Management returned the order
     *
     * @return string|null
     */
    public function getOmStatus(): ?string
    {
        return $this->omStatus;
    }

    /**
     * Raw expires_at of the Order Management order (information only)
     *
     * @return string|null
     */
    public function getExpiresAt(): ?string
    {
        return $this->expiresAt;
    }

    /**
     * HTTP status code (or exception code) of a failed read
     *
     * @return string|null
     */
    public function getStatusCode(): ?string
    {
        return $this->statusCode;
    }

    /**
     * Message for the kinds "refused", "not_found" and "error"
     *
     * @return string|null
     */
    public function getMessage(): ?string
    {
        return $this->message;
    }

    /**
     * FAILED_* constant, only for the kind "error"
     *
     * @return string|null
     */
    public function getFailedSource(): ?string
    {
        return $this->failedSource;
    }

    /**
     * Status of the Checkout API order, only for the kind "checkout"
     *
     * @return string|null
     */
    public function getCheckoutStatus(): ?string
    {
        return $this->checkoutStatus;
    }
}
