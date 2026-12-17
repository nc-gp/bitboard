<?php

declare(strict_types=1);

namespace App\Classes\Database;

use App\Classes\DatabaseException;

/**
 * Common database driver contract for the Database facade.
 *
 * Every driver must throw App\Classes\DatabaseException for connection,
 * selection, prepare, and execution failures.
 */
interface DriverInterface
{
    /**
     * Driver identifier: "mysql" or "sqlite".
     */
    public function Name(): string;

    public function SelectDatabase(string $dbname): void;

    /**
     * Execute one prepared statement and return its result.
     *
     * @param array<int, mixed> $params Flattened positional parameters.
     * @throws DatabaseException
     */
    public function Query(string $query, array $params = []): ResultInterface;

    public function BeginTransaction(): bool;

    public function Commit(): bool;

    public function RollBack(): bool;

    public function Close(): bool;

    public function LastInsertID(): int|string;

    /**
     * Check whether a table exists in the selected database.
     */
    public function TableExists(string $table): bool;

    /**
     * Check whether a column exists on a table.
     */
    public function ColumnExists(string $table, string $column): bool;

    /**
     * Check whether an index exists on a table.
     */
    public function IndexExists(string $table, string $index): bool;

    /**
     * Check whether a named constraint exists on a table.
     */
    public function ConstraintExists(string $table, string $constraint): bool;
}
