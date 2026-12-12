<?php

namespace Plugin\IpExits\Services;

use RuntimeException;
use Throwable;

class WanzihkRequestException extends RuntimeException
{
    public const INSUFFICIENT_CREDIT = 2001;

    public function __construct(
        string $message,
        public readonly ?int $vendorCode = null,
        public readonly ?int $httpStatus = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, previous: $previous);
    }
}
