<?php

declare(strict_types=1);

use App\Classes\Database;
use App\Classes\Database\MySqlDriver;
use App\Classes\FloodControl;
use App\Classes\LoginThrottle;
use App\Classes\PasswordUtils;
use App\Classes\Permissions;
use App\Classes\Schema;
use App\Classes\Timezone;
use App\Forum\Controllers\AccountController;
use App\Classes\QrCode;
use App\Classes\Totp;
use App\Forum\Controllers\AddressBanController;
use App\Forum\Controllers\TwoFactorController;
use App\Forum\Controllers\AttachmentController;
use App\Forum\Controllers\AuditController;
use App\Forum\Controllers\BanController;
use App\Forum\Controllers\CategoryController;
use App\Forum\Controllers\ContentController;
use App\Forum\Controllers\ForumController;
use App\Forum\Controllers\ForumSubscriptionController;
use App\Forum\Controllers\LikeController;
use App\Forum\Controllers\MailController;
use App\Forum\Controllers\MemberContentController;
use App\Forum\Controllers\NotificationController;
use App\Forum\Controllers\PendingPostController;
use App\Forum\Controllers\PostController;
use App\Forum\Controllers\RankController;
use App\Forum\Controllers\RegistrationController;
use App\Forum\Controllers\ReportController;
use App\Forum\Controllers\SubForumController;
use App\Forum\Controllers\SubscriptionController;
use App\Forum\Controllers\ThemeController;
use App\Forum\Controllers\ThreadController;
use App\Forum\Controllers\ThreadReadController;

require_once dirname(__DIR__) . '/auto_loader.php';

$failed = 0;
$sqliteCleanupFiles = [];

function check(bool $condition, string $message): void
{
    global $failed;

    if ($condition)
    {
        echo 'ok - ' . $message . PHP_EOL;
        return;
    }

    $failed++;
    fwrite(STDERR, 'FAIL - ' . $message . PHP_EOL);
}

function registerSqliteCleanup(string $relativePath): string
{
    global $sqliteCleanupFiles;

    $fullPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relativePath);
    foreach ([$fullPath, $fullPath . '-wal', $fullPath . '-shm', $fullPath . '-journal'] as $file)
        $sqliteCleanupFiles[] = $file;

    return $fullPath;
}

function cleanupSqliteFiles(): void
{
    global $sqliteCleanupFiles;

    foreach (array_unique($sqliteCleanupFiles) as $file)
    {
        if (is_file($file))
            @unlink($file);
    }
}

function expectDatabaseException(callable $callback, string $message): void
{
    try
    {
        $callback();
        check(false, $message);
    }
    catch (\App\Classes\DatabaseException $e)
    {
        check(true, $message);
    }
    catch (Throwable $e)
    {
        check(false, $message . ' (got ' . get_class($e) . ': ' . $e->getMessage() . ')');
    }
}

function withMySqlTestDatabase(array $config, callable $callback): void
{
    $name = 'bb_flow_test_' . bin2hex(random_bytes(5));
    $admin = new MySqlDriver($config['host'], $config['user'], $config['pass']);

    try
    {
        $admin->Query('CREATE DATABASE ' . $name);
    }
    finally
    {
        $admin->Close();
    }

    $db = null;

    try
    {
        $db = Database::FromConfig([
            'driver' => 'mysql',
            'host' => $config['host'],
            'user' => $config['user'],
            'pass' => $config['pass'],
            'name' => $name,
        ]);
        $callback($db);
    }
    finally
    {
        if ($db instanceof Database)
        {
            try
            {
                $db->Close();
            }
            catch (Throwable $ignored)
            {
            }
        }

        $dropper = new MySqlDriver($config['host'], $config['user'], $config['pass']);

        try
        {
            $dropper->Query('DROP DATABASE IF EXISTS ' . $name);
        }
        catch (Throwable $ignored)
        {
        }
        finally
        {
            $dropper->Close();
        }
    }
}

