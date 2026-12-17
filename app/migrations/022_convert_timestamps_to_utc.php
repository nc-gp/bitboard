<?php

use App\Classes\Database;
use App\Classes\Migrator;
use App\Classes\Schema;

return [
    'version' => 22,
    'name' => 'store timestamps in UTC',
    'up' => static function (Database $db): void {
        if ($db->Driver() === 'sqlite')
        {
            // Fresh SQLite databases are created with a UTC baseline schema.
            return;
        }

        // MySQL TIMESTAMP columns store UTC internally and are interpreted via
        // the connection session (now pinned to UTC), so they need no rewrite.
        // Legacy DATETIME columns, if present, contain wall-clock values in the
        // PHP storage timezone that was active before this upgrade.
        $legacyTimezone = date_default_timezone_get();
        $legacyZone = new DateTimeZone($legacyTimezone);
        $utcZone = new DateTimeZone('UTC');
        $convertedRows = 0;
        $convertedColumns = 0;

        foreach (Schema::TimestampColumns() as $table => $columns)
        {
            if (!Migrator::TableExists($db, $table))
                continue;

            foreach ($columns as $column)
            {
                $meta = $db->Query(
                    'SELECT DATA_TYPE AS data_type FROM information_schema.COLUMNS
                        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1',
                    $table,
                    $column
                )->FetchArray();

                $dataType = strtolower((string) ($meta['data_type'] ?? ''));

                if ($dataType !== 'datetime')
                    continue;

                $primary = Schema::PrimaryKeyColumns($table);

                if (count($primary) !== 1)
                    throw new RuntimeException('Cannot convert legacy DATETIME column ' . $table . '.' . $column . ' without a single primary key.');

                $primaryName = $primary[0];
                $rows = $db->Query(
                    'SELECT ' . $primaryName . ' AS primary_value, ' . $column . ' AS timestamp_value
                        FROM ' . $table . ' WHERE ' . $column . ' IS NOT NULL'
                )->FetchAll();

                foreach ($rows as $row)
                {
                    $value = (string) $row['timestamp_value'];

                    if ($value === '')
                        continue;

                    try
                    {
                        $utcValue = (new DateTimeImmutable($value, $legacyZone))
                            ->setTimezone($utcZone)
                            ->format('Y-m-d H:i:s');
                    }
                    catch (Throwable $e)
                    {
                        throw new RuntimeException('Invalid legacy timestamp value in ' . $table . '.' . $column . '.', 0, $e);
                    }

                    if ($utcValue === $value)
                        continue;

                    $db->Query(
                        'UPDATE ' . $table . ' SET ' . $column . ' = ? WHERE ' . $primaryName . ' = ?',
                        $utcValue,
                        $row['primary_value']
                    );
                    $convertedRows++;
                }

                // Normalize the column to the current TIMESTAMP definition so a
                // retry sees TIMESTAMP and never shifts the values twice.
                $db->Query('ALTER TABLE ' . $table . ' MODIFY ' . $column . ' ' . Schema::MySqlColumnDefinition($table, $column));
                $convertedColumns++;
            }
        }

        if ($convertedColumns > 0)
            error_log('BitBoard migration 22: converted ' . $convertedRows . ' row value(s) in ' . $convertedColumns . ' legacy DATETIME column(s) from ' . $legacyTimezone . ' to UTC.');
    },
];
