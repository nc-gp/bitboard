<?php

declare(strict_types=1);

namespace App\Classes;

use App\Classes\Database\DriverInterface;
use App\Classes\Database\MySqlDriver;
use App\Classes\Database\ResultInterface;
use App\Classes\Database\SqliteDriver;
use Throwable;

/**
 * Public database facade used by the application and mods.
 *
 * The facade keeps the existing Query()/Fetch*() API while delegating the
 * actual work to a driver (MySQL or SQLite).
 *
 * Only one statement is active at a time: Query() closes the previous result.
 * Always fetch rows before starting another query.
 */
class Database
{
    private DriverInterface $driver;
    private ?ResultInterface $result = null;
    private bool $query_closed = true;
    public int $query_count = 0;

    /**
     * Create a database facade.
     *
     * The legacy MySQL constructor signature (host, user, pass, charset) is
     * preserved. Passing a DriverInterface creates a facade around that driver.
     *
     * @throws DatabaseException When the connection or driver setup fails.
     */
    public function __construct(DriverInterface|string $driver = 'localhost', string $dbuser = 'root', string $dbpass = '', string $charset = 'utf8')
    {
        if ($driver instanceof DriverInterface)
        {
            $this->driver = $driver;
            return;
        }

        $this->driver = new MySqlDriver($driver, $dbuser, $dbpass, $charset);
    }

    /**
     * Resolve the configured driver name, defaulting to mysql when omitted.
     *
     * @throws DatabaseException When the driver value is not a string.
     */
    public static function ConfiguredDriver(array $config): string
    {
        $rawDriver = $config['driver'] ?? 'mysql';

        if (!is_string($rawDriver))
            throw new DatabaseException('Invalid database driver configuration.');

        $driver = strtolower(trim($rawDriver));

        return $driver === '' ? 'mysql' : $driver;
    }

    /**
     * Resolve and validate the configured SQLite file path.
     *
     * @throws DatabaseException When the path is missing, invalid, or outside
     *                           app/storage/.
     */
    public static function SqlitePath(array $config): string
    {
        return self::ResolveSqliteConfigPath($config);
    }

    /**
     * Build a database connection from an application config array.
     *
     * A missing "driver" key defaults to "mysql" so existing installations
     * keep working unchanged.
     *
     * @throws DatabaseException When the driver is unsupported, configuration
     *                           is incomplete, or connection fails.
     */
    public static function FromConfig(array $config): self
    {
        $driver = self::ConfiguredDriver($config);

        if ($driver === 'sqlite')
        {
            return new self(new SqliteDriver(self::SqlitePath($config)));
        }

        if ($driver !== 'mysql')
            throw new DatabaseException('Unsupported database driver: ' . $driver);

        $host = self::RequireConfigString($config, 'host');
        $user = self::RequireConfigString($config, 'user');
        $pass = self::RequireConfigString($config, 'pass');
        $name = self::RequireConfigString($config, 'name');

        if ($host === '')
            throw new DatabaseException('Database configuration value "host" cannot be empty.');

        if ($user === '')
            throw new DatabaseException('Database configuration value "user" cannot be empty.');

        if ($name === '')
            throw new DatabaseException('Database configuration value "name" cannot be empty.');

        $charset = 'utf8';

        if (array_key_exists('charset', $config))
        {
            if (!is_string($config['charset']))
                throw new DatabaseException('Invalid database configuration value: charset');

            if ($config['charset'] !== '')
                $charset = $config['charset'];
        }

        $database = new self(new MySqlDriver($host, $user, $pass, $charset));
        $database->SelectDatabase($name);

        return $database;
    }

    /**
     * Driver identifier: "mysql" or "sqlite".
     */
    public function Driver(): string
    {
        return $this->driver->Name();
    }

    /**
     * Select the database to use.
     *
     * @throws DatabaseException When the database cannot be selected.
     */
    public function SelectDatabase(string $dbname): void
    {
        $this->driver->SelectDatabase($dbname);
    }

