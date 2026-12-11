<?php
/**
 * Copyright © Kustom AB
 *
 * For the full copyright and license information, please view the NOTICE
 * and LICENSE files that were distributed with this source code.
 */
declare(strict_types=1);

namespace Klarna\Kco\Model\Cart\UpdateCart;

use Klarna\Base\Exception;

/**
 * Thrown when a cart update callback is refused for a business reason (answered with HTTP 400)
 *
 * @internal
 */
class UpdateRefusedException extends Exception
{
}
