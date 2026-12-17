<?php

declare(strict_types=1);

namespace App\Classes\Database;

use App\Classes\DatabaseException;
use PDO;
use PDOException;
use PDOStatement;
use Throwable;

/**
 * SQLite driver using PDO SQLite.
 *
 * The connection is configured with foreign key enforcement, a busy timeout,
 * and WAL journaling for file-backed databases.
 */
final class SqliteDriver implements DriverInterface
{
    private const DEFAULT_BUSY_TIMEOUT_MS = 5000;

    private ?PDO $connection = null;
    private string $path;

    /**
     * @param string $path          SQLite database file path, relative to the
     *                              project root, absolute, or ":memory:".
     * @param int    $busyTimeoutMs Milliseconds to wait for a locked database.
     *
     * @throws DatabaseException When the connection or driver setup fails.
     */
    public function __construct(string $path = ':memory:', int $busyTimeoutMs = self::DEFAULT_BUSY_TIMEOUT_MS)
    {
        if (!extension_loaded('pdo_sqlite'))
            throw new DatabaseException('SQLite driver requires the pdo_sqlite extension.');

        if (trim($path) === '')
            throw new DatabaseException('SQLite database path cannot be empty.');

        if ($busyTimeoutMs < 0)
            throw new DatabaseException('SQLite busy timeout cannot be negative.');

        $this->path = self::ResolvePath($path);

        if ($this->path !== ':memory:')
        {
            if (is_dir($this->path))
                throw new DatabaseException('SQLite database path is a directory: ' . $this->path);

            $directory = dirname($this->path);

            if (!is_dir($directory))
                throw new DatabaseException('SQLite database directory does not exist: ' . $directory);

            if (is_file($this->path))
            {
                if (!is_writable($this->path))
                    throw new DatabaseException('SQLite database file is not writable: ' . $this->path);
            }
            elseif (!is_writable($directory))
            {
                throw new DatabaseException('SQLite database directory is not writable: ' . $directory);
            }
        }

        $dsnPath = $this->path === ':memory:' ? ':memory:' : str_replace('\\', '/', $this->path);

        try
        {
            $this->connection = new PDO('sqlite:' . $dsnPath, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_STRINGIFY_FETCHES => false,
            ]);
        }
        catch (PDOException $e)
        {
            throw self::WrapPdoException('Failed to connect to the SQLite database: ', $e);
        }