    /**
     * Execute a query.
     *
     * Parameters may be passed as variadic arguments, as an array in the
     * second argument, or as a mix of both (matching the previous API).
     *
     * @param string $query The SQL query to execute.
     * @return Database The Database object.
     *
     * @throws DatabaseException When preparing or executing the statement fails.
     */
    public function Query($query, ...$params): self
    {
        // The previous statement is gone even if this one fails to prepare.
        $this->CloseActiveResult();

        $bound = [];

        foreach ($params as $param)
        {
            if (is_array($param))
            {
                foreach ($param as $value)
                    $bound[] = $value;
            }
            else
            {
                $bound[] = $param;
            }
        }

        try
        {
            $result = $this->driver->Query((string) $query, $bound);
        }
        catch (DatabaseException $e)
        {
            $this->result = null;
            $this->query_closed = true;
            throw $e;
        }
        catch (Throwable $e)
        {
            $this->result = null;
            $this->query_closed = true;

            throw new DatabaseException(
                'Database query failed: ' . $e->getMessage(),
                (int) $e->getCode(),
                $e
            );
        }

        $this->result = $result;
        $this->query_closed = false;
        $this->query_count++;

        return $this;
    }

    /**
     * Fetch all rows from a result set.
     *
     * @param callable|null $callback A callback function to process each row.
     * @return array The array of fetched rows.
     */
    public function FetchAll($callback = null)
    {
        $this->RequireResult();
        $callable = $callback !== null && is_callable($callback) ? $callback : null;

        try
        {
            return $this->result->FetchAll($callable);
        }
        finally
        {
            $this->result = null;
            $this->query_closed = true;
        }
    }

    /**
     * Fetch a single row as an associative array from a result set.
     *
     * @return array The associative array representing the fetched row.
     */
    public function FetchArray()
    {
        $this->RequireResult();

        try
        {
            return $this->result->FetchArray();
        }
        finally
        {
            $this->result = null;
            $this->query_closed = true;
        }
    }

    /**
     * Start a transaction.
     */
    public function BeginTransaction(): bool
    {
        return $this->driver->BeginTransaction();
    }

    /**
     * Commit the active transaction.
     */
    public function Commit(): bool
    {
        return $this->driver->Commit();
    }

    /**
     * Roll back the active transaction.
     */
    public function RollBack(): bool
    {
        return $this->driver->RollBack();
    }

    /**
     * Close the database connection.
     *
     * @return bool True if the connection was successfully closed; false otherwise.
     */
    public function Close()
    {
        $this->CloseActiveResult();

        return $this->driver->Close();
    }

    /**
     * Get the number of rows in the result set.
     *
     * @return int The number of rows in the result set.
     */
    public function NumRows()
    {
        $this->RequireResult();

        return $this->result->NumRows();
    }

    /**
     * Get the number of affected rows by the last query.
     *
     * @return int The number of affected rows.
     */
    public function AffectedRows()
    {
        $this->RequireResult();

        return $this->result->AffectedRows();
    }

    /**
     * Get the last inserted ID from the last query.
     *
     * @return int|string The last inserted ID.
     */
    public function LastInsertID()
    {
        return $this->driver->LastInsertID();
    }

    /**
     * SQL row-lock clause for SELECT ... queries.
     *
     * MySQL uses FOR UPDATE inside transactions. SQLite has no row locks and
     * serializes writers, so it needs no clause.
     */
    public function LockClause(): string
    {
        return $this->driver->Name() === 'mysql' ? ' FOR UPDATE' : '';
    }

    /**
     * Portable INSERT ... ON CONFLICT / ON DUPLICATE KEY upsert helper.
     *
     * Update expressions use bound placeholders from $updateParameters and are
     * shared between drivers. With no update expressions, duplicate keys are
     * ignored.
     *
     * @param string[]              $columns           Insert columns.
     * @param array<int, mixed>     $values            Values matching $columns.
     * @param string[]              $conflictColumns   Unique/primary columns for SQLite.
     * @param array<string, string> $updateExpressions Map of column => SQL expression.
     * @param array<int, mixed>     $updateParameters  Parameters for update expressions.
     */
    public function Upsert(
        string $table,
        array $columns,
        array $values,
        array $conflictColumns = [],
        array $updateExpressions = [],
        array $updateParameters = []
    ): void
    {
        $columns = array_values($columns);
        $values = array_values($values);

        if ($columns === [] || count($columns) !== count($values))
            throw new \InvalidArgumentException('Upsert requires matching columns and values.');

        $placeholders = implode(', ', array_fill(0, count($columns), '?'));
        $sql = 'INSERT INTO ' . $table . ' (' . implode(', ', $columns) . ') VALUES (' . $placeholders . ')';
        $parameters = $values;
        $sets = [];

        foreach ($updateExpressions as $column => $expression)
        {
            if (!is_string($column) || !is_string($expression))
                throw new \InvalidArgumentException('Upsert update expressions must map columns to SQL expressions.');

            $sets[] = $column . ' = ' . $expression;
        }

        if ($this->Driver() === 'sqlite')
        {
            $target = $conflictColumns === [] ? '' : ' (' . implode(', ', array_values($conflictColumns)) . ')';

            if ($sets === [])
            {
                if ($target === '')
                    throw new \InvalidArgumentException('SQLite upsert requires conflict columns.');

                $sql .= ' ON CONFLICT' . $target . ' DO NOTHING';
            }
            else
            {
                if ($target === '')
                    throw new \InvalidArgumentException('SQLite upsert update requires conflict columns.');

                $sql .= ' ON CONFLICT' . $target . ' DO UPDATE SET ' . implode(', ', $sets);
                $parameters = array_merge($parameters, array_values($updateParameters));
            }
        }
        else
        {
            if ($sets === [])
            {
                $first = $columns[0];
                $sql .= ' ON DUPLICATE KEY UPDATE ' . $first . ' = ' . $first;
            }
            else
            {
                $sql .= ' ON DUPLICATE KEY UPDATE ' . implode(', ', $sets);
                $parameters = array_merge($parameters, array_values($updateParameters));
            }
        }

        $this->Query($sql, $parameters);
    }

