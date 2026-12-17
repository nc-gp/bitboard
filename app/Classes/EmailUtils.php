<?php

declare(strict_types=1);

namespace App\Classes;

/**
 * The EmailUtils class provides static methods for working with email addresses.
 */
class EmailUtils
{
    /**
     * Validate an email address.
     *
     * @param string $email The email address to validate.
     * @return bool True if the email address is valid; false otherwise.
     */
    public static function Validate(string $email): bool
    {
        if ($email === '' || strlen($email) > 254 || preg_match('/[\x00-\x20\x7F]/', $email) === 1)
            return false;

        if (preg_match('/^[^@]+@[^@]+\.[a-zA-Z]{2,}$/', $email) !== 1)
            return false;

        // Reject header-breaking characters, display names, and malformed addresses.
        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

}

?>