        $this->ConfigureConnection($busyTimeoutMs);
    }

    public function Name(): string
    {
        return 'sqlite';
    }

    /**
     * SQLite selects its database file in the constructor, so this method is
     * kept for interface parity and does nothing.
     */
    public function SelectDatabase(string $dbname): void
    {
    }

    public function Query(string $query, array $params = []): ResultInterface
    {
        $connection = $this->Connection();

        try
        {
            $statement = $connection->prepare($query);
        }
        catch (PDOException $e)
        {
            throw self::WrapPdoException('Unable to prepare SQLite statement: ', $e);
        }

        if (!$statement instanceof PDOStatement)
            throw new DatabaseException('Unable to prepare SQLite statement.');

        try
        {
            $this->BindParams($statement, $params);
            $statement->execute();

            return new SqliteResult($statement);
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

            throw self::WrapPdoException('Unable to process SQLite query: ', $e);
        }
    }

    public function BeginTransaction(): bool
    {
        if ($this->connection === null)
            return false;

        try
        {
            return $this->connection->beginTransaction();
        }
        catch (Throwable)
        {
            return false;
        }
    }

    public function Commit(): bool
    {
        if ($this->connection === null)
            return false;

        try
        {
            return $this->connection->commit();
        }
        catch (Throwable)
        {
            return false;
        }
    }

    public function RollBack(): bool
    {
        if ($this->connection === null)
            return false;

        try
        {
            return $this->connection->rollBack();
        }
        catch (Throwable)
        {
            return false;
        }
    }

    public function Close(): bool
    {
        if ($this->connection === null)
            return false;

        $this->connection = null;

        return true;
    }

    public function LastInsertID(): int|string
    {
        $id = $this->Connection()->lastInsertId();

        if ($id === false)
            return 0;

        return (int) $id;
    }

    public function TableExists(string $table): bool
    {
        return $this->MetadataValue(
            "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ? COLLATE NOCASE LIMIT 1",
            [$table]
        ) !== false;
    }

    public function ColumnExists(string $table, string $column): bool
    {
        return $this->MetadataValue(
            'SELECT 1 FROM pragma_table_info(?) WHERE name = ? COLLATE NOCASE LIMIT 1',
            [$table, $column]
        ) !== false;
    }

    public function IndexExists(string $table, string $index): bool
    {
        return $this->MetadataValue(
            "SELECT 1 FROM sqlite_master WHERE type = 'index' AND tbl_name = ? COLLATE NOCASE AND name = ? COLLATE NOCASE LIMIT 1",
            [$table, $index]
        ) !== false;
    }

    public function ConstraintExists(string $table, string $constraint): bool
    {
        // SQLite does not expose named constraints through PRAGMA, so inspect
        // the stored CREATE TABLE statement. PRIMARY is handled by table_info.
        if (strcasecmp($constraint, 'PRIMARY') === 0)
        {
            return $this->MetadataValue(
                'SELECT 1 FROM pragma_table_info(?) WHERE pk > 0 LIMIT 1',
                [$table]
            ) !== false;
        }

        $sql = $this->MetadataValue(
            "SELECT sql FROM sqlite_master WHERE type = 'table' AND name = ? COLLATE NOCASE LIMIT 1",
            [$table]
        );

        if (!is_string($sql))
            return false;

        return self::SqlHasNamedConstraint($sql, $constraint);
    }

    private function ConfigureConnection(int $busyTimeoutMs): void
    {
        $connection = $this->Connection();

        try
        {
            $connection->exec('PRAGMA foreign_keys = ON');

            if ((int) $connection->query('PRAGMA foreign_keys')->fetchColumn() !== 1)
                throw new DatabaseException('Failed to enable SQLite foreign key enforcement.');

            $connection->exec('PRAGMA busy_timeout = ' . $busyTimeoutMs);

            if ((int) $connection->query('PRAGMA busy_timeout')->fetchColumn() !== $busyTimeoutMs)
                throw new DatabaseException('Failed to configure SQLite busy timeout.');

            $journal = $connection->query('PRAGMA journal_mode = WAL');

            if (!$journal instanceof PDOStatement)
                throw new DatabaseException('Failed to configure SQLite WAL journal mode.');

            $journal->closeCursor();

            $activeMode = strtolower((string) $connection->query('PRAGMA journal_mode')->fetchColumn());

            if ($this->path !== ':memory:' && $activeMode !== 'wal')
                throw new DatabaseException('Failed to enable SQLite WAL journal mode (active mode: ' . $activeMode . ').');
        }
        catch (PDOException $e)
        {
            $this->connection = null;
            throw self::WrapPdoException('Failed to configure SQLite connection: ', $e);
        }
        catch (DatabaseException $e)
        {
            $this->connection = null;
            throw $e;
        }
    }

    private function Connection(): PDO
    {
        if ($this->connection === null)
            throw new DatabaseException('Database connection is closed.');

        return $this->connection;
    }

    private function BindParams(PDOStatement $statement, array $params): void
    {
        $position = 1;

        foreach ($params as $value)
        {
            if ($value === null)
                $statement->bindValue($position, null, PDO::PARAM_NULL);
            elseif (is_bool($value))
                $statement->bindValue($position, $value, PDO::PARAM_BOOL);
            elseif (is_int($value))
                $statement->bindValue($position, $value, PDO::PARAM_INT);
            elseif (is_float($value))
                $statement->bindValue($position, (string) $value, PDO::PARAM_STR);
            else
                $statement->bindValue($position, (string) $value, PDO::PARAM_STR);

            $position++;
        }
    }

    private function MetadataValue(string $sql, array $params = []): mixed
    {
        $connection = $this->Connection();
        $statement = null;

        try
        {
            $statement = $connection->prepare($sql);

            if (!$statement instanceof PDOStatement)
                throw new DatabaseException('Unable to inspect SQLite metadata.');

            $this->BindParams($statement, $params);
            $statement->execute();

            return $statement->fetchColumn();
        }
        catch (PDOException $e)
        {
            throw self::WrapPdoException('Unable to inspect SQLite metadata: ', $e);
        }
        finally
        {
            if ($statement instanceof PDOStatement)
            {
                try
                {
                    $statement->closeCursor();
                }
                catch (Throwable $ignored)
                {
                }
            }
        }
    }

    private static function ResolvePath(string $path): string
    {
        if ($path === ':memory:')
            return $path;

        if (self::IsAbsolutePath($path))
            return $path;

        $root = dirname(__DIR__, 3);

        return $root . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path);
    }

    private static function IsAbsolutePath(string $path): bool
    {
        if (str_starts_with($path, '/') || str_starts_with($path, '\\'))
            return true;

        return strlen($path) >= 3
            && ctype_alpha($path[0])
            && $path[1] === ':'
            && ($path[2] === '\\' || $path[2] === '/');
    }

    private static function SqlHasNamedConstraint(string $sql, string $constraint): bool
    {
        $pattern = '/\bCONSTRAINT\s+(?:"((?:[^"]|"")*)"|\x60((?:[^\x60]|\x60\x60)*)\x60|\[((?:[^\]]|\]\])*)\]|([A-Za-z_][A-Za-z0-9_$]*))/i';

        if (preg_match_all($pattern, $sql, $matches, PREG_SET_ORDER) === false)
            return false;

        foreach ($matches as $match)
        {
            $name = '';

            if (($match[1] ?? '') !== '')
                $name = str_replace('""', '"', $match[1]);
            elseif (($match[2] ?? '') !== '')
                $name = str_replace("\x60\x60", "\x60", $match[2]);
            elseif (($match[3] ?? '') !== '')
                $name = str_replace(']]', ']', $match[3]);
            else
                $name = (string) ($match[4] ?? '');

            if ($name !== '' && strcasecmp($name, $constraint) === 0)
                return true;
        }

        return false;
    }

    private static function WrapPdoException(string $prefix, PDOException $e): DatabaseException
    {
        $code = 0;

        if (isset($e->errorInfo[1]) && is_numeric($e->errorInfo[1]))
            $code = (int) $e->errorInfo[1];
        elseif (is_numeric($e->getCode()))
            $code = (int) $e->getCode();

        return new DatabaseException($prefix . $e->getMessage(), $code, $e);
    }
}
