<?php

declare(strict_types=1);

namespace App\Classes\Mail;

use RuntimeException;

/**
 * SMTP delivery failure with a reason that can be translated for administrators.
 */
final class SmtpException extends RuntimeException
{
    public const CONNECT = 'connect';
    public const TLS = 'tls';
    public const AUTH = 'auth';
    public const REJECTED = 'rejected';
    public const PROTOCOL = 'protocol';

    private string $reason;

    public function __construct(string $reason, string $details = '')
    {
        $this->reason = $reason;
        parent::__construct($details);
    }

    public function Reason(): string
    {
        return $this->reason;
    }
}
