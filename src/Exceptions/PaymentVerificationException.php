<?php

declare(strict_types=1);

namespace Nos\Yookassa\Exceptions;

use RuntimeException;
use Throwable;

final class PaymentVerificationException extends RuntimeException
{
    public function __construct(
        public readonly bool $temporary,
        string $message = '',
        ?Throwable $previous = null
    ) {
        parent::__construct($message, 0, $previous);
    }
}
