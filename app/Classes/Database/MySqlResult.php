<?php

declare(strict_types=1);

namespace App\Classes\Database;

use App\Classes\DatabaseException;
use mysqli_sql_exception;
use mysqli_stmt;
use Throwable;

/**
 * MySQLi prepared-statement result implementing the shared result contract.
 */
final class MySqlResult implements ResultInterface
{
    private ?mysqli_stmt $statement;
    private bool $closed = false;

    public function __construct(mysqli_stmt $statement)
    {
        $this->statement = $statement;
    }

    public function FetchAll(?callable $callback = null): array
    {
        $statement = $this->RequireResult();
        $result = [];

        try
        {
            $params = [];
            $row = [];
            $meta = $statement->result_metadata();

            if ($meta === false)
                throw new DatabaseException('Unable to read MySQL result metadata.');

            while ($field = $meta->fetch_field())
                $params[] = &$row[$field->name];

            call_user_func_array([$statement, 'bind_result'], $params);

            while ($statement->fetch())
            {
                $current = [];

                foreach ($row as $key => $val)
                    $current[$key] = $val;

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
        catch (mysqli_sql_exception $e)
        {
            throw new DatabaseException(
                'Unable to read MySQL result: ' . $e->getMessage(),
                (int) $e->getCode(),
                $e
            );
        }
        finally
        {
            $this->Close();
        }

        return $result;
    }

    public function FetchArray(): array
    {
        $statement = $this->RequireResult();
        $result = [];

        try
        {
            $params = [];
            $row = [];
            $meta = $statement->result_metadata();

            if ($meta === false)
                throw new DatabaseException('Unable to read MySQL result metadata.');

            while ($field = $meta->fetch_field())
                $params[] = &$row[$field->name];

            call_user_func_array([$statement, 'bind_result'], $params);

            while ($statement->fetch())
            {
                foreach ($row as $key => $val)
                    $result[$key] = $val;
            }
        }
        catch (mysqli_sql_exception $e)
        {
            throw new DatabaseException(
                'Unable to read MySQL result: ' . $e->getMessage(),
                (int) $e->getCode(),
                $e
            );
        }
        finally
        {
            $this->Close();
        }

        return $result;
    }

    public function NumRows(): int
    {
        $statement = $this->RequireResult();

        try
        {
            $statement->store_result();

            return $statement->num_rows;
        }
        catch (mysqli_sql_exception $e)
        {
            throw new DatabaseException(
                'Unable to count MySQL result rows: ' . $e->getMessage(),
                (int) $e->getCode(),
                $e
            );
        }
    }

    public function AffectedRows(): int
    {
        $statement = $this->RequireResult();

        return $statement->affected_rows;
    }

    public function Close(): void
    {
        if ($this->closed)
            return;

        $this->closed = true;
        $statement = $this->statement;
        $this->statement = null;

        if ($statement === null)
            return;

        try
        {
            $statement->close();
        }
        catch (Throwable $e)
        {
            throw new DatabaseException(
                'Unable to close MySQL statement: ' . $e->getMessage(),
                (int) $e->getCode(),
                $e
            );
        }
    }

    private function RequireResult(): mysqli_stmt
    {
        if ($this->closed || $this->statement === null)
            throw new DatabaseException('No active query result. Run Query() before fetching rows.');

        return $this->statement;
    }
}