function runPortableFlowSuite(string $label, Database $db): void
{
    $now = Timezone::StorageNow();

    check($db->LockClause() === ($label === 'mysql' ? ' FOR UPDATE' : ''), $label . ': LockClause matches driver');

    // Install/seed settings and core content.
    $db->Query(
        "INSERT INTO bit_settings
            (settings_key, forum_name, forum_description, forum_online, forum_online_msg, forum_theme, forum_locale, forum_timezone, forum_force_login, forum_credits)
            VALUES ('core', ?, ?, 1, ?, 'default', 'en', 'UTC', 0, 1)",
        'Flow Forum',
        'Flow forum description',
        'Back soon.'
    );
    $settings = $db->Query("SELECT * FROM bit_settings WHERE settings_key = 'core'")->FetchArray();
    check(($settings['forum_name'] ?? '') === 'Flow Forum', $label . ': settings row is seeded');

    CategoryController::Create($db, 'General', 'General talk', 'folder', 0);
    $category = $db->Query('SELECT id FROM bit_categories ORDER BY id ASC LIMIT 1')->FetchArray();
    $categoryId = (int) ($category['id'] ?? 0);
    check($categoryId > 0, $label . ': category create generates an id');

    ForumController::Create($db, $categoryId, 'General Forum', 'Forum description', 'megaphone', 0, false);
    $forum = $db->Query('SELECT id FROM bit_forums ORDER BY id ASC LIMIT 1')->FetchArray();
    $forumId = (int) ($forum['id'] ?? 0);
    check($forumId > 0, $label . ': forum create generates an id');

    SubForumController::Create($db, $forumId, 'Sub Forum', 'Sub forum description', false);
    $subforum = $db->Query('SELECT id FROM bit_subforums ORDER BY id ASC LIMIT 1')->FetchArray();
    $subforumId = (int) ($subforum['id'] ?? 0);
    check($subforumId > 0, $label . ': subforum create generates an id');

    RankController::Create($db, 'Admin', '{username}', Permissions::$All, 100);
    RankController::Create($db, 'User', '{username}', Permissions::VIEWING_FORUM | Permissions::CREATING_POSTS | Permissions::CREATING_THREADS, 10);
    RankController::Create($db, 'Banned', '{username}', 0, 0);
    $adminRankId = RankController::GetIDByName($db, 'Admin');
    $userRankId = RankController::GetIDByName($db, 'User');
    check($adminRankId > 0 && $userRankId > 0, $label . ': rank create and lookup work');

    AccountController::Create($db, 'flow_admin', PasswordUtils::GetHash('AdminPass1!'), 'flow_admin@example.test', $adminRankId);
    $adminId = (int) $db->LastInsertID();
    AccountController::Create($db, 'flow_user', PasswordUtils::GetHash('UserPass1!'), 'flow_user@example.test', $userRankId);
    $userId = (int) $db->LastInsertID();
    check($adminId > 0 && $userId > $adminId, $label . ': account create generates ids in order');

    $db->Query('UPDATE bit_accounts SET email_verified_at = ? WHERE id IN (?, ?)', $now, $adminId, $userId);
    $user = AccountController::GetAccountByLogin($db, 'flow_user');
    check(($user['username'] ?? '') === 'flow_user', $label . ': account lookup by username works');
    check(PasswordUtils::Verify('UserPass1!', (string) ($user['pass'] ?? '')), $label . ': stored password hash verifies');
    check(!PasswordUtils::Verify('WrongPass1!', (string) ($user['pass'] ?? '')), $label . ': wrong password does not verify');

    // Activation token flow.
    $token = MailController::IssueToken($db, $userId, MailController::PURPOSE_ACTIVATION, 3600);
    $foundToken = MailController::FindToken($db, $token, MailController::PURPOSE_ACTIVATION);
    check($token !== '' && !empty($foundToken), $label . ': activation token issue and find work');
    MailController::UseToken($db, (int) ($foundToken['id'] ?? 0));
    check(MailController::FindToken($db, $token, MailController::PURPOSE_ACTIVATION) === [], $label . ': used token cannot be reused');

    // Registration/login throttling metadata and writes.
    RegistrationController::RecordAttempt($db, '127.0.0.1');
    check(!RegistrationController::IsIpBlocked($db, '127.0.0.1', 5), $label . ': registration attempt is recorded without blocking');
    $throttle = new LoginThrottle($db, 'flow_user', '127.0.0.1');
    $throttle->RecordFailure(0);
    check(!$throttle->IsIpBlocked() && !$throttle->IsAccountBlocked($userId), $label . ': failed login attempt is recorded');
    $throttle->ClearFailures($userId);
    check(!$throttle->IsAccountBlocked($userId), $label . ': login failures can be cleared');

    // Flood control: one claim per actor and action until the delay passes.
    check(FloodControl::Claim($db, FloodControl::POST, 'user:1', 15) === 0, $label . ': first post is not delayed');
    $wait = FloodControl::Claim($db, FloodControl::POST, 'user:1', 15);
    check($wait >= 1 && $wait <= 15, $label . ': immediate second post reports the remaining time');
    check(FloodControl::Claim($db, FloodControl::POST, 'user:2', 15) === 0, $label . ': flood control is separate for each member');
    check(FloodControl::Claim($db, FloodControl::REPORT, 'user:1', 15) === 0, $label . ': flood control is separate for each action');
    check(FloodControl::Claim($db, FloodControl::POST, 'user:1', 0) === 0, $label . ': zero delay disables flood control');
    $db->Query('UPDATE bit_flood_control SET acted_at = ? WHERE actor_key = ?', Timezone::StorageTimestamp(time() - 10), 'user:1');
    $wait = FloodControl::Claim($db, FloodControl::POST, 'user:1', 15);
    check($wait >= 3 && $wait <= 5, $label . ': remaining time counts down');
    $db->Query('UPDATE bit_flood_control SET acted_at = ? WHERE actor_key = ?', Timezone::StorageTimestamp(time() - 16), 'user:1');
    check(FloodControl::Claim($db, FloodControl::POST, 'user:1', 15) === 0, $label . ': posting works again after the delay');
    check(FloodControl::Claim($db, FloodControl::POST, 'user:1', 15) > 0, $label . ': the next delay starts from the latest post');

    // Threads, replies, edits, history.
    $threadId = ThreadController::Create($db, $userId, 'Flow thread', 'Flow content', false, false, 0, $forumId, -1);
    $postId = PostController::Create($db, $userId, $threadId, 'First post');
    $secondPostId = PostController::Create($db, $userId, $threadId, 'Second post');
    check($threadId > 0 && $postId > 0 && $secondPostId > $postId, $label . ': thread and post create generate ids');

    $thread = $db->Query('SELECT * FROM bit_threads WHERE id = ? LIMIT 1', $threadId)->FetchArray();
    $post = $db->Query('SELECT * FROM bit_posts WHERE id = ? LIMIT 1', $postId)->FetchArray();
    check(($thread['thread_timestamp'] ?? '') === ($thread['thread_edited_timestamp'] ?? ''), $label . ': new thread timestamps match');
    check(($post['post_timestamp'] ?? '') === ($post['post_edited_timestamp'] ?? ''), $label . ': new post timestamps match');

    $db->Query('UPDATE bit_threads SET thread_edited_timestamp = ? WHERE id = ?', '2020-01-01 00:00:00', $threadId);
    $db->Query('UPDATE bit_posts SET post_edited_timestamp = ? WHERE id = ?', '2020-01-01 00:00:00', $postId);

    ContentController::UpdateThread($db, $threadId, $userId, 'Flow thread edited', 'Updated thread content', 0);
    ContentController::UpdatePost($db, $postId, $userId, 'Updated post content');

    $editedThread = $db->Query('SELECT thread_title, thread_content, thread_edited_timestamp FROM bit_threads WHERE id = ? LIMIT 1', $threadId)->FetchArray();
    $editedPost = $db->Query('SELECT post_content, post_edited_timestamp FROM bit_posts WHERE id = ? LIMIT 1', $postId)->FetchArray();
    check(($editedThread['thread_title'] ?? '') === 'Flow thread edited' && ($editedThread['thread_content'] ?? '') === 'Updated thread content', $label . ': thread edit updates content');
    check(($editedThread['thread_edited_timestamp'] ?? '2020-01-01 00:00:00') !== '2020-01-01 00:00:00', $label . ': thread edit writes edited timestamp explicitly');
    check(($editedPost['post_content'] ?? '') === 'Updated post content', $label . ': post edit updates content');
    check(($editedPost['post_edited_timestamp'] ?? '2020-01-01 00:00:00') !== '2020-01-01 00:00:00', $label . ': post edit writes edited timestamp explicitly');

    $history = $db->Query('SELECT COUNT(*) AS total FROM bit_thread_edits WHERE thread_id = ?', $threadId)->FetchArray();
    check((int) ($history['total'] ?? 0) === 1, $label . ': thread edit history is stored');
    $postHistory = $db->Query('SELECT COUNT(*) AS total FROM bit_post_edits WHERE post_id = ?', $postId)->FetchArray();
    check((int) ($postHistory['total'] ?? 0) === 1, $label . ': post edit history is stored');

    $editedThreadTimestamp = (string) ($editedThread['thread_edited_timestamp'] ?? '');
    $editedPostTimestamp = (string) ($editedPost['post_edited_timestamp'] ?? '');

    // Reactions must not implicitly rewrite edited timestamps.
    $reaction = LikeController::ToggleThreadReaction($db, $userId, $threadId, 'heart');
    check(!empty($reaction['liked']) && !empty($reaction['added']) && (int) $reaction['count'] === 1, $label . ': thread reaction can be added');
    $reaction = LikeController::ToggleThreadReaction($db, $userId, $threadId, 'heart');
    check(empty($reaction['liked']) && (int) $reaction['count'] === 0, $label . ': thread reaction can be toggled off');
    $reaction = LikeController::ToggleThreadReaction($db, $userId, $threadId, 'funny');
    check(!empty($reaction['liked']) && (int) $reaction['count'] === 1, $label . ': thread reaction can be changed');
    $reaction = LikeController::TogglePostReaction($db, $userId, $postId, 'sad');
    check(!empty($reaction['liked']) && (int) $reaction['count'] === 1, $label . ': post reaction can be added');

    $threadAfterReaction = $db->Query('SELECT thread_edited_timestamp FROM bit_threads WHERE id = ? LIMIT 1', $threadId)->FetchArray();
    $postAfterReaction = $db->Query('SELECT post_edited_timestamp FROM bit_posts WHERE id = ? LIMIT 1', $postId)->FetchArray();
    check(($threadAfterReaction['thread_edited_timestamp'] ?? '') === $editedThreadTimestamp, $label . ': thread reaction does not rewrite edited timestamp');
    check(($postAfterReaction['post_edited_timestamp'] ?? '') === $editedPostTimestamp, $label . ': post reaction does not rewrite edited timestamp');

    // Subscriptions and read positions (upsert helper).
    SubscriptionController::Subscribe($db, $userId, $threadId);
    SubscriptionController::Subscribe($db, $userId, $threadId);
    check(SubscriptionController::IsSubscribed($db, $userId, $threadId), $label . ': thread subscription upsert is idempotent');
    $subCount = $db->Query('SELECT COUNT(*) AS total FROM bit_thread_subscriptions WHERE user_id = ? AND thread_id = ?', $userId, $threadId)->FetchArray();
    check((int) ($subCount['total'] ?? 0) === 1, $label . ': duplicate thread subscription is ignored');

    ForumSubscriptionController::Watch($db, $userId, $forumId, -1);
    ForumSubscriptionController::Watch($db, $userId, $forumId, -1);
    check(ForumSubscriptionController::IsWatching($db, $userId, $forumId, -1), $label . ': forum watch upsert is idempotent');
    $watchCount = $db->Query('SELECT COUNT(*) AS total FROM bit_forum_subscriptions WHERE user_id = ? AND forum_id = ? AND subforum_id = ?', $userId, $forumId, -1)->FetchArray();
    check((int) ($watchCount['total'] ?? 0) === 1, $label . ': duplicate forum watch is ignored');

    ThreadReadController::MarkRead($db, $userId, $threadId, $postId);
    ThreadReadController::MarkRead($db, $userId, $threadId, $secondPostId);
    ThreadReadController::MarkRead($db, $userId, $threadId, $postId);
    $readRow = $db->Query('SELECT last_read_post_id, updated_at FROM bit_thread_reads WHERE user_id = ? AND thread_id = ? LIMIT 1', $userId, $threadId)->FetchArray();
    check((int) ($readRow['last_read_post_id'] ?? 0) === $secondPostId, $label . ': thread read upsert keeps the highest post id');
    $readData = ThreadReadController::GetReadData($db, $userId, [$threadId]);
    check(isset($readData[$threadId]) && (int) $readData[$threadId]['read_count'] === 2, $label . ': read data counts posts up to read position');

    // Notifications and attachment metadata.
    NotificationController::Create($db, $userId, $adminId, 'thread_reply', $threadId, $postId, 'Reply notice', '/thread/' . $threadId);
    check(NotificationController::CountUnread($db, $userId) === 1, $label . ': notification is created unread');
    $notifications = NotificationController::GetForUser($db, $userId, 0, 10);
    check(count($notifications) === 1 && (string) ($notifications[0]['message'] ?? '') === 'Reply notice', $label . ': notification list returns the item');
    NotificationController::MarkRead($db, (int) ($notifications[0]['id'] ?? 0), $userId);
    check(NotificationController::CountUnread($db, $userId) === 0, $label . ': notification can be marked read');

    $db->Query(
        'INSERT INTO bit_attachments (user_id, thread_id, post_id, original_name, stored_path, mime_type, extension, size_bytes) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
        $userId,
        $threadId,
        $postId,
        'flow.txt',
        'does-not-exist-flow.txt',
        'text/plain',
        'txt',
        5
    );
    $attachmentId = (int) $db->LastInsertID();
    check($attachmentId > 0, $label . ': attachment metadata row can be created');
    $attachments = AttachmentController::GetForContent($db, $threadId, $postId);
    check(count($attachments) === 1 && (int) ($attachments[0]['id'] ?? 0) === $attachmentId, $label . ': attachment metadata query works');
    AttachmentController::DeleteForContent($db, [$attachmentId], $threadId, $postId);
    check(AttachmentController::GetForContent($db, $threadId, $postId) === [], $label . ': attachment metadata can be deleted');

    // Reports and moderation.
    $reportId = ReportController::Create($db, $userId, $threadId, $postId, 'spam', 'Flow report details');
    check($reportId > 0, $label . ': report create generates an id');
    check(ReportController::CountOpen($db) === 1, $label . ': open report count works');
    $reports = ReportController::GetReports($db, 'open', 0, 10);
    check(count($reports) === 1 && (int) ($reports[0]['id'] ?? 0) === $reportId, $label . ': report list pagination works');
    ReportController::Resolve($db, $reportId, $adminId, 'resolved', 'Handled');
    $resolvedReport = ReportController::GetByID($db, $reportId);
    check(($resolvedReport['status'] ?? '') === 'resolved' && !empty($resolvedReport['resolved_at']), $label . ': report resolve stores status and UTC timestamp');
    check(ReportController::CountOpen($db) === 0, $label . ': resolved report leaves open count');

    // Admin lists and audit log pagination.
    $adminUsersPage1 = AccountController::GetAdminUsers($db, '', 0, 0, 1);
    $adminUsersPage2 = AccountController::GetAdminUsers($db, '', 0, 1, 1);
    check(count($adminUsersPage1) === 1 && count($adminUsersPage2) === 1, $label . ': admin user pagination works');
    check((int) ($adminUsersPage1[0]['id'] ?? 0) !== (int) ($adminUsersPage2[0]['id'] ?? 0), $label . ': admin user offset returns the next row');
    $onlineUsers = AccountController::GetOnline($db, 0, 10);
    check(count($onlineUsers) >= 2, $label . ': online users query works');

    AuditController::Log($db, 'settings.update', 'Details one', 'settings', 0);
    AuditController::Log($db, 'user.ban', 'Details two', 'user', $userId);
    $auditPage1 = AuditController::GetPage($db, '', '', 0, 1);
    $auditPage2 = AuditController::GetPage($db, '', '', 1, 1);
    check(count($auditPage1) === 1 && count($auditPage2) === 1, $label . ': audit pagination works');
    check((int) ($auditPage1[0]['id'] ?? 0) !== (int) ($auditPage2[0]['id'] ?? 0), $label . ': audit offset returns the next row');
    check(AuditController::Count($db, 'settings.update', '') === 1, $label . ': audit filter count works');

    $banId = BanController::Create($db, $userId, $adminId, 'Flow temporary ban', 7);
    check($banId > 0, $label . ': ban create generates an id');
    check(BanController::HasActive($db, $userId), $label . ': active ban is found');
    check(BanController::Count($db, 'active') === 1, $label . ': active ban count works');
    $banPage = BanController::GetPage($db, 'active', 0, 10);
    check(count($banPage) === 1 && (int) ($banPage[0]['id'] ?? 0) === $banId, $label . ': ban list pagination works');
    $banRow = BanController::GetByID($db, $banId);
    check(BanController::Status($banRow) === 'active', $label . ': ban status computes active');
    BanController::Lift($db, $banId, $adminId);
    check(!BanController::HasActive($db, $userId), $label . ': lifted ban is no longer active');
    check(BanController::Count($db, 'lifted') === 1, $label . ': lifted ban count works');

    $expiredBanId = BanController::Create($db, $userId, $adminId, 'Flow expired ban', 1);
    $db->Query('UPDATE bit_user_bans SET expires_at = ? WHERE id = ?', '2020-01-01 00:00:00', $expiredBanId);
    check(!BanController::HasActive($db, $userId), $label . ': expired ban is not active');
    check(BanController::Count($db, 'expired') === 1, $label . ': expired ban count works');
    $expiredRow = BanController::GetByID($db, $expiredBanId);
    check(BanController::Status($expiredRow) === 'expired', $label . ': ban status computes expired');
    check(BanController::ExpiryLabel((string) ($expiredRow['expires_at'] ?? '')) !== '', $label . ': ban expiry label renders');

    // Two-factor authentication: RFC 6238 vectors, clock drift, replays, and backup codes.
    $rfcSecret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
    $vectors = [59 => '287082', 1111111109 => '081804', 1234567890 => '005924', 20000000000 => '353130'];
    $rfcCodes = array_map(static fn(int $time): string => Totp::CodeAt($rfcSecret, intdiv($time, Totp::STEP)), array_keys($vectors));
    check($rfcCodes === array_values($vectors), $label . ': one-time codes match the RFC 6238 vectors');
    $drift = array_map(static fn(int $offset): bool => Totp::Match($rfcSecret, '081804', 0, 1111111109 + $offset) !== null, [-90, 0, 30, 90]);
    check($drift === [false, true, true, false], $label . ': one-time codes allow one step of clock drift');

    $secret = Totp::GenerateSecret();
    $step = intdiv(time(), Totp::STEP);
    $backupCodes = TwoFactorController::Enable($db, $userId, $secret, $step - 1);
    check(TwoFactorController::IsEnabled($db, $userId) && count(array_unique($backupCodes)) === TwoFactorController::BACKUP_CODES, $label . ': two-factor authentication is stored with its backup codes');
    check(!TwoFactorController::Verify($db, $userId, Totp::CodeAt($secret, $step - 1)), $label . ': the setup code cannot be used again');
    $code = Totp::CodeAt($secret, $step);
    check(TwoFactorController::Verify($db, $userId, $code) && !TwoFactorController::Verify($db, $userId, $code), $label . ': a one-time code works once');
    check(TwoFactorController::Verify($db, $userId, ' ' . strtoupper($backupCodes[0])) && !TwoFactorController::Verify($db, $userId, $backupCodes[0])
        && TwoFactorController::RemainingCodes($db, $userId) === TwoFactorController::BACKUP_CODES - 1, $label . ': a backup code works once');
    $newCodes = TwoFactorController::RegenerateCodes($db, $userId);
    check(!TwoFactorController::Verify($db, $userId, $backupCodes[1]) && TwoFactorController::Verify($db, $userId, $newCodes[0]), $label . ': new backup codes replace the old ones');
    check(TwoFactorController::Disable($db, $userId) && !TwoFactorController::Disable($db, $userId)
        && TwoFactorController::RemainingCodes($db, $userId) === 0 && !TwoFactorController::Verify($db, $userId, $newCodes[1]), $label . ': turning it off removes the backup codes');

    // QR codes, compared with the output of an independent encoder.
    $qrHash = static fn(string $text, int $mask): string => hash('sha256', implode('', array_map(static fn(array $row): string => implode('', array_map('intval', $row)), QrCode::Matrix($text, $mask))));
    check($qrHash('otpauth://totp/BitBoard:member', 3) === '78cd9b8ed97c75511a2d203f7cbb87dd23d9dc45f70f607e22e06d2e33a1b250'
        && $qrHash(str_repeat('BitBoard ', 30), 5) === 'dcae03a27ce7de3747992eeaff14447c1d8bd9c288c68b3e293e6a4d99e4586b', $label . ': QR codes match the reference encoder');

    // IP and email bans.
    $parsed = array_map(static fn(string $value): ?string => AddressBanController::Parse($value)['value'] ?? null, [
        ' Bad@Example.Test ', '203.0.113.77/24', '203.0.113.7', '2001:DB8::1/32', '::ffff:10.0.0.1', '10.0.0.0/8', '203.0.113.7/32',
    ]);
    check($parsed === ['bad@example.test', '203.0.113.0/24', '203.0.113.7', '2001:db8::/32', '10.0.0.1', '10.0.0.0/8', '203.0.113.7'], $label . ': ban addresses are normalized');

    foreach (['', 'nonsense', 'a@', '10.0.0.0/7', '0.0.0.0/0', '10.0.0.1/33', '10.0.0.1/', '10.0.0.1/8/8', '2000::/3', '::/16', '::/0', '2001:db8::/129', '10.0.0.1/-1'] as $invalid)
        check(AddressBanController::Parse($invalid) === null, $label . ': ban address "' . $invalid . '" is rejected');

    $rangeBan = AddressBanController::Create($db, AddressBanController::Parse('203.0.113.0/24'), $adminId, 'Range reason', 7);
    AddressBanController::Create($db, AddressBanController::Parse('2001:db8::/33'), $adminId, 'IPv6 reason', 0);
    $emailBan = AddressBanController::Create($db, AddressBanController::Parse('Bad@example.test'), $adminId, 'Email reason', 0);
    $matches = array_map(static fn(string $ip): bool => !empty(AddressBanController::FindForIp($db, $ip)), [
        '203.0.113.0', '203.0.113.255', '::ffff:203.0.113.9', '203.0.112.255', '203.0.114.0', '2001:db8:7fff::1', '2001:db8:8000::1', 'invalid',
    ]);
    check($matches === [true, true, true, false, false, true, false, false], $label . ': IP bans match exactly their range');
    check(!empty(AddressBanController::FindForEmail($db, 'BAD@Example.test')) && empty(AddressBanController::FindForEmail($db, 'good@example.test')), $label . ': email bans ignore letter case');
    check(AddressBanController::HasActive($db, AddressBanController::Parse('203.0.113.5/24')), $label . ': duplicate address ban is detected');

    $member = ['permissions' => 0, 'email' => 'bad@example.test'];
    check(str_contains((string) AddressBanController::LoginBlock($db, $member, '203.0.113.9'), 'Range reason'), $label . ': IP ban blocks login with its reason');
    check(str_contains((string) AddressBanController::LoginBlock($db, $member, '192.0.2.1'), 'Email reason'), $label . ': email ban blocks login with its reason');
    check(AddressBanController::LoginBlock($db, ['permissions' => App\Classes\Permissions::ADMIN_PANEL_ACCESS] + $member, '203.0.113.9') === null, $label . ': address bans do not lock staff out');

    AddressBanController::Lift($db, $rangeBan, $adminId);
    $db->Query('UPDATE bit_address_bans SET expires_at = ? WHERE id = ?', '2020-01-01 00:00:00', $emailBan);
    check(AddressBanController::LoginBlock($db, $member, '203.0.113.9') === null, $label . ': lifted and expired address bans stop blocking');
    check([AddressBanController::Count($db, 'all'), AddressBanController::Count($db, 'active'), AddressBanController::Count($db, 'expired'), AddressBanController::Count($db, 'lifted')] === [3, 1, 1, 1], $label . ': address ban counts work');
    check(count(AddressBanController::GetPage($db, 'all', 1, 1)) === 1, $label . ': address ban list pagination works');

    // First-post approval: held content is published only once and only after approval.
    RankController::Create($db, 'Approval rank', '{username}', Permissions::CREATING_POSTS, 1, 2);
    $approvalRankID = RankController::GetIDByName($db, 'Approval rank');
    AccountController::Create($db, 'approvaluser', PasswordUtils::GetHash('Approval1!'), 'approval@example.test', $approvalRankID);
    $approvalUserID = (int) $db->LastInsertID();
    $approvalForumID = (int) $db->Query('SELECT forum_id FROM bit_threads WHERE id = ?', $threadId)->FetchArray()['forum_id'];
    $hold = static fn(int $target, string $title = ''): array => PendingPostController::GetByID($db, PendingPostController::Create(
        $db, $approvalUserID, $target, $approvalForumID, -1, 0, $title, 'Held', '<p>Held</p>'
    ));
    check(PendingPostController::IsRequired($db, $approvalUserID), $label . ': new members of a rank with approval are held');
    $heldThread = $hold(0, 'Held thread');
    $heldReply = $hold($threadId);
    check(PendingPostController::CountForUser($db, $approvalUserID) === 2 && !PendingPostController::IsReply($heldThread) && PendingPostController::IsReply($heldReply), $label . ': held posts are stored');
    $approved = PendingPostController::Approve($db, $heldThread, $approvalUserID);
    $approvedThread = $db->Query('SELECT user_id, thread_title FROM bit_threads WHERE id = ?', (int) ($approved['thread_id'] ?? 0))->FetchArray();
    check((int) ($approvedThread['user_id'] ?? 0) === $approvalUserID && $approvedThread['thread_title'] === 'Held thread', $label . ': an approved thread belongs to its author');
    check(PendingPostController::Approve($db, $heldThread, $approvalUserID) === null && !PendingPostController::Reject($db, $heldThread, $approvalUserID, ''), $label . ': a handled post cannot be decided twice');
    check(PendingPostController::IsRequired($db, $approvalUserID), $label . ': approval continues below the rank limit');
    $approvedReply = PendingPostController::Approve($db, $heldReply, $approvalUserID);
    check(($approvedReply['post_id'] ?? 0) > 0 && !PendingPostController::IsRequired($db, $approvalUserID), $label . ': approval ends once enough posts are published');
    $hold((int) $approved['thread_id']);
    ContentController::DeleteThread($db, (int) $approved['thread_id']);
    check(PendingPostController::Count($db) === 0, $label . ': deleting a thread drops its held replies');
    ContentController::DeletePost($db, (int) $approvedReply['post_id']);
    $orphan = $hold(999999);
    check(!PendingPostController::HasTarget($orphan) && PendingPostController::Reject($db, $orphan, $approvalUserID, 'Gone'), $label . ': a held reply without a thread can only be rejected');
    $hold(0, 'Left behind');
    $db->Query('DELETE FROM bit_accounts WHERE id = ?', $approvalUserID);
    check(PendingPostController::Count($db) === 0, $label . ': deleting an account drops its held posts');

    // Settings and theme resolution.
    $db->Query("UPDATE bit_settings SET forum_name = ?, forum_description = ? WHERE settings_key = 'core'", 'Flow Forum Updated', 'Updated description');
    $updatedSettings = $db->Query("SELECT forum_name, forum_description FROM bit_settings WHERE settings_key = 'core'")->FetchArray();
    check(($updatedSettings['forum_name'] ?? '') === 'Flow Forum Updated', $label . ': settings update works');
    check(ThemeController::ActiveTheme($db) === 'default', $label . ': active theme resolves from settings');
    check(ThemeController::ResolveTheme($db, 'default') === 'default', $label . ': theme resolution returns default');
    check(ThemeController::ListThemes($db) !== [], $label . ': theme list is available');

    // Moderation flags and thread read state.
    ThreadController::SetPinned($db, $threadId, true);
    ThreadController::SetClosed($db, $threadId, true);
    $moderatedThread = $db->Query('SELECT is_pinned, is_closed, thread_edited_timestamp FROM bit_threads WHERE id = ? LIMIT 1', $threadId)->FetchArray();
    check((int) ($moderatedThread['is_pinned'] ?? 0) === 1 && (int) ($moderatedThread['is_closed'] ?? 0) === 1, $label . ': thread pin and lock flags update');
    check(($moderatedThread['thread_edited_timestamp'] ?? '') === $editedThreadTimestamp, $label . ': moderation flags do not rewrite edited timestamp');

    ThreadController::Move($db, $threadId, $forumId, $subforumId);
    $movedThread = $db->Query('SELECT subforum_id FROM bit_threads WHERE id = ? LIMIT 1', $threadId)->FetchArray();
    check((int) ($movedThread['subforum_id'] ?? 0) === $subforumId, $label . ': thread move updates subforum');

    // Thread list pagination (LIMIT ? OFFSET ?).
    $threadsPage1 = ThreadController::GetThreads($db, $forumId, -1, 0, 1);
    check(count($threadsPage1) <= 1, $label . ': thread list pagination accepts offset and limit');

    // Full thread and post lists of one member.
    AccountController::Create($db, 'flow_writer', PasswordUtils::GetHash('WriterPass1!'), 'flow_writer@example.test', $userRankId);
    $writerId = (int) $db->LastInsertID();
    $writerThreadId = ThreadController::Create($db, $writerId, 'Writer thread', 'Writer content', false, false, 0, $forumId, -1);
    $writerPosts = [];
    for ($i = 0; $i <= PostController::POSTS_PER_PAGE; $i++)
        $writerPosts[] = PostController::Create($db, $writerId, $writerThreadId, 'Writer post ' . $i);

    ForumController::Create($db, $categoryId, 'Locked Forum', 'Locked description', 'lock', 1, true);
    $lockedForum = $db->Query('SELECT id FROM bit_forums WHERE is_locked = 1 ORDER BY id DESC LIMIT 1')->FetchArray();
    $lockedThreadId = ThreadController::Create($db, $writerId, 'Locked thread', 'Locked content', false, false, 0, (int) ($lockedForum['id'] ?? 0), -1);
    PostController::Create($db, $writerId, $lockedThreadId, 'Locked post');

    $total = count($writerPosts);
    check(MemberContentController::CountThreads($db, $writerId, false) === 1, $label . ': member thread count hides locked forums');
    check(MemberContentController::CountThreads($db, $writerId, true) === 2, $label . ': member thread count includes locked forums for staff');
    check(MemberContentController::CountPosts($db, $writerId, false) === $total, $label . ': member post count hides locked forums');
    check(MemberContentController::CountPosts($db, $writerId, true) === $total + 1, $label . ': member post count includes locked forums for staff');
    check(array_column(MemberContentController::GetThreads($db, $writerId, false, 0, 10), 'thread_title') === ['Writer thread'], $label . ': member thread list hides locked forums');
    $listed = MemberContentController::GetPosts($db, $writerId, false, 0, 3);
    $rest = MemberContentController::GetPosts($db, $writerId, false, 3, 100);
    check(array_map('intval', array_column(array_merge($listed, $rest), 'id')) === array_reverse($writerPosts), $label . ': member post pages list every post once, newest first');
    check($listed[0]['thread_page'] === 2 && end($rest)['thread_page'] === 1, $label . ': member posts know their page in the thread');

    // Account anonymization recalculation and correlated updates.
    AccountController::Create($db, 'flow_author', PasswordUtils::GetHash('AuthorPass1!'), 'flow_author@example.test', $userRankId);
    $authorId = (int) $db->LastInsertID();
    $db->Query('UPDATE bit_accounts SET email_verified_at = ? WHERE id = ?', Timezone::StorageNow(), $authorId);
    $authorThreadId = ThreadController::Create($db, $authorId, 'Author thread', 'Author content', false, false, 0, $forumId, -1);
    $authorPostId = PostController::Create($db, $authorId, $authorThreadId, 'Author post content');
    LikeController::ToggleThreadReaction($db, $adminId, $authorThreadId, 'heart');
    LikeController::TogglePostReaction($db, $adminId, $authorPostId, 'funny');

    AccountController::DeleteAndAnonymize($db, $authorId);
    check(AccountController::GetWithRank($db, $authorId) === [], $label . ': deleted account is removed');

    $deletedSystem = $db->Query("SELECT id, is_system FROM bit_accounts WHERE is_system = 1 AND username LIKE 'Deleted user%' ORDER BY id DESC LIMIT 1")->FetchArray();
    $deletedSystemId = (int) ($deletedSystem['id'] ?? 0);
    check($deletedSystemId > 0 && (int) ($deletedSystem['is_system'] ?? 0) === 1, $label . ': deleted user placeholder account is created');

    $ownedThread = $db->Query('SELECT user_id, thread_likes FROM bit_threads WHERE id = ? LIMIT 1', $authorThreadId)->FetchArray();
    $ownedPost = $db->Query('SELECT user_id, post_likes FROM bit_posts WHERE id = ? LIMIT 1', $authorPostId)->FetchArray();
    check((int) ($ownedThread['user_id'] ?? 0) === $deletedSystemId, $label . ': authored thread is reassigned to system account');
    check((int) ($ownedPost['user_id'] ?? 0) === $deletedSystemId, $label . ': authored post is reassigned to system account');
    check((int) ($ownedThread['thread_likes'] ?? 0) === 1 && (int) ($ownedPost['post_likes'] ?? 0) === 1, $label . ': reaction counts are recalculated after account anonymization');

    // Post and thread deletion flows.
    ContentController::DeletePost($db, $secondPostId);
    $deletedPost = $db->Query('SELECT id FROM bit_posts WHERE id = ? LIMIT 1', $secondPostId)->FetchArray();
    check($deletedPost === [], $label . ': post delete removes the post');

    $deleteThreadId = ThreadController::Create($db, $userId, 'Thread to delete', 'Delete content', false, false, 0, $forumId, -1);
    PostController::Create($db, $userId, $deleteThreadId, 'Post to delete');
    ContentController::DeleteThread($db, $deleteThreadId);
    $deletedThread = $db->Query('SELECT id FROM bit_threads WHERE id = ? LIMIT 1', $deleteThreadId)->FetchArray();
    $orphanPosts = $db->Query('SELECT COUNT(*) AS total FROM bit_posts WHERE thread_id = ?', $deleteThreadId)->FetchArray();
    check($deletedThread === [] && (int) ($orphanPosts['total'] ?? 0) === 0, $label . ': thread delete removes thread and posts');

    // Query count tracking.
    $beforeCount = $db->query_count;
    $db->Query('SELECT 1 AS value')->FetchArray();
    check($db->query_count === $beforeCount + 1, $label . ': query_count increments per successful query');
}

