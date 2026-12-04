<?php
declare(strict_types=1);

namespace Adashe\Domain\Payment;

use RuntimeException;

/** The provider could not be reached or refused the request. The message is safe to log (no secrets). */
final class PaymentProviderException extends RuntimeException
{
}
