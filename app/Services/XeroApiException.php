<?php

namespace App\Services;

use RuntimeException;

/**
 * Something went wrong talking to Xero. `kind` says what to do about it:
 *  - temporary: try again later (timeout, rate limit, Xero down)
 *  - permanent: Xero refused this request; a person has to fix the cause
 *  - auth: the connection has lost access; the merchant has to reconnect
 */
class XeroApiException extends RuntimeException
{
    public const TEMPORARY = 'temporary';
    public const PERMANENT = 'permanent';
    public const AUTH = 'auth';

    public function __construct(
        string $message,
        public readonly string $kind = self::TEMPORARY,
        public readonly ?int $status = null,
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message);
    }
}
