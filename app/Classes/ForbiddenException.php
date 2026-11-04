<?php

declare(strict_types=1);

namespace App\Classes;

/**
 * Thrown when the current member may not perform the requested page action.
 */
class ForbiddenException extends HttpException
{
    public function __construct(string $message = 'Forbidden')
    {
        parent::__construct(403, $message);
    }
}

?>
