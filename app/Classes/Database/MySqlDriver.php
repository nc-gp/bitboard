<?php

declare(strict_types=1);

namespace App\Classes\Database;

use App\Classes\DatabaseException;
use mysqli;
use mysqli_sql_exception;
use mysqli_stmt;
use Throwable;

/**
 * MySQL/MariaDB driver using MySQLi.
 */
final class MySqlDriver implements DriverInterface
{
    private mysqli $connection;

    public function __construct(string $dbhost = 'localhost', string $dbuser = 'root', string $dbpass = '', string $charset = 'utf8')
    {
        // Make mysqli failures explicit on every supported PHP version instead
        // of relying on the PHP 8.1+ default.
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

        try
        {
            $this->connection = new mysqli($dbhost, $dbuser, $dbpass);
        }
        catch (mysqli_sql_exception $e)
        {
            throw new DatabaseException(
                'Failed to connect to the database: ' . $e->getMessage(),
                (int) $e->getCode(),
                $e
            );
        }

        // The application does not use explicit transactions. Keep autocommit on so
        // short-lived requests never leave row locks behind for the next request.
        try
        {
            $autocommit = $this->connection->autocommit(true);
        }
        catch (mysqli_sql_exception $e)
        {
            throw new DatabaseException(
                'Failed to enable autocommit: ' . $e->getMessage(),
                (int) $e->getCode(),
                $e
            );
        }

        if (!$autocommit)
            throw new DatabaseException('Failed to enable autocommit: ' . $this->connection->error);

        try
        {
            $charsetSet = $this->connection->set_charset($charset);
        }
        catch (mysqli_sql_exception $e)
        {
            throw new DatabaseException(
                'Failed to set database charset: ' . $e->getMessage(),
                (int) $e->getCode(),
                $e
            );
        }

        if (!$charsetSet)
            throw new DatabaseException('Failed to set database charset: ' . $this->connection->error);

        // All application timestamps are stored in UTC regardless of the MySQL
        // server's system timezone.
        try
        {
            $timezoneSet = $this->connection->query("SET time_zone = '+00:00'");
        }
        catch (mysqli_sql_exception $e)
        {
            throw new DatabaseException(
                'Failed to set database timezone to UTC: ' . $e->getMessage(),
                (int) $e->getCode(),
                $e
            );
        }

        if (!$timezoneSet)
            throw new DatabaseException('Failed to set database timezone to UTC: ' . $this->connection->error);
    }

    public function Name(): string
    {
        return 'mysql';
    }

    public function SelectDatabase(string $dbname): void
    {
        try
        {
            $selected = $this->connection->select_db($dbname);
        }
        catch (mysqli_sql_exception $e)
        {
            throw new DatabaseException(
                'Unable to select database "' . $dbname . '": ' . $e->getMessage(),
                (int) $e->getCode(),
                $e
            );
        }

        if (!$selected)
            throw new DatabaseException('Unable to select database "' . $dbname . '": ' . $this->connection->error);
    }

    public function Query(string $query, array $params = []): ResultInterface
    {
        try
        {
            $statement = $this->connection->prepare($query);
        }
        catch (mysqli_sql_exception $e)
        {
            throw new DatabaseException(
                'Unable to prepare MySQL statement: ' . $e->getMessage(),
                (int) $e->getCode(),
                $e
            );
        }

        if (!$statement)
            throw new DatabaseException('Unable to prepare MySQL statement: ' . $this->connection->error);

        try
        {
            if (count($params) > 0)
            {
                $types = '';
                $args_ref = [];

                foreach ($params as $k => $arg)
                {
                    $types .= $this->TypeFor($arg);
                    $args_ref[] = &$params[$k];
                }

                array_unshift($args_ref, $types);
                call_user_func_array([$statement, 'bind_param'], $args_ref);
            }

            $statement->execute();
        }
        catch (mysqli_sql_exception $e)
        {
            try
            {
                $statement->close();
            }
            catch (Throwable $ignored)
            {
            }

            throw new DatabaseException(
                'Unable to process MySQL query: ' . $e->getMessage(),
                (int) $e->getCode(),
                $e
            );
        }

        return new MySqlResult($statement);
    }

    public function BeginTransaction(): bool
    {
        try
        {
            return $this->connection->begin_transaction();
        }
        catch (mysqli_sql_exception)
        {
            return false;
        }
    }

    public function Commit(): bool
    {
        try
        {
            return $this->connection->commit();
        }
        catch (mysqli_sql_exception)
        {
            return false;
        }
    }

    public function RollBack(): bool
    {
        try
        {
            return $this->connection->rollback();
        }
        catch (mysqli_sql_exception)
        {
            return false;
        }
    }

    public function Close(): bool
    {
        try
        {
            return $this->connection->close();
        }
        catch (Throwable)
        {
            return false;
        }
    }

    public function LastInsertID(): int|string
    {
        return $this->connection->insert_id;
    }

    public function TableExists(string $table): bool
    {
        return $this->MetadataExists(
            'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1',
            [$table]
        );
    }

    public function ColumnExists(string $table, string $column): bool
    {
        return $this->MetadataExists(
            'SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1',
            [$table, $column]
        );
    }

    public function IndexExists(string $table, string $index): bool
    {
        return $this->MetadataExists(
            'SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1',
            [$table, $index]
        );
    }

    public function ConstraintExists(string $table, string $constraint): bool
    {
        return $this->MetadataExists(
            'SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ? LIMIT 1',
            [$table, $constraint]
        );
    }

    private function MetadataExists(string $sql, array $params): bool
    {
        $statement = null;

        try
        {
            $statement = $this->connection->prepare($sql);

            if (!$statement)
                throw new DatabaseException('Unable to inspect MySQL metadata: ' . $this->connection->error);

            if (count($params) > 0)
            {
                $types = '';
                $args_ref = [];

                foreach ($params as $k => $arg)
                {
                    $types .= $this->TypeFor($arg);
                    $args_ref[] = &$params[$k];
                }

                array_unshift($args_ref, $types);
                call_user_func_array([$statement, 'bind_param'], $args_ref);
            }

            $statement->execute();
            $statement->store_result();

            return $statement->num_rows > 0;
        }
        catch (mysqli_sql_exception $e)
        {
            throw new DatabaseException(
                'Unable to inspect MySQL metadata: ' . $e->getMessage(),
                (int) $e->getCode(),
                $e
            );
        }
        finally
        {
            if ($statement instanceof mysqli_stmt)
            {
                try
                {
                    $statement->close();
                }
                catch (Throwable $ignored)
                {
                }
            }
        }
    }

    private function TypeFor(mixed $value): string
    {
        if (is_string($value))
            return 's';

        if (is_float($value))
            return 'd';

        if (is_int($value))
            return 'i';

        return 'b';
    }
}
