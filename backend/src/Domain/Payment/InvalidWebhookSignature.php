<?php
declare(strict_types=1);

namespace Adashe\Domain\Payment;

use RuntimeException;

/** The webhook did not carry a valid provider signature (Payments PRD §10). Nothing is processed. */
final class InvalidWebhookSignature extends RuntimeException
{
}
