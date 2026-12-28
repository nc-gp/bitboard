<?php

declare(strict_types=1);

namespace App\Classes;

use RuntimeException;

/**
 * Central database schema definitions rendered for MySQL and SQLite.
 *
 * CreateTable() methods in controllers and installer steps delegate here so a
 * fresh install creates the same complete current logical schema on both
 * supported drivers. All timestamp columns store UTC.
 */
final class Schema
{
    /** @var array<string, array<string, mixed>>|null */
    private static ?array $tables = null;

    /** Tables in dependency order for a fresh schema install. */
    private const CURRENT_SCHEMA_TABLES = [
        'bit_settings',
        'bit_migrations',
        'bit_ranks',
        'bit_categories',
        'bit_forums',
        'bit_subforums',
        'bit_accounts',
        'bit_account_tokens',
        'bit_user_bans',
        'bit_address_bans',
        'bit_login_attempts',
        'bit_registration_attempts',
        'bit_password_reset_attempts',
        'bit_flood_control',
        'bit_login_links',
        'bit_two_factor',
        'bit_two_factor_codes',
        'bit_threads',
        'bit_threads_likes',
        'bit_thread_edits',
        'bit_posts',
        'bit_posts_likes',
        'bit_post_edits',
        'bit_attachments',
        'bit_pending_posts',
        'bit_notifications',
        'bit_thread_subscriptions',
        'bit_forum_subscriptions',
        'bit_reports',
        'bit_thread_reads',
        'bit_audit_log',
        'bit_prefixes',
    ];

    /**
     * Create one logical table (plus its indexes) if it is missing.
     */
    public static function CreateTable(Database $db, string $table): void
    {
        $definition = self::Tables()[$table] ?? null;

        if ($definition === null)
            throw new RuntimeException('Unknown database table schema: ' . $table);

        $driver = $db->Driver();

        if ($driver === 'mysql')
        {
            $db->Query(self::RenderMySqlTable($table, $definition));
            return;
        }

        if ($driver === 'sqlite')
        {
            foreach (self::SqliteStatements($table, $definition) as $sql)
                $db->Query($sql);

            return;
        }

        throw new RuntimeException('Unsupported database driver for schema: ' . $driver);
    }

    /**
     * Create the complete current core schema on any supported driver.
     */
    public static function CreateCurrentSchema(Database $db): void
    {
        foreach (self::CURRENT_SCHEMA_TABLES as $table)
            self::CreateTable($db, $table);
    }

    /**
     * Core table names in dependency order.
     *
     * @return string[]
     */
    public static function TableNames(): array
    {
        return self::CURRENT_SCHEMA_TABLES;
    }

    /**
     * Known timestamp columns grouped by table.
     *
     * @return array<string, string[]>
     */
    public static function TimestampColumns(): array
    {
        $result = [];

        foreach (self::Tables() as $table => $definition)
        {
            foreach ($definition['columns'] as $column => $properties)
            {
                if (($properties['type'] ?? '') === 'timestamp')
                    $result[$table][] = $column;
            }
        }

        return $result;
    }

    /**
     * MySQL column definition for a known table column.
     */
    public static function MySqlColumnDefinition(string $table, string $column): string
    {
        $definition = self::Tables()[$table] ?? null;

        if ($definition === null || !isset($definition['columns'][$column]))
            throw new RuntimeException('Unknown database column schema: ' . $table . '.' . $column);

        return self::MySqlColumn($definition['columns'][$column]);
    }

    /**
     * Primary key columns for a known table.
     *
     * @return string[]
     */
    public static function PrimaryKeyColumns(string $table): array
    {
        $definition = self::Tables()[$table] ?? null;

        if ($definition === null)
            throw new RuntimeException('Unknown database table schema: ' . $table);

        return $definition['primary'] ?? [];
    }

    private static function RenderMySqlTable(string $table, array $definition): string
    {
        $lines = [];

        foreach ($definition['columns'] as $name => $column)
            $lines[] = $name . ' ' . self::MySqlColumn($column);

        if (!empty($definition['primary']))
            $lines[] = 'PRIMARY KEY (' . implode(', ', $definition['primary']) . ')';

        foreach ($definition['unique'] ?? [] as $index)
            $lines[] = 'UNIQUE KEY ' . $index['name'] . ' (' . implode(', ', $index['columns']) . ')';

        foreach ($definition['indexes'] ?? [] as $index)
            $lines[] = 'KEY ' . $index['name'] . ' (' . implode(', ', $index['columns']) . ')';

        foreach ($definition['fulltext'] ?? [] as $index)
            $lines[] = 'FULLTEXT KEY ' . $index['name'] . ' (' . implode(', ', $index['columns']) . ')';

        foreach ($definition['foreign'] ?? [] as $foreign)
        {
            $sql = 'CONSTRAINT ' . $foreign['name']
                . ' FOREIGN KEY (' . implode(', ', $foreign['columns']) . ')'
                . ' REFERENCES ' . $foreign['references']
                . ' (' . implode(', ', $foreign['reference_columns']) . ')';

            if (!empty($foreign['on_delete']))
                $sql .= ' ON DELETE ' . $foreign['on_delete'];

            $lines[] = $sql;
        }

        foreach ($definition['checks'] ?? [] as $check)
            $lines[] = 'CONSTRAINT ' . $check['name'] . ' CHECK (' . $check['expression'] . ')';

        return 'CREATE TABLE IF NOT EXISTS ' . $table . " (\n    "
            . implode(",\n    ", $lines)
            . "\n) ENGINE=InnoDB";
    }

    private static function MySqlColumn(array $column): string
    {
        $type = $column['type'] ?? '';

        if ($type === 'varchar' || $type === 'char')
        {
            $sql = strtoupper($type) . '(' . (int) $column['length'] . ')';
        }
        elseif ($type === 'int' || $type === 'tinyint')
        {
            $sql = strtoupper($type) . '(' . (int) $column['length'] . ')';

            if (!empty($column['unsigned']))
                $sql .= ' UNSIGNED';
        }
        elseif ($type === 'timestamp')
        {
            $sql = 'TIMESTAMP';
        }
        else
        {
            throw new RuntimeException('Unsupported MySQL column type: ' . $type);
        }

        if (!empty($column['auto_increment']))
            return $sql . ' NOT NULL AUTO_INCREMENT';

        $sql .= empty($column['nullable']) ? ' NOT NULL' : ' NULL';

        if (array_key_exists('default', $column))
            $sql .= ' DEFAULT ' . self::SqlDefault($column['default']);

        return $sql;
    }

