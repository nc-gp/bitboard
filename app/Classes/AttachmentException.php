<?php

declare(strict_types=1);

namespace App\Classes;

use RuntimeException;

/**
 * Raised when an uploaded attachment fails validation or storage.
 */
class AttachmentException extends RuntimeException
{
}
