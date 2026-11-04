<?php

declare(strict_types=1);

namespace App\Classes;

/**
 * Thrown when a route points to a page entity that does not exist.
 */
class PageNotFoundException extends HttpException
{
    public function __construct(string $message = 'Not found')
    {
        parent::__construct(404, $message);
    }
}

?>
