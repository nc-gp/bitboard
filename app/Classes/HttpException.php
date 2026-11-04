<?php

declare(strict_types=1);

namespace App\Classes;

use RuntimeException;

/**
 * Base class for page-level HTTP errors that map to themed error pages.
 */
class HttpException extends RuntimeException
{
    public function __construct(private int $statusCode, string $message = '')
    {
        parent::__construct($message);
    }

    public function StatusCode(): int
    {
        return $this->statusCode;
    }
}

?>
