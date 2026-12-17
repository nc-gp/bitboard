<?php

declare(strict_types=1);

namespace App\Classes;

use App\Classes\Database\DriverInterface;
use App\Classes\Database\MySqlDriver;
use App\Classes\Database\ResultInterface;
use Throwable;

/**
 * Public database facade used by the application and mods.
 *
 * The facade keeps the existing Query()/Fetch*() API while delegating the
 * actual work to a driver (MySQL today, SQLite in a later step).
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
        $rawDriver = $config['driver'] ?? 'mysql';

        if (!is_string($rawDriver))
            throw new DatabaseException('Invalid database driver configuration.');

        $driver = strtolower(trim($rawDriver));

        if ($driver === '')
            $driver = 'mysql';

        if ($driver === 'sqlite')
            throw new DatabaseException('The sqlite database driver is not implemented yet.');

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
        if (!$this->query_closed && $this->result !== null)
            $this->result->Close();

        // The previous statement is gone even if this one fails to prepare.
        $this->result = null;
        $this->query_closed = true;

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
        if (!$this->query_closed && $this->result !== null)
            $this->result->Close();

        $this->result = null;
        $this->query_closed = true;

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
     * Ensure a result is available before reading rows.
     */
    private function RequireResult(): void
    {
        if ($this->query_closed || $this->result === null)
            throw new DatabaseException('No active query result. Run Query() before fetching rows.');
    }

    private static function RequireConfigString(array $config, string $key): string
    {
        if (!array_key_exists($key, $config) || !is_string($config[$key]))
            throw new DatabaseException('Missing or invalid database configuration value: ' . $key);

        return $config[$key];
    }
}