try
{
    require dirname(__DIR__) . '/app/config.php';
    check(isset($config) && is_array($config), 'app config is available');

    withMySqlTestDatabase($config, static function (Database $db): void {
        Schema::CreateCurrentSchema($db);
        runPortableFlowSuite('mysql', $db);
    });

    $suffix = bin2hex(random_bytes(4));
    $relativePath = 'app/storage/bb_flow_test_' . $suffix . '.sqlite';
    $fullPath = registerSqliteCleanup($relativePath);
    $sqlite = Database::FromConfig(['driver' => 'sqlite', 'path' => $relativePath]);

    try
    {
        Schema::CreateCurrentSchema($sqlite);
        runPortableFlowSuite('sqlite', $sqlite);
    }
    finally
    {
        try
        {
            $sqlite->Close();
        }
        catch (Throwable $ignored)
        {
        }

        foreach ([$fullPath, $fullPath . '-wal', $fullPath . '-shm', $fullPath . '-journal'] as $file)
        {
            if (is_file($file))
                @unlink($file);
        }
    }
}
finally
{
    cleanupSqliteFiles();
}

if ($failed > 0)
{
    fwrite(STDERR, $failed . ' test(s) failed.' . PHP_EOL);
    exit(1);
}

echo PHP_EOL . 'All portable flow tests passed.' . PHP_EOL;
exit(0);
