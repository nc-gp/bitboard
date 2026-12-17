<?php

declare(strict_types=1);

namespace App\Classes\Database;

use App\Classes\DatabaseException;
use PDO;
use PDOException;
use PDOStatement;
use Throwable;

/**
 * SQLite PDO result implementing the shared result contract.
 *
 * Rows are buffered when the result is created so NumRows() is accurate and
 * no read cursor remains open on the SQLite connection between queries.
 */
final class SqliteResult implements ResultInterface
{
    /** @var array<int, array<string, mixed>> */
    private array $rows = [];
    private int $affectedRows = 0;
    private bool $closed = false;

    /**
     * @throws DatabaseException When reading the executed statement fails.
     */
    public function __construct(PDOStatement $statement)
    {
        try
        {
            $columnCount = $statement->columnCount();
            $this->affectedRows = $columnCount > 0 ? -1 : $statement->rowCount();

            if ($columnCount > 0)
            {
                while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false)
                {
                    if (is_array($row))
                        $this->rows[] = $row;
                }
            }

            $statement->closeCursor();
        }
        catch (PDOException $e)
        {
            try
            {
                $statement->closeCursor();
            }
            catch (Throwable $ignored)
            {
            }

            $code = 0;

            if (isset($e->errorInfo[1]) && is_numeric($e->errorInfo[1]))
                $code = (int) $e->errorInfo[1];
            elseif (is_numeric($e->getCode()))
                $code = (int) $e->getCode();

            throw new DatabaseException('Unable to read SQLite result: ' . $e->getMessage(), $code, $e);
        }
    }

    public function FetchAll(?callable $callback = null): array
    {
        $this->RequireResult();
        $result = [];

        try
        {
            foreach ($this->rows as $current)
            {
                if ($callback !== null && is_callable($callback))
                {
                    $value = call_user_func($callback, $current);

                    if ($value == 'break')
                        break;
                }
                else
                {
                    $result[] = $current;
                }
            }
        }
        finally
        {
            $this->Close();
        }

        return $result;
    }

    public function FetchArray(): array
    {
        $this->RequireResult();
        $result = $this->rows === [] ? [] : $this->rows[count($this->rows) - 1];
        $this->Close();

        return $result;
    }

    public function NumRows(): int
    {
        $this->RequireResult();

        return count($this->rows);
    }

    public function AffectedRows(): int
    {
        $this->RequireResult();

        return $this->affectedRows;
    }

    public function Close(): void
    {
        if ($this->closed)
            return;

        $this->closed = true;
        $this->rows = [];
    }

    private function RequireResult(): void
    {
        if ($this->closed)
            throw new DatabaseException('No active query result. Run Query() before fetching rows.');
    }
}
