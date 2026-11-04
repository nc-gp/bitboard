<?php

declare(strict_types=1);

namespace App\Classes;

use RuntimeException;

/**
 * Project-level exception for database connection and query failures.
 */
class DatabaseException extends RuntimeException
{
}
