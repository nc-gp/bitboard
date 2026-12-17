<?php

declare(strict_types=1);

namespace App\Forum\Controllers;

use Throwable;

use App\Classes\Database;
use App\Classes\Timezone;
use App\Classes\Schema;

/**
 * Thread subscription storage and reply notifications.
 */
class SubscriptionController
{
    public static function CreateTable(Database $db): void
    {
        Schema::CreateTable($db, 'bit_thread_subscriptions');
    }

    public static function IsSubscribed(Database $db, int $userID, int $threadID): bool
    {
        $row = $db->Query('SELECT id FROM bit_thread_subscriptions
            WHERE user_id = ? AND thread_id = ? LIMIT 1', $userID, $threadID)->FetchArray();

        return !empty($row);
    }

    public static function Subscribe(Database $db, int $userID, int $threadID): void
    {
        $db->Query('INSERT INTO bit_thread_subscriptions (user_id, thread_id, created_at)
            VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE created_at = created_at',
            $userID, $threadID, Timezone::StorageNow());
    }

    public static function Unsubscribe(Database $db, int $userID, int $threadID): void
    {
        $db->Query('DELETE FROM bit_thread_subscriptions
            WHERE user_id = ? AND thread_id = ?', $userID, $threadID);
    }

    /**
     * Notify every subscriber of a new reply except the author.
     */
    public static function NotifySubscribers(
        Database $db,
        int $threadID,
        int $postID,
        int $actorID,
        string $actorName,
        string $threadTitle,
        string $url
    ): void
    {
        try
        {
            $rows = $db->Query('SELECT user_id FROM bit_thread_subscriptions
                WHERE thread_id = ? AND user_id <> ?', $threadID, $actorID)->FetchAll();

            foreach ($rows as $row)
            {
                NotificationController::NotifyThreadReply(
                    $db,
                    (int) $row['user_id'],
                    $actorID,
                    $actorName,
                    $threadID,
                    $postID,
                    $threadTitle,
                    $url
                );
            }
        }
        catch (Throwable $e)
        {
            // Replies must keep working even when notifications fail.
            error_log('BitBoard subscription notification failed: ' . $e->getMessage());
        }
    }
}

?>
