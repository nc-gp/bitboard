<?php

declare(strict_types=1);

namespace App\Classes\Database;

use App\Classes\DatabaseException;

/**
 * Common query result contract for every database driver.
 */
interface ResultInterface
{
    /**
     * Fetch all rows. Preserves the existing callback/break behavior.
     *
     * @return array<int, array<string, mixed>>
     */
    public function FetchAll(?callable $callback = null): array;

    /**
     * Fetch one row using the existing facade semantics.
     *
     * @return array<string, mixed>
     */
    public function FetchArray(): array;

    public function NumRows(): int;

    public function AffectedRows(): int;

    public function Close(): void;
}