    public function TableExists(string $table): bool
    {
        $this->CloseActiveResult();

        return $this->driver->TableExists($table);
    }

    public function ColumnExists(string $table, string $column): bool
    {
        $this->CloseActiveResult();

        return $this->driver->ColumnExists($table, $column);
    }

    public function IndexExists(string $table, string $index): bool
    {
        $this->CloseActiveResult();

        return $this->driver->IndexExists($table, $index);
    }

    public function ConstraintExists(string $table, string $constraint): bool
    {
        $this->CloseActiveResult();

        return $this->driver->ConstraintExists($table, $constraint);
    }

    /**
     * Close the active result, if any, and mark the result slot empty.
     */
    private function CloseActiveResult(): void
    {
        if (!$this->query_closed && $this->result !== null)
            $this->result->Close();

        $this->result = null;
        $this->query_closed = true;
    }

    /**
     * Ensure a result is available before reading rows.
     */
    private function RequireResult(): void
    {
        if ($this->query_closed || $this->result === null)
            throw new DatabaseException('No active query result. Run Query() before fetching rows.');
    }

    private static function ResolveSqliteConfigPath(array $config): string
    {
        $raw = $config['path'] ?? null;

        if (!is_string($raw) || trim($raw) === '')
            throw new DatabaseException('Missing or invalid database configuration value: path');

        if (str_contains($raw, chr(0)))
            throw new DatabaseException('Invalid SQLite database file path.');

        if ($raw === ':memory:')
            throw new DatabaseException('SQLite configuration must point to a file under app/storage/.');

        $root = dirname(__DIR__, 2);
        $candidate = self::IsAbsoluteFilesystemPath($raw)
            ? $raw
            : $root . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $raw);

        $directory = dirname($candidate);
        $realDirectory = realpath($directory);

        if ($realDirectory === false || !is_dir($realDirectory))
            throw new DatabaseException('SQLite database directory does not exist: ' . $directory);

        $storage = realpath($root . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'storage');

        if ($storage === false)
            throw new DatabaseException('SQLite storage directory app/storage is missing.');

        if (!self::PathIsInside($realDirectory, $storage))
            throw new DatabaseException('SQLite database file must be stored under app/storage/.');

        $filename = basename($candidate);

        if ($filename === '' || $filename === '.' || $filename === '..')
            throw new DatabaseException('Invalid SQLite database file path.');

        $resolved = $realDirectory . DIRECTORY_SEPARATOR . $filename;

        if (is_dir($resolved))
            throw new DatabaseException('SQLite database path is a directory: ' . $resolved);

        return $resolved;
    }

    private static function IsAbsoluteFilesystemPath(string $path): bool
    {
        if (str_starts_with($path, '/') || str_starts_with($path, '\\'))
            return true;

        return strlen($path) >= 3
            && ctype_alpha($path[0])
            && $path[1] === ':'
            && ($path[2] === '\\' || $path[2] === '/');
    }

    private static function PathIsInside(string $path, string $base): bool
    {
        $path = rtrim(str_replace('\\', '/', $path), '/');
        $base = rtrim(str_replace('\\', '/', $base), '/');

        if (DIRECTORY_SEPARATOR === '\\')
            return stripos($path . '/', $base . '/') === 0;

        return str_starts_with($path . '/', $base . '/');
    }

    private static function RequireConfigString(array $config, string $key): string
    {
        if (!array_key_exists($key, $config) || !is_string($config[$key]))
            throw new DatabaseException('Missing or invalid database configuration value: ' . $key);

        return $config[$key];
    }
}