    /**
     * @return string[]
     */
    private static function SqliteStatements(string $table, array $definition): array
    {
        $statements = [self::RenderSqliteTable($table, $definition)];

        foreach ($definition['unique'] ?? [] as $index)
        {
            $statements[] = 'CREATE UNIQUE INDEX IF NOT EXISTS "' . $index['name'] . '" ON "' . $table . '" ('
                . self::SqliteColumns($index['columns']) . ')';
        }

        foreach ($definition['indexes'] ?? [] as $index)
        {
            $statements[] = 'CREATE INDEX IF NOT EXISTS "' . $index['name'] . '" ON "' . $table . '" ('
                . self::SqliteColumns($index['columns']) . ')';
        }

        return $statements;
    }

    private static function RenderSqliteTable(string $table, array $definition): string
    {
        $lines = [];
        $primary = $definition['primary'] ?? [];
        $inlinePrimary = count($primary) === 1 && !empty($definition['columns'][$primary[0]]['auto_increment']);

        foreach ($definition['columns'] as $name => $column)
        {
            $line = '"' . $name . '" ' . self::SqliteColumnType($column);

            if (!empty($column['auto_increment']))
            {
                $line .= ' PRIMARY KEY AUTOINCREMENT';
            }
            else
            {
                if (empty($column['nullable']))
                    $line .= ' NOT NULL';

                if (array_key_exists('default', $column))
                    $line .= ' DEFAULT ' . self::SqlDefault($column['default']);
            }

            $lines[] = $line;
        }

        if (!empty($primary) && !$inlinePrimary)
            $lines[] = 'PRIMARY KEY (' . self::SqliteColumns($primary) . ')';

        foreach ($definition['foreign'] ?? [] as $foreign)
        {
            $sql = 'CONSTRAINT "' . $foreign['name'] . '" FOREIGN KEY ('
                . self::SqliteColumns($foreign['columns']) . ') REFERENCES "' . $foreign['references']
                . '" (' . self::SqliteColumns($foreign['reference_columns']) . ')';

            if (!empty($foreign['on_delete']))
                $sql .= ' ON DELETE ' . $foreign['on_delete'];

            $lines[] = $sql;
        }

        foreach ($definition['checks'] ?? [] as $check)
            $lines[] = 'CONSTRAINT "' . $check['name'] . '" CHECK (' . $check['expression'] . ')';

        return 'CREATE TABLE IF NOT EXISTS "' . $table . "\" (\n    "
            . implode(",\n    ", $lines)
            . "\n)";
    }

    private static function SqliteColumnType(array $column): string
    {
        $type = $column['type'] ?? '';

        if ($type === 'int' || $type === 'tinyint')
            return 'INTEGER';

        if ($type === 'varchar' || $type === 'char' || $type === 'timestamp')
            return 'TEXT';

        throw new RuntimeException('Unsupported SQLite column type: ' . $type);
    }

    /**
     * @param string[] $columns
     */
    private static function SqliteColumns(array $columns): string
    {
        return implode(', ', array_map(static fn (string $column): string => '"' . $column . '"', $columns));
    }

    private static function SqlDefault(mixed $default): string
    {
        if ($default === null)
            return 'NULL';

        if (is_bool($default))
            return $default ? '1' : '0';

        if (is_int($default) || is_float($default))
            return (string) $default;

        if ($default === 'CURRENT_TIMESTAMP')
            return 'CURRENT_TIMESTAMP';

        return "'" . str_replace("'", "''", (string) $default) . "'";
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function Tables(): array
    {
        if (self::$tables !== null)
            return self::$tables;

        return self::$tables = [
            'bit_settings' => [
                'columns' => [
                    'settings_key' => ['type' => 'varchar', 'length' => 32, 'default' => 'core'],
                    'forum_name' => ['type' => 'varchar', 'length' => 64],
                    'forum_description' => ['type' => 'varchar', 'length' => 256],
                    'forum_online' => ['type' => 'tinyint', 'length' => 1],
                    'forum_online_msg' => ['type' => 'varchar', 'length' => 1024],
                    'forum_theme' => ['type' => 'varchar', 'length' => 64],
                    'forum_logo' => ['type' => 'varchar', 'length' => 64, 'default' => ''],
                    'forum_banner' => ['type' => 'varchar', 'length' => 64, 'default' => ''],
                    'forum_accent' => ['type' => 'varchar', 'length' => 7, 'default' => ''],
                    'forum_logo_mode' => ['type' => 'varchar', 'length' => 7, 'default' => 'image'],
                    'forum_banner_mode' => ['type' => 'varchar', 'length' => 7, 'default' => 'image'],
                    'forum_banner_color' => ['type' => 'varchar', 'length' => 7, 'default' => ''],
                    'forum_footer_logo' => ['type' => 'varchar', 'length' => 64, 'default' => ''],
                    'forum_footer_logo_mode' => ['type' => 'varchar', 'length' => 7, 'default' => 'image'],
                    'forum_locale' => ['type' => 'varchar', 'length' => 8, 'default' => 'en'],
                    'forum_timezone' => ['type' => 'varchar', 'length' => 64, 'default' => 'UTC'],
                    'forum_force_login' => ['type' => 'tinyint', 'length' => 1],
                    'forum_credits' => ['type' => 'tinyint', 'length' => 1, 'default' => 1],
                    'avatar_uploads' => ['type' => 'tinyint', 'length' => 1, 'default' => 1],
                    'avatar_max_size' => ['type' => 'int', 'length' => 6, 'default' => 2048],
                    'avatar_formats' => ['type' => 'varchar', 'length' => 64, 'default' => 'jpg,png,webp,gif'],
                    'avatar_max_width' => ['type' => 'int', 'length' => 6, 'default' => 0],
                    'avatar_max_height' => ['type' => 'int', 'length' => 6, 'default' => 0],
                    'admin_path' => ['type' => 'varchar', 'length' => 64, 'default' => 'admin'],
                    'registration_terms' => ['type' => 'varchar', 'length' => 2000, 'default' => 'By registering, you agree to follow the forum rules and keep your account secure.'],
                    'registration_enabled' => ['type' => 'tinyint', 'length' => 1, 'default' => 1],
                    'registration_email_activation' => ['type' => 'tinyint', 'length' => 1, 'default' => 1],
                    'registration_closed_message' => ['type' => 'varchar', 'length' => 255, 'default' => 'Registration is currently closed. Please check back later.'],
                    'registration_min_delay' => ['type' => 'int', 'length' => 6, 'default' => 3],
                    'registration_ip_limit' => ['type' => 'int', 'length' => 6, 'default' => 5],
                    'registration_email_mode' => ['type' => 'varchar', 'length' => 16, 'default' => 'off'],
                    'registration_email_domains' => ['type' => 'varchar', 'length' => 1000, 'default' => 'gmail.com,outlook.com,hotmail.com,yahoo.com,icloud.com,protonmail.com'],
                    'flood_post_delay' => ['type' => 'int', 'length' => 6, 'default' => 15],
                    'flood_search_delay' => ['type' => 'int', 'length' => 6, 'default' => 5],
                    'flood_report_delay' => ['type' => 'int', 'length' => 6, 'default' => 30],
                    'attachment_uploads' => ['type' => 'tinyint', 'length' => 1, 'default' => 1],
                    'attachment_max_size' => ['type' => 'int', 'length' => 6, 'default' => 5120],
                    'attachment_max_files' => ['type' => 'int', 'length' => 6, 'default' => 5],
                    'attachment_formats' => ['type' => 'varchar', 'length' => 255, 'default' => 'jpg,png,gif,webp,pdf,txt,zip'],
                    'mail_transport' => ['type' => 'varchar', 'length' => 16, 'default' => 'log'],
                    'mail_from_name' => ['type' => 'varchar', 'length' => 64, 'default' => 'BitBoard'],
                    'mail_from_email' => ['type' => 'varchar', 'length' => 128, 'default' => ''],
                    'smtp_host' => ['type' => 'varchar', 'length' => 255, 'default' => ''],
                    'smtp_port' => ['type' => 'int', 'length' => 6, 'default' => 587],
                    'smtp_encryption' => ['type' => 'varchar', 'length' => 16, 'default' => 'tls'],
                    'smtp_username' => ['type' => 'varchar', 'length' => 255, 'default' => ''],
                ],
                'primary' => ['settings_key'],
                'checks' => [
                    ['name' => 'chk_settings_single_row', 'expression' => "settings_key = 'core'"],
                ],
            ],

            'bit_migrations' => [
                'columns' => [
                    'version' => ['type' => 'int', 'length' => 6, 'unsigned' => true],
                    'name' => ['type' => 'varchar', 'length' => 128],
                    'applied_at' => ['type' => 'timestamp', 'default' => 'CURRENT_TIMESTAMP'],
                ],
                'primary' => ['version'],
            ],

            'bit_ranks' => [
                'columns' => [
                    'id' => ['type' => 'int', 'length' => 6, 'unsigned' => true, 'auto_increment' => true],
                    'rank_name' => ['type' => 'varchar', 'length' => 64],
                    'rank_format' => ['type' => 'varchar', 'length' => 256],
                    'rank_flags' => ['type' => 'int', 'length' => 6],
                    'rank_position' => ['type' => 'int', 'length' => 6, 'default' => 0],
                    'rank_approval_posts' => ['type' => 'int', 'length' => 6, 'default' => 0],
                    'rank_require_two_factor' => ['type' => 'int', 'length' => 1, 'default' => 0],
                ],
                'primary' => ['id'],
            ],

            'bit_categories' => [
                'columns' => [
                    'id' => ['type' => 'int', 'length' => 6, 'unsigned' => true, 'auto_increment' => true],
                    'category_name' => ['type' => 'varchar', 'length' => 128],
                    'category_desc' => ['type' => 'varchar', 'length' => 256],
                    'category_icon' => ['type' => 'varchar', 'length' => 512],
                    'category_position' => ['type' => 'int', 'length' => 6],
                ],
                'primary' => ['id'],
            ],

            'bit_forums' => [
                'columns' => [
                    'id' => ['type' => 'int', 'length' => 6, 'unsigned' => true, 'auto_increment' => true],
                    'category_id' => ['type' => 'int', 'length' => 6, 'unsigned' => true],
                    'forum_name' => ['type' => 'varchar', 'length' => 128],
                    'forum_desc' => ['type' => 'varchar', 'length' => 1024],
                    'forum_icon' => ['type' => 'varchar', 'length' => 512],
                    'forum_position' => ['type' => 'int', 'length' => 6],
                    'is_locked' => ['type' => 'tinyint', 'length' => 1],
                ],
                'primary' => ['id'],
                'indexes' => [
                    ['name' => 'fk_forums_category', 'columns' => ['category_id']],
                ],
                'foreign' => [
                    ['name' => 'fk_forums_category', 'columns' => ['category_id'], 'references' => 'bit_categories', 'reference_columns' => ['id']],
                ],
            ],

            'bit_subforums' => [
                'columns' => [
                    'id' => ['type' => 'int', 'length' => 6, 'unsigned' => true, 'auto_increment' => true],
                    'forum_id' => ['type' => 'int', 'length' => 6, 'unsigned' => true],
                    'subforum_name' => ['type' => 'varchar', 'length' => 128],
                    'subforum_desc' => ['type' => 'varchar', 'length' => 256],
                    'is_locked' => ['type' => 'tinyint', 'length' => 1],
                ],
                'primary' => ['id'],
                'indexes' => [
                    ['name' => 'fk_subforums_forum', 'columns' => ['forum_id']],
                ],
                'foreign' => [
                    ['name' => 'fk_subforums_forum', 'columns' => ['forum_id'], 'references' => 'bit_forums', 'reference_columns' => ['id'], 'on_delete' => 'CASCADE'],
                ],
            ],

            'bit_accounts' => [
                'columns' => [
                    'id' => ['type' => 'int', 'length' => 6, 'unsigned' => true, 'auto_increment' => true],
                    'is_system' => ['type' => 'tinyint', 'length' => 1, 'default' => 0],
                    'username' => ['type' => 'varchar', 'length' => 32],
                    'pass' => ['type' => 'varchar', 'length' => 1024],
                    'email' => ['type' => 'varchar', 'length' => 64],
                    'email_verified_at' => ['type' => 'timestamp', 'nullable' => true, 'default' => null],
                    'avatar' => ['type' => 'varchar', 'length' => 255, 'nullable' => true, 'default' => null],
                    'reg_date' => ['type' => 'timestamp', 'default' => 'CURRENT_TIMESTAMP'],
                    'reputation' => ['type' => 'int', 'length' => 6, 'default' => 0],
                    'last_ip' => ['type' => 'varchar', 'length' => 64, 'nullable' => true],
                    'last_active' => ['type' => 'timestamp', 'default' => 'CURRENT_TIMESTAMP'],
                    'last_login' => ['type' => 'timestamp', 'default' => 'CURRENT_TIMESTAMP'],
                    'rank_id' => ['type' => 'int', 'length' => 6, 'unsigned' => true],
                    'bio' => ['type' => 'varchar', 'length' => 1000, 'default' => ''],
                    'signature' => ['type' => 'varchar', 'length' => 500, 'default' => ''],
                    'locale' => ['type' => 'varchar', 'length' => 8, 'default' => ''],
                    'timezone' => ['type' => 'varchar', 'length' => 64, 'default' => ''],
                    'notify_replies' => ['type' => 'tinyint', 'length' => 1, 'default' => 1],
                    'notify_mentions' => ['type' => 'tinyint', 'length' => 1, 'default' => 1],
                    'notify_reactions' => ['type' => 'tinyint', 'length' => 1, 'default' => 1],
                    'viewing_type' => ['type' => 'varchar', 'length' => 16, 'default' => ''],
                    'viewing_id' => ['type' => 'int', 'length' => 6, 'unsigned' => true, 'default' => 0],
                ],
                'primary' => ['id'],
                'unique' => [
                    ['name' => 'uniq_accounts_username', 'columns' => ['username']],
                    ['name' => 'uniq_accounts_email', 'columns' => ['email']],
                ],
                'indexes' => [
                    ['name' => 'accounts_last_active', 'columns' => ['last_active']],
                    ['name' => 'fk_accounts_rank', 'columns' => ['rank_id']],
                    ['name' => 'accounts_system', 'columns' => ['is_system']],
                ],
                'foreign' => [
                    ['name' => 'fk_accounts_rank', 'columns' => ['rank_id'], 'references' => 'bit_ranks', 'reference_columns' => ['id']],
                ],
            ],

            'bit_account_tokens' => [
                'columns' => [
                    'id' => ['type' => 'int', 'length' => 11, 'unsigned' => true, 'auto_increment' => true],
                    'user_id' => ['type' => 'int', 'length' => 6, 'unsigned' => true],
                    'purpose' => ['type' => 'varchar', 'length' => 16],
                    'token_hash' => ['type' => 'char', 'length' => 64],
                    'expires_at' => ['type' => 'timestamp', 'default' => 'CURRENT_TIMESTAMP'],
                    'used_at' => ['type' => 'timestamp', 'nullable' => true, 'default' => null],
                    'created_at' => ['type' => 'timestamp', 'default' => 'CURRENT_TIMESTAMP'],
                ],
                'primary' => ['id'],
                'unique' => [
                    ['name' => 'uniq_token_hash', 'columns' => ['token_hash']],
                ],
                'indexes' => [
                    ['name' => 'tokens_user_purpose', 'columns' => ['user_id', 'purpose']],
                    ['name' => 'tokens_expiry', 'columns' => ['expires_at']],
                ],
                'foreign' => [
                    ['name' => 'fk_tokens_user', 'columns' => ['user_id'], 'references' => 'bit_accounts', 'reference_columns' => ['id'], 'on_delete' => 'CASCADE'],
                ],
            ],

            'bit_user_bans' => [
                'columns' => [
                    'id' => ['type' => 'int', 'length' => 6, 'unsigned' => true, 'auto_increment' => true],
                    'user_id' => ['type' => 'int', 'length' => 6, 'unsigned' => true],
                    'issued_by' => ['type' => 'int', 'length' => 6, 'unsigned' => true, 'nullable' => true],
                    'reason' => ['type' => 'varchar', 'length' => 500],
                    'issued_at' => ['type' => 'timestamp', 'default' => 'CURRENT_TIMESTAMP'],
                    'expires_at' => ['type' => 'timestamp', 'nullable' => true, 'default' => null],
                    'lifted_at' => ['type' => 'timestamp', 'nullable' => true, 'default' => null],
                    'lifted_by' => ['type' => 'int', 'length' => 6, 'unsigned' => true, 'nullable' => true],
                ],
                'primary' => ['id'],
                'indexes' => [
                    ['name' => 'bans_user_active', 'columns' => ['user_id', 'lifted_at', 'expires_at']],
                    ['name' => 'bans_issued', 'columns' => ['issued_at']],
                    ['name' => 'fk_bans_issuer', 'columns' => ['issued_by']],
                    ['name' => 'fk_bans_lifter', 'columns' => ['lifted_by']],
                ],
                'foreign' => [
                    ['name' => 'fk_bans_user', 'columns' => ['user_id'], 'references' => 'bit_accounts', 'reference_columns' => ['id'], 'on_delete' => 'CASCADE'],
                    ['name' => 'fk_bans_issuer', 'columns' => ['issued_by'], 'references' => 'bit_accounts', 'reference_columns' => ['id'], 'on_delete' => 'SET NULL'],
                    ['name' => 'fk_bans_lifter', 'columns' => ['lifted_by'], 'references' => 'bit_accounts', 'reference_columns' => ['id'], 'on_delete' => 'SET NULL'],
                ],
            ],

            'bit_address_bans' => [
                'columns' => [
                    'id' => ['type' => 'int', 'length' => 11, 'unsigned' => true, 'auto_increment' => true],
                    'ban_type' => ['type' => 'varchar', 'length' => 8],
                    'ban_value' => ['type' => 'varchar', 'length' => 64],
                    'range_from' => ['type' => 'varchar', 'length' => 32, 'default' => ''],
                    'range_to' => ['type' => 'varchar', 'length' => 32, 'default' => ''],
                    'issued_by' => ['type' => 'int', 'length' => 6, 'unsigned' => true, 'nullable' => true],
                    'reason' => ['type' => 'varchar', 'length' => 500],
                    'issued_at' => ['type' => 'timestamp', 'default' => 'CURRENT_TIMESTAMP'],
                    'expires_at' => ['type' => 'timestamp', 'nullable' => true, 'default' => null],
                    'lifted_at' => ['type' => 'timestamp', 'nullable' => true, 'default' => null],
                    'lifted_by' => ['type' => 'int', 'length' => 6, 'unsigned' => true, 'nullable' => true],
                ],
                'primary' => ['id'],
                'indexes' => [
                    ['name' => 'address_bans_value', 'columns' => ['ban_type', 'ban_value']],
                    ['name' => 'address_bans_range', 'columns' => ['ban_type', 'range_from', 'range_to']],
                    ['name' => 'fk_address_bans_issuer', 'columns' => ['issued_by']],
                    ['name' => 'fk_address_bans_lifter', 'columns' => ['lifted_by']],
                ],
                'foreign' => [
                    ['name' => 'fk_address_bans_issuer', 'columns' => ['issued_by'], 'references' => 'bit_accounts', 'reference_columns' => ['id'], 'on_delete' => 'SET NULL'],
                    ['name' => 'fk_address_bans_lifter', 'columns' => ['lifted_by'], 'references' => 'bit_accounts', 'reference_columns' => ['id'], 'on_delete' => 'SET NULL'],
                ],
            ],

            'bit_login_attempts' => [
                'columns' => [
                    'id' => ['type' => 'int', 'length' => 11, 'unsigned' => true, 'auto_increment' => true],
                    'account_id' => ['type' => 'int', 'length' => 6, 'unsigned' => true, 'default' => 0],
                    'ip' => ['type' => 'varchar', 'length' => 64],
                    'identifier' => ['type' => 'varchar', 'length' => 64],
                    'attempted_at' => ['type' => 'timestamp', 'default' => 'CURRENT_TIMESTAMP'],
                ],
                'primary' => ['id'],
                'indexes' => [
                    ['name' => 'idx_login_attempts_ip', 'columns' => ['ip', 'attempted_at']],
                    ['name' => 'idx_login_attempts_account', 'columns' => ['account_id', 'attempted_at']],
                    ['name' => 'idx_login_attempts_identifier', 'columns' => ['identifier', 'attempted_at']],
                    ['name' => 'idx_login_attempts_time', 'columns' => ['attempted_at']],
                ],
            ],

            'bit_registration_attempts' => [
                'columns' => [
                    'id' => ['type' => 'int', 'length' => 11, 'unsigned' => true, 'auto_increment' => true],
                    'ip' => ['type' => 'varchar', 'length' => 64],
                    'attempted_at' => ['type' => 'timestamp', 'default' => 'CURRENT_TIMESTAMP'],
                ],
                'primary' => ['id'],
                'indexes' => [
                    ['name' => 'idx_registration_ip', 'columns' => ['ip', 'attempted_at']],
                    ['name' => 'idx_registration_time', 'columns' => ['attempted_at']],
                ],
            ],

            'bit_password_reset_attempts' => [
                'columns' => [
                    'id' => ['type' => 'int', 'length' => 11, 'unsigned' => true, 'auto_increment' => true],
                    'ip' => ['type' => 'varchar', 'length' => 64],
                    'attempted_at' => ['type' => 'timestamp', 'default' => 'CURRENT_TIMESTAMP'],
                ],
                'primary' => ['id'],
                'indexes' => [
                    ['name' => 'idx_password_reset_ip', 'columns' => ['ip', 'attempted_at']],
                    ['name' => 'idx_password_reset_time', 'columns' => ['attempted_at']],
                ],
            ],

            'bit_flood_control' => [
                'columns' => [
                    'action_key' => ['type' => 'varchar', 'length' => 16],
                    'actor_key' => ['type' => 'varchar', 'length' => 64],
                    'acted_at' => ['type' => 'timestamp', 'default' => 'CURRENT_TIMESTAMP'],
                ],
                'primary' => ['action_key', 'actor_key'],
                'indexes' => [
                    ['name' => 'idx_flood_control_time', 'columns' => ['acted_at']],
                ],
            ],

            'bit_login_links' => [
                'columns' => [
                    'id' => ['type' => 'int', 'length' => 11, 'unsigned' => true, 'auto_increment' => true],
                    'provider' => ['type' => 'varchar', 'length' => 32],
                    'provider_user_id' => ['type' => 'varchar', 'length' => 191],
                    'user_id' => ['type' => 'int', 'length' => 6, 'unsigned' => true],
                    'display_name' => ['type' => 'varchar', 'length' => 100, 'default' => ''],
                    'created_at' => ['type' => 'timestamp', 'default' => 'CURRENT_TIMESTAMP'],
                ],
                'primary' => ['id'],
                'unique' => [
                    ['name' => 'uniq_login_links_identity', 'columns' => ['provider', 'provider_user_id']],
                    ['name' => 'uniq_login_links_user', 'columns' => ['provider', 'user_id']],
                ],
                'indexes' => [
                    ['name' => 'login_links_user', 'columns' => ['user_id']],
                ],
            ],

            'bit_two_factor' => [
                'columns' => [
                    'user_id' => ['type' => 'int', 'length' => 6, 'unsigned' => true],
                    'secret' => ['type' => 'varchar', 'length' => 64],
                    'last_step' => ['type' => 'int', 'length' => 11, 'unsigned' => true, 'default' => 0],
                    'enabled_at' => ['type' => 'timestamp', 'default' => 'CURRENT_TIMESTAMP'],
                ],
                'primary' => ['user_id'],
                'foreign' => [
                    ['name' => 'fk_two_factor_user', 'columns' => ['user_id'], 'references' => 'bit_accounts', 'reference_columns' => ['id'], 'on_delete' => 'CASCADE'],
                ],
            ],

            'bit_two_factor_codes' => [
                'columns' => [
                    'id' => ['type' => 'int', 'length' => 11, 'unsigned' => true, 'auto_increment' => true],
                    'user_id' => ['type' => 'int', 'length' => 6, 'unsigned' => true],
                    'code_hash' => ['type' => 'varchar', 'length' => 64],
                ],
                'primary' => ['id'],
                'unique' => [
                    ['name' => 'uniq_two_factor_codes', 'columns' => ['user_id', 'code_hash']],
                ],
                'foreign' => [
                    ['name' => 'fk_two_factor_codes_user', 'columns' => ['user_id'], 'references' => 'bit_accounts', 'reference_columns' => ['id'], 'on_delete' => 'CASCADE'],
                ],
            ],

            'bit_threads' => [
                'columns' => [
                    'id' => ['type' => 'int', 'length' => 6, 'unsigned' => true, 'auto_increment' => true],
                    'user_id' => ['type' => 'int', 'length' => 6, 'unsigned' => true],
                    'thread_title' => ['type' => 'varchar', 'length' => 128],
                    'thread_content' => ['type' => 'varchar', 'length' => 4096],
                    'thread_likes' => ['type' => 'int', 'length' => 6, 'default' => 0],
                    'thread_timestamp' => ['type' => 'timestamp', 'default' => 'CURRENT_TIMESTAMP'],
                    'thread_edited_timestamp' => ['type' => 'timestamp', 'default' => 'CURRENT_TIMESTAMP'],
                    'forum_id' => ['type' => 'int', 'length' => 6, 'unsigned' => true],
                    'subforum_id' => ['type' => 'int', 'length' => 6],
                    'is_closed' => ['type' => 'tinyint', 'length' => 1, 'default' => 0],
                    'is_pinned' => ['type' => 'tinyint', 'length' => 1, 'default' => 0],
                    'prefix_id' => ['type' => 'int', 'length' => 6, 'default' => 0],
                ],
                'primary' => ['id'],
                'indexes' => [
                    ['name' => 'threads_forum', 'columns' => ['forum_id', 'subforum_id']],
                    ['name' => 'threads_user', 'columns' => ['user_id']],
                ],
                'fulltext' => [
                    ['name' => 'ft_thread_search', 'columns' => ['thread_title', 'thread_content']],
                ],
                'foreign' => [
                    ['name' => 'fk_threads_forum', 'columns' => ['forum_id'], 'references' => 'bit_forums', 'reference_columns' => ['id']],
                    ['name' => 'fk_threads_user', 'columns' => ['user_id'], 'references' => 'bit_accounts', 'reference_columns' => ['id']],
                ],
            ],

            'bit_threads_likes' => [
                'columns' => [
                    'id' => ['type' => 'int', 'length' => 6, 'unsigned' => true, 'auto_increment' => true],
                    'user_id' => ['type' => 'int', 'length' => 6, 'unsigned' => true],
                    'thread_id' => ['type' => 'int', 'length' => 6, 'unsigned' => true],
                    'reaction' => ['type' => 'varchar', 'length' => 16, 'default' => 'heart'],
                ],
                'primary' => ['id'],
                'unique' => [
                    ['name' => 'uniq_thread_like', 'columns' => ['user_id', 'thread_id']],
                ],
                'indexes' => [
                    ['name' => 'fk_thread_likes_thread', 'columns' => ['thread_id']],
                ],
                'foreign' => [
                    ['name' => 'fk_thread_likes_thread', 'columns' => ['thread_id'], 'references' => 'bit_threads', 'reference_columns' => ['id'], 'on_delete' => 'CASCADE'],
                    ['name' => 'fk_thread_likes_user', 'columns' => ['user_id'], 'references' => 'bit_accounts', 'reference_columns' => ['id'], 'on_delete' => 'CASCADE'],
                ],
            ],

            'bit_thread_edits' => [
                'columns' => [
                    'id' => ['type' => 'int', 'length' => 6, 'unsigned' => true, 'auto_increment' => true],
                    'thread_id' => ['type' => 'int', 'length' => 6, 'unsigned' => true],
                    'user_id' => ['type' => 'int', 'length' => 6, 'unsigned' => true],
                    'thread_title' => ['type' => 'varchar', 'length' => 128],
                    'thread_content' => ['type' => 'varchar', 'length' => 4096],
                    'edited_at' => ['type' => 'timestamp', 'default' => 'CURRENT_TIMESTAMP'],
                ],
                'primary' => ['id'],
                'indexes' => [
                    ['name' => 'thread_edits_thread', 'columns' => ['thread_id']],
                    ['name' => 'fk_thread_edits_user', 'columns' => ['user_id']],
                ],
                'foreign' => [
                    ['name' => 'fk_thread_edits_thread', 'columns' => ['thread_id'], 'references' => 'bit_threads', 'reference_columns' => ['id'], 'on_delete' => 'CASCADE'],
                    ['name' => 'fk_thread_edits_user', 'columns' => ['user_id'], 'references' => 'bit_accounts', 'reference_columns' => ['id']],
                ],
            ],

            'bit_posts' => [
                'columns' => [
                    'id' => ['type' => 'int', 'length' => 6, 'unsigned' => true, 'auto_increment' => true],
                    'user_id' => ['type' => 'int', 'length' => 6, 'unsigned' => true],
                    'thread_id' => ['type' => 'int', 'length' => 6, 'unsigned' => true],
                    'post_content' => ['type' => 'varchar', 'length' => 4096],
                    'post_likes' => ['type' => 'int', 'length' => 6, 'default' => 0],
                    'post_timestamp' => ['type' => 'timestamp', 'default' => 'CURRENT_TIMESTAMP'],
                    'post_edited_timestamp' => ['type' => 'timestamp', 'default' => 'CURRENT_TIMESTAMP'],
                ],
                'primary' => ['id'],
                'indexes' => [
                    ['name' => 'posts_thread', 'columns' => ['thread_id']],
                    ['name' => 'posts_user', 'columns' => ['user_id']],
                ],
                'fulltext' => [
                    ['name' => 'ft_post_search', 'columns' => ['post_content']],
                ],
                'foreign' => [
                    ['name' => 'fk_posts_thread', 'columns' => ['thread_id'], 'references' => 'bit_threads', 'reference_columns' => ['id'], 'on_delete' => 'CASCADE'],
                    ['name' => 'fk_posts_user', 'columns' => ['user_id'], 'references' => 'bit_accounts', 'reference_columns' => ['id']],
                ],
            ],

            'bit_posts_likes' => [
                'columns' => [
                    'id' => ['type' => 'int', 'length' => 6, 'unsigned' => true, 'auto_increment' => true],
                    'user_id' => ['type' => 'int', 'length' => 6, 'unsigned' => true],
                    'post_id' => ['type' => 'int', 'length' => 6, 'unsigned' => true],
                    'reaction' => ['type' => 'varchar', 'length' => 16, 'default' => 'heart'],
                ],
                'primary' => ['id'],
                'unique' => [
                    ['name' => 'uniq_post_like', 'columns' => ['user_id', 'post_id']],
                ],
                'indexes' => [
                    ['name' => 'fk_post_likes_post', 'columns' => ['post_id']],
                ],
                'foreign' => [
                    ['name' => 'fk_post_likes_post', 'columns' => ['post_id'], 'references' => 'bit_posts', 'reference_columns' => ['id'], 'on_delete' => 'CASCADE'],
                    ['name' => 'fk_post_likes_user', 'columns' => ['user_id'], 'references' => 'bit_accounts', 'reference_columns' => ['id'], 'on_delete' => 'CASCADE'],
                ],
            ],

            'bit_post_edits' => [
                'columns' => [
                    'id' => ['type' => 'int', 'length' => 6, 'unsigned' => true, 'auto_increment' => true],
                    'post_id' => ['type' => 'int', 'length' => 6, 'unsigned' => true],
                    'user_id' => ['type' => 'int', 'length' => 6, 'unsigned' => true],
                    'post_content' => ['type' => 'varchar', 'length' => 4096],
                    'edited_at' => ['type' => 'timestamp', 'default' => 'CURRENT_TIMESTAMP'],
                ],
                'primary' => ['id'],
                'indexes' => [
                    ['name' => 'post_edits_post', 'columns' => ['post_id']],
                    ['name' => 'fk_post_edits_user', 'columns' => ['user_id']],
                ],
                'foreign' => [
                    ['name' => 'fk_post_edits_post', 'columns' => ['post_id'], 'references' => 'bit_posts', 'reference_columns' => ['id'], 'on_delete' => 'CASCADE'],
                    ['name' => 'fk_post_edits_user', 'columns' => ['user_id'], 'references' => 'bit_accounts', 'reference_columns' => ['id']],
                ],
            ],

            'bit_attachments' => [
                'columns' => [
                    'id' => ['type' => 'int', 'length' => 6, 'unsigned' => true, 'auto_increment' => true],
                    'user_id' => ['type' => 'int', 'length' => 6, 'unsigned' => true],
                    'thread_id' => ['type' => 'int', 'length' => 6, 'default' => 0],
                    'post_id' => ['type' => 'int', 'length' => 6, 'default' => 0],
                    'original_name' => ['type' => 'varchar', 'length' => 255],
                    'stored_path' => ['type' => 'varchar', 'length' => 255],
                    'mime_type' => ['type' => 'varchar', 'length' => 100],
                    'extension' => ['type' => 'varchar', 'length' => 10],
                    'size_bytes' => ['type' => 'int', 'length' => 10, 'unsigned' => true, 'default' => 0],
                    'created_at' => ['type' => 'timestamp', 'default' => 'CURRENT_TIMESTAMP'],
                    'pending_id' => ['type' => 'int', 'length' => 11, 'default' => 0],
                ],
                'primary' => ['id'],
                'indexes' => [
                    ['name' => 'attachments_thread', 'columns' => ['thread_id']],
                    ['name' => 'attachments_post', 'columns' => ['post_id']],
                    ['name' => 'attachments_user', 'columns' => ['user_id']],
                ],
                'foreign' => [
                    ['name' => 'fk_attachments_user', 'columns' => ['user_id'], 'references' => 'bit_accounts', 'reference_columns' => ['id'], 'on_delete' => 'CASCADE'],
                ],
            ],

            'bit_pending_posts' => [
                'columns' => [
                    'id' => ['type' => 'int', 'length' => 11, 'unsigned' => true, 'auto_increment' => true],
                    'user_id' => ['type' => 'int', 'length' => 6, 'unsigned' => true],
                    'thread_id' => ['type' => 'int', 'length' => 6, 'default' => 0],
                    'forum_id' => ['type' => 'int', 'length' => 6, 'default' => 0],
                    'subforum_id' => ['type' => 'int', 'length' => 6, 'default' => -1],
                    'prefix_id' => ['type' => 'int', 'length' => 6, 'default' => 0],
                    'title' => ['type' => 'varchar', 'length' => 128, 'default' => ''],
                    'content' => ['type' => 'varchar', 'length' => 4096],
                    'content_html' => ['type' => 'varchar', 'length' => 4096],
                    'created_at' => ['type' => 'timestamp', 'default' => 'CURRENT_TIMESTAMP'],
                ],
                'primary' => ['id'],
                'indexes' => [
                    ['name' => 'pending_posts_user', 'columns' => ['user_id']],
                    ['name' => 'pending_posts_thread', 'columns' => ['thread_id']],
                ],
                'foreign' => [
                    ['name' => 'fk_pending_posts_user', 'columns' => ['user_id'], 'references' => 'bit_accounts', 'reference_columns' => ['id'], 'on_delete' => 'CASCADE'],
                ],
            ],

            'bit_notifications' => [
                'columns' => [
                    'id' => ['type' => 'int', 'length' => 6, 'unsigned' => true, 'auto_increment' => true],
                    'user_id' => ['type' => 'int', 'length' => 6, 'unsigned' => true],
                    'actor_id' => ['type' => 'int', 'length' => 6, 'unsigned' => true],
                    'type' => ['type' => 'varchar', 'length' => 32],
                    'thread_id' => ['type' => 'int', 'length' => 6, 'default' => 0],
                    'post_id' => ['type' => 'int', 'length' => 6, 'default' => 0],
                    'message' => ['type' => 'varchar', 'length' => 255],
                    'url' => ['type' => 'varchar', 'length' => 255],
                    'is_read' => ['type' => 'tinyint', 'length' => 1, 'default' => 0],
                    'created_at' => ['type' => 'timestamp', 'default' => 'CURRENT_TIMESTAMP'],
                ],
                'primary' => ['id'],
                'indexes' => [
                    ['name' => 'notifications_user', 'columns' => ['user_id', 'is_read', 'created_at']],
                    ['name' => 'notifications_post', 'columns' => ['post_id']],
                    ['name' => 'fk_notifications_actor', 'columns' => ['actor_id']],
                ],
                'foreign' => [
                    ['name' => 'fk_notifications_user', 'columns' => ['user_id'], 'references' => 'bit_accounts', 'reference_columns' => ['id'], 'on_delete' => 'CASCADE'],
                    ['name' => 'fk_notifications_actor', 'columns' => ['actor_id'], 'references' => 'bit_accounts', 'reference_columns' => ['id'], 'on_delete' => 'CASCADE'],
                ],
            ],

            'bit_thread_subscriptions' => [
                'columns' => [
                    'id' => ['type' => 'int', 'length' => 6, 'unsigned' => true, 'auto_increment' => true],
                    'user_id' => ['type' => 'int', 'length' => 6, 'unsigned' => true],
                    'thread_id' => ['type' => 'int', 'length' => 6, 'unsigned' => true],
                    'created_at' => ['type' => 'timestamp', 'default' => 'CURRENT_TIMESTAMP'],
                ],
                'primary' => ['id'],
                'unique' => [
                    ['name' => 'uniq_thread_subscription', 'columns' => ['user_id', 'thread_id']],
                ],
                'indexes' => [
                    ['name' => 'thread_subscriptions_thread', 'columns' => ['thread_id']],
                ],
                'foreign' => [
                    ['name' => 'fk_thread_subs_user', 'columns' => ['user_id'], 'references' => 'bit_accounts', 'reference_columns' => ['id'], 'on_delete' => 'CASCADE'],
                    ['name' => 'fk_thread_subs_thread', 'columns' => ['thread_id'], 'references' => 'bit_threads', 'reference_columns' => ['id'], 'on_delete' => 'CASCADE'],
                ],
            ],

            'bit_forum_subscriptions' => [
                'columns' => [
                    'id' => ['type' => 'int', 'length' => 6, 'unsigned' => true, 'auto_increment' => true],
                    'user_id' => ['type' => 'int', 'length' => 6, 'unsigned' => true],
                    'forum_id' => ['type' => 'int', 'length' => 6, 'unsigned' => true],
                    'subforum_id' => ['type' => 'int', 'length' => 6, 'default' => -1],
                    'created_at' => ['type' => 'timestamp', 'default' => 'CURRENT_TIMESTAMP'],
                ],
                'primary' => ['id'],
                'unique' => [
                    ['name' => 'uniq_forum_subscription', 'columns' => ['user_id', 'forum_id', 'subforum_id']],
                ],
                'indexes' => [
                    ['name' => 'forum_subscriptions_target', 'columns' => ['forum_id', 'subforum_id']],
                ],
                'foreign' => [
                    ['name' => 'fk_forum_subs_user', 'columns' => ['user_id'], 'references' => 'bit_accounts', 'reference_columns' => ['id'], 'on_delete' => 'CASCADE'],
                    ['name' => 'fk_forum_subs_forum', 'columns' => ['forum_id'], 'references' => 'bit_forums', 'reference_columns' => ['id'], 'on_delete' => 'CASCADE'],
                ],
            ],

            'bit_reports' => [
                'columns' => [
                    'id' => ['type' => 'int', 'length' => 6, 'unsigned' => true, 'auto_increment' => true],
                    'reporter_id' => ['type' => 'int', 'length' => 6, 'unsigned' => true],
                    'thread_id' => ['type' => 'int', 'length' => 6, 'unsigned' => true],
                    'post_id' => ['type' => 'int', 'length' => 6, 'default' => 0],
                    'reason' => ['type' => 'varchar', 'length' => 32],
                    'details' => ['type' => 'varchar', 'length' => 1000],
                    'status' => ['type' => 'varchar', 'length' => 16, 'default' => 'open'],
                    'note' => ['type' => 'varchar', 'length' => 1000, 'default' => ''],
                    'created_at' => ['type' => 'timestamp', 'default' => 'CURRENT_TIMESTAMP'],
                    'resolved_by' => ['type' => 'int', 'length' => 6, 'unsigned' => true, 'nullable' => true],
                    'resolved_at' => ['type' => 'timestamp', 'nullable' => true, 'default' => null],
                ],
                'primary' => ['id'],
                'indexes' => [
                    ['name' => 'reports_status', 'columns' => ['status', 'created_at']],
                    ['name' => 'reports_thread', 'columns' => ['thread_id']],
                    ['name' => 'reports_post', 'columns' => ['post_id']],
                    ['name' => 'fk_reports_reporter', 'columns' => ['reporter_id']],
                    ['name' => 'fk_reports_resolved_by', 'columns' => ['resolved_by']],
                ],
                'foreign' => [
                    ['name' => 'fk_reports_reporter', 'columns' => ['reporter_id'], 'references' => 'bit_accounts', 'reference_columns' => ['id']],
                    ['name' => 'fk_reports_thread', 'columns' => ['thread_id'], 'references' => 'bit_threads', 'reference_columns' => ['id'], 'on_delete' => 'CASCADE'],
                    ['name' => 'fk_reports_resolved_by', 'columns' => ['resolved_by'], 'references' => 'bit_accounts', 'reference_columns' => ['id'], 'on_delete' => 'SET NULL'],
                ],
            ],

            'bit_thread_reads' => [
                'columns' => [
                    'id' => ['type' => 'int', 'length' => 6, 'unsigned' => true, 'auto_increment' => true],
                    'user_id' => ['type' => 'int', 'length' => 6, 'unsigned' => true],
                    'thread_id' => ['type' => 'int', 'length' => 6, 'unsigned' => true],
                    'last_read_post_id' => ['type' => 'int', 'length' => 6, 'default' => 0],
                    'updated_at' => ['type' => 'timestamp', 'default' => 'CURRENT_TIMESTAMP'],
                ],
                'primary' => ['id'],
                'unique' => [
                    ['name' => 'uniq_thread_read', 'columns' => ['user_id', 'thread_id']],
                ],
                'indexes' => [
                    ['name' => 'thread_reads_thread', 'columns' => ['thread_id']],
                ],
                'foreign' => [
                    ['name' => 'fk_thread_reads_user', 'columns' => ['user_id'], 'references' => 'bit_accounts', 'reference_columns' => ['id'], 'on_delete' => 'CASCADE'],
                    ['name' => 'fk_thread_reads_thread', 'columns' => ['thread_id'], 'references' => 'bit_threads', 'reference_columns' => ['id'], 'on_delete' => 'CASCADE'],
                ],
            ],

            'bit_audit_log' => [
                'columns' => [
                    'id' => ['type' => 'int', 'length' => 6, 'unsigned' => true, 'auto_increment' => true],
                    'actor_id' => ['type' => 'int', 'length' => 6, 'default' => 0],
                    'action' => ['type' => 'varchar', 'length' => 64],
                    'target_type' => ['type' => 'varchar', 'length' => 32, 'default' => ''],
                    'target_id' => ['type' => 'int', 'length' => 6, 'default' => 0],
                    'details' => ['type' => 'varchar', 'length' => 1000, 'default' => ''],
                    'ip_address' => ['type' => 'varchar', 'length' => 64, 'default' => ''],
                    'created_at' => ['type' => 'timestamp', 'default' => 'CURRENT_TIMESTAMP'],
                ],
                'primary' => ['id'],
                'indexes' => [
                    ['name' => 'audit_created', 'columns' => ['created_at']],
                    ['name' => 'audit_actor', 'columns' => ['actor_id']],
                    ['name' => 'audit_action', 'columns' => ['action']],
                ],
            ],

            'bit_prefixes' => [
                'columns' => [
                    'id' => ['type' => 'int', 'length' => 6, 'unsigned' => true, 'auto_increment' => true],
                    'prefix_name' => ['type' => 'varchar', 'length' => 64],
                    'prefix_class' => ['type' => 'varchar', 'length' => 64],
                    'is_removable' => ['type' => 'tinyint', 'length' => 1],
                ],
                'primary' => ['id'],
            ],

            // Bundled chat mod tables (created by the mod's own migrations).
            'bit_mod_chat_messages' => [
                'columns' => [
                    'id' => ['type' => 'int', 'length' => 10, 'unsigned' => true, 'auto_increment' => true],
                    'user_id' => ['type' => 'int', 'length' => 10, 'unsigned' => true],
                    'message' => ['type' => 'varchar', 'length' => 1000],
                    'created_at' => ['type' => 'timestamp', 'default' => 'CURRENT_TIMESTAMP'],
                ],
                'primary' => ['id'],
                'indexes' => [
                    ['name' => 'chat_created', 'columns' => ['created_at']],
                    ['name' => 'chat_user', 'columns' => ['user_id']],
                ],
                'foreign' => [
                    ['name' => 'fk_chat_user', 'columns' => ['user_id'], 'references' => 'bit_accounts', 'reference_columns' => ['id'], 'on_delete' => 'CASCADE'],
                ],
            ],

            'bit_mod_chat_typing' => [
                'columns' => [
                    'user_id' => ['type' => 'int', 'length' => 10, 'unsigned' => true],
                    'updated_at' => ['type' => 'timestamp', 'default' => 'CURRENT_TIMESTAMP'],
                ],
                'primary' => ['user_id'],
                'foreign' => [
                    ['name' => 'fk_chat_typing_user', 'columns' => ['user_id'], 'references' => 'bit_accounts', 'reference_columns' => ['id'], 'on_delete' => 'CASCADE'],
                ],
            ],
        ];
    }
}
