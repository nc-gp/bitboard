<?php

declare(strict_types=1);

namespace App\Forum\Controllers;

use App\Classes\Database;
use App\Classes\DatabaseException;
use App\Classes\Permissions;
use RuntimeException;

class AccountController
{
    private const ONLINE_WINDOW_SECONDS = 900;

    /**
     * Get one account together with its rank name and flags.
     */
    public static function GetWithRank(Database $db, int $userID): array
    {
        return $db->Query('SELECT a.*, r.rank_name, r.rank_flags, r.rank_position
            FROM bit_accounts AS a
            JOIN bit_ranks AS r ON r.id = a.rank_id
            WHERE a.id = ? LIMIT 1', $userID)->FetchArray();
    }

    private static function AdminUserWhere(string $search, int $rankID, array &$parameters): string
    {
        $where = 'a.is_system = 0';

        if ($search !== '')
        {
            $where .= ' AND (a.username LIKE ? OR a.email LIKE ?)';
            $parameters[] = '%' . $search . '%';
            $parameters[] = '%' . $search . '%';
        }

        if ($rankID > 0)
        {
            $where .= ' AND a.rank_id = ?';
            $parameters[] = $rankID;
        }

        return $where;
    }

    public static function CountAdminUsers(Database $db, string $search, int $rankID): int
    {
        $parameters = [];
        $where = self::AdminUserWhere($search, $rankID, $parameters);
        $sql = 'SELECT COUNT(*) AS user_count FROM bit_accounts AS a WHERE ' . $where;

        $row = count($parameters) > 0
            ? $db->Query($sql, $parameters)->FetchArray()
            : $db->Query($sql)->FetchArray();

        return (int) ($row['user_count'] ?? 0);
    }

    public static function GetAdminUsers(Database $db, string $search, int $rankID, int $offset, int $limit): array
    {
        $parameters = [];
        $where = self::AdminUserWhere($search, $rankID, $parameters);
        $parameters[] = $offset;
        $parameters[] = $limit;

        return $db->Query('SELECT a.id, a.username, a.email, a.reg_date, a.reputation, a.last_active, a.rank_id,
                r.rank_name, r.rank_position,
                (SELECT COUNT(*) FROM bit_posts AS p WHERE p.user_id = a.id) AS post_count,
                (SELECT COUNT(*) FROM bit_threads AS t WHERE t.user_id = a.id) AS thread_count
            FROM bit_accounts AS a
            JOIN bit_ranks AS r ON r.id = a.rank_id
            WHERE ' . $where . '
            ORDER BY a.reg_date DESC, a.id DESC
            LIMIT ?, ?', $parameters)->FetchAll();
    }

    public static function SetRank(Database $db, int $userID, int $rankID): void
    {
        $db->Query('UPDATE bit_accounts SET rank_id = ? WHERE id = ?', $rankID, $userID);
    }

    public static function SetReputation(Database $db, int $userID, int $reputation): void
    {
        $db->Query('UPDATE bit_accounts SET reputation = ? WHERE id = ?', $reputation, $userID);
    }

    /**
     * Count real accounts (excluding the system account and the target) whose
     * rank still grants admin panel access.
     */
    public static function CountWithAdminAccessExcept(Database $db, int $excludeUserID): int
    {
        $row = $db->Query('SELECT COUNT(*) AS admin_count
            FROM bit_accounts AS a
            JOIN bit_ranks AS r ON r.id = a.rank_id
            WHERE a.is_system = 0 AND a.id <> ? AND (r.rank_flags & ?) <> 0',
            $excludeUserID, Permissions::ADMIN_PANEL_ACCESS)->FetchArray();

        return (int) ($row['admin_count'] ?? 0);
    }

    /**
     * Delete an account while keeping authored content under a hidden system account.
     *
     * @return string The old avatar filename, for file cleanup by the caller.
     */
    public static function DeleteAndAnonymize(Database $db, int $userID): string
    {
        $user = $db->Query('SELECT * FROM bit_accounts WHERE id = ? LIMIT 1', $userID)->FetchArray();

        if (empty($user))
            throw new RuntimeException('The account could not be found.');

        if ((int) $user['is_system'] === 1)
            throw new RuntimeException('System accounts cannot be deleted.');

        $deleted = $db->Query("SELECT id FROM bit_accounts
            WHERE is_system = 1 AND username LIKE 'Deleted user%'
            LIMIT 1")->FetchArray();

        $db->BeginTransaction();

        try
        {
            if (empty($deleted))
            {
                $rank = $db->Query('SELECT id FROM bit_ranks WHERE rank_name = ? LIMIT 1', 'User')->FetchArray();

                if (empty($rank))
                    throw new RuntimeException('The User rank could not be found.');

                $username = 'Deleted user';
                $suffix = 1;

                while (!empty($db->Query('SELECT id FROM bit_accounts WHERE username = ? LIMIT 1', $username)->FetchArray()))
                {
                    $suffix++;
                    $username = 'Deleted user ' . $suffix;
                }

                $email = 'deleted-' . bin2hex(random_bytes(4)) . '@example.invalid';

                self::Create($db, $username, '-', $email, (int) $rank['id'], true);
                $deletedID = (int) $db->LastInsertID();
                $db->Query('UPDATE bit_accounts SET email_verified_at = NOW() WHERE id = ?', $deletedID);
            }
            else
                $deletedID = (int) $deleted['id'];

            // Preserve edit timestamps when only the author changes.
            $db->Query('UPDATE bit_threads
                SET user_id = ?, thread_edited_timestamp = thread_edited_timestamp
                WHERE user_id = ?', $deletedID, $userID);
            $db->Query('UPDATE bit_posts
                SET user_id = ?, post_edited_timestamp = post_edited_timestamp
                WHERE user_id = ?', $deletedID, $userID);
            $db->Query('UPDATE bit_thread_edits SET user_id = ? WHERE user_id = ?', $deletedID, $userID);
            $db->Query('UPDATE bit_post_edits SET user_id = ? WHERE user_id = ?', $deletedID, $userID);
            $db->Query('UPDATE bit_attachments SET user_id = ? WHERE user_id = ?', $deletedID, $userID);
            $db->Query('UPDATE bit_reports SET reporter_id = ? WHERE reporter_id = ?', $deletedID, $userID);
            $db->Query('UPDATE bit_audit_log SET actor_id = ? WHERE actor_id = ?', $deletedID, $userID);

            $db->Query('DELETE FROM bit_login_attempts WHERE account_id = ? OR identifier = ? OR identifier = ?',
                $userID, (string) $user['username'], (string) $user['email']);
            $db->Query('DELETE FROM ' . \App\Classes\LoginProviders::TABLE . ' WHERE user_id = ?', $userID);
            $db->Query('DELETE FROM bit_accounts WHERE id = ?', $userID);

            $db->Query('UPDATE bit_threads AS t
                LEFT JOIN (SELECT thread_id, COUNT(*) AS reaction_count FROM bit_threads_likes GROUP BY thread_id) AS l
                    ON l.thread_id = t.id
                SET t.thread_likes = COALESCE(l.reaction_count, 0)');
            $db->Query('UPDATE bit_posts AS p
                LEFT JOIN (SELECT post_id, COUNT(*) AS reaction_count FROM bit_posts_likes GROUP BY post_id) AS l
                    ON l.post_id = p.id
                SET p.post_likes = COALESCE(l.reaction_count, 0)');

            $db->Commit();
        }
        catch (\Throwable $e)
        {
            $db->RollBack();
            throw $e;
        }

        return (string) ($user['avatar'] ?? 'default.webp');
    }

    /**
     * GetAccountByLogin retrieves account information by username or email.
     *
     * @param Database 	db The database instance.
     * @param string 	login The username or email address to search for.
     *
     * @return array 	An associative array containing account information.
     */
    public static function GetAccountByLogin(Database $db, string $login): array
    {
        return $db->Query('SELECT * FROM bit_accounts WHERE username = ? OR email = ? LIMIT 1', $login, $login)->FetchArray();
    }

    /**
     * Get the timestamp used to decide whether an account is online.
     */
    public static function OnlineCutoff(): string
    {
        return date('Y-m-d H:i:s', time() - self::ONLINE_WINDOW_SECONDS);
    }

    /**
     * Count accounts active inside the online window.
     */
    public static function CountOnline(Database $db): int
    {
        $count = $db->Query('SELECT COUNT(*) AS online_count FROM bit_accounts
            WHERE is_system = 0 AND last_active >= ?', self::OnlineCutoff())->FetchArray();

        return (int) ($count['online_count'] ?? 0);
    }

    /**
     * Get accounts active inside the online window.
     *
     * @param Database db The database instance.
     * @param int      offset The number of rows to skip.
     * @param int      limit The maximum number of rows.
     *
     * @return array The online account rows.
     */
    public static function GetOnline(Database $db, int $offset, int $limit): array
    {
        return $db->Query('SELECT a.id, a.username, a.avatar, a.reg_date, a.reputation, a.last_active, r.rank_name, r.rank_format
            FROM bit_accounts AS a
            JOIN bit_ranks AS r ON r.id = a.rank_id
            WHERE a.is_system = 0 AND a.last_active >= ?
            ORDER BY a.last_active DESC, a.username ASC
            LIMIT ?, ?', self::OnlineCutoff(), $offset, $limit)->FetchAll();
    }

    /**
     * UpdateLastActive updates the last active timestamp for the specified user.
     *
     * @param Database 	db The database instance.
     * @param int 		userId The ID of the user to update.
     *
     * @return void
     */
    public static function UpdateLastActive(Database $db, int $userId): void
    {
        try
        {
            $db->Query('UPDATE bit_accounts SET last_active = ? WHERE id = ?', date("Y-m-d H:i:s"), $userId);
        }
        catch (DatabaseException $e)
        {
            // 1205 = lock wait timeout, 1213 = deadlock. Last-active is
            // non-critical, so do not take the whole page down for these.
            $code = (int) $e->getCode();
            if ($code !== 1205 && $code !== 1213)
                throw $e;

            error_log('BitBoard: unable to update last_active for account ' . $userId . ': ' . $e->getMessage());
        }
    }

    /**
     * CreateTable creates the 'bit_accounts' table in the database if it does not already exist.
     *
     * @param Database db The database instance.
     *
     * @return void
     */
    public static function CreateTable(Database $db)
    {
        $db->Query('CREATE TABLE IF NOT EXISTS bit_accounts ( id INT(6) UNSIGNED AUTO_INCREMENT PRIMARY KEY, is_system TINYINT(1) NOT NULL DEFAULT 0, username VARCHAR(32) NOT NULL, pass VARCHAR(1024) NOT NULL, email VARCHAR(64) NOT NULL, email_verified_at TIMESTAMP NULL DEFAULT NULL, avatar VARCHAR(255) NULL DEFAULT NULL, bio VARCHAR(1000) NOT NULL DEFAULT \'\', signature VARCHAR(500) NOT NULL DEFAULT \'\', locale VARCHAR(8) NOT NULL DEFAULT \'\', timezone VARCHAR(64) NOT NULL DEFAULT \'\', notify_replies TINYINT(1) NOT NULL DEFAULT 1, notify_mentions TINYINT(1) NOT NULL DEFAULT 1, notify_reactions TINYINT(1) NOT NULL DEFAULT 1, viewing_type VARCHAR(16) NOT NULL DEFAULT \'\', viewing_id INT(6) UNSIGNED NOT NULL DEFAULT 0, reg_date TIMESTAMP DEFAULT CURRENT_TIMESTAMP, reputation INT(6) NOT NULL DEFAULT 0, last_ip VARCHAR(64), last_active TIMESTAMP DEFAULT CURRENT_TIMESTAMP, last_login TIMESTAMP DEFAULT CURRENT_TIMESTAMP, rank_id INT(6) NOT NULL, UNIQUE KEY uniq_accounts_username (username), UNIQUE KEY uniq_accounts_email (email), KEY accounts_last_active (last_active), KEY accounts_system (is_system))');
    }

    /**
     * Create inserts a new account record into the 'bit_accounts' table.
     *
     * @param Database 	db The database instance.
     * @param string 	username The username for the new account.
     * @param string 	hashedPassword The hashed password for the new account.
     * @param string 	email The email for the new account.
     * @param int 		rankId The ID of the rank for the new account.
     * @param bool 		isSystem Whether this is the built-in system account.
     *
     * @return void
     */
    public static function Create(Database $db, string $username, string $hashedPassword, string $email, int $rankId, bool $isSystem = false)
    {
        $db->Query('INSERT INTO bit_accounts (id,is_system,username,pass,email,avatar,reg_date,reputation,last_ip,last_active,last_login,rank_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)', [0, $isSystem ? 1 : 0, $username, $hashedPassword, $email, 'default.webp', date("Y-m-d H:i:s"), 0, ($_SERVER['REMOTE_ADDR'] ?? ''), date("Y-m-d H:i:s"), date("Y-m-d H:i:s"), $rankId]);
    }
}

?>