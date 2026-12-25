<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown when a user's Gmail OAuth token is expired or revoked
 * and cannot be refreshed automatically.
 */
class GmailReconnectException extends RuntimeException
{
    public function __construct(string $message = 'Your Gmail connection expired. Please click "Reconnect Gmail".')
    {
        parent::__construct($message);
    }
}
