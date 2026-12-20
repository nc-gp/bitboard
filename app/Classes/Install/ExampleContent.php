<?php

declare(strict_types=1);

namespace App\Classes\Install;

use App\Classes\Database;
use App\Classes\PasswordUtils;
use App\Classes\Timezone;
use App\Forum\Controllers\AccountController;
use App\Forum\Controllers\CategoryController;
use App\Forum\Controllers\ForumController;
use App\Forum\Controllers\PostController;
use App\Forum\Controllers\RankController;
use App\Forum\Controllers\SubForumController;
use App\Forum\Controllers\ThreadController;
use RuntimeException;

/**
 * Seeds example boards, member accounts, threads, and replies on a fresh installation.
 */
final class ExampleContent
{
    /**
     * Add example categories, forums, and a subforum after the installer's
     * required Global/Welcomes board.
     */
    public static function SeedBoards(Database $db): void
    {
        if (self::FindID($db, 'SELECT id FROM bit_categories WHERE category_name = ? LIMIT 1', 'Community') <= 0)
            CategoryController::Create($db, 'Community', 'Off-topic conversations and introductions.', 'users', 2);

        $communityID = self::RequireID(
            $db,
            'SELECT id FROM bit_categories WHERE category_name = ? LIMIT 1',
            'Community',
            'Community category'
        );

        $forums = [
            [1, 'General Discussion', 'Talk about anything and everything.', 'messages', 2],
            [1, 'Feedback & Support', 'Questions, bug reports, and suggestions for the forum.', 'help-circle', 3],
            [$communityID, 'Off Topic', 'Relaxed conversations about hobbies, tech, and life.', 'coffee', 1],
        ];

        foreach ($forums as [$categoryID, $name, $description, $icon, $position])
        {
            if (self::FindID($db, 'SELECT id FROM bit_forums WHERE forum_name = ? LIMIT 1', $name) <= 0)
                ForumController::Create($db, $categoryID, $name, $description, $icon, $position);
        }

        $supportID = self::RequireID(
            $db,
            'SELECT id FROM bit_forums WHERE forum_name = ? LIMIT 1',
            'Feedback & Support',
            'Feedback & Support forum'
        );

        if (self::FindID($db, 'SELECT id FROM bit_subforums WHERE subforum_name = ? LIMIT 1', 'Bug Reports') <= 0)
            SubForumController::Create($db, $supportID, 'Bug Reports', 'Report broken things so we can fix them.', false);
    }

    /**
     * Create example member accounts for mentions, profiles, and hover cards.
     *
     * Passwords are random and never displayed, so the accounts cannot be
     * signed into with known credentials.
     *
     * @return array<string, int> Username to account ID.
     */
    public static function SeedMembers(Database $db): array
    {
        $rankID = RankController::GetIDByName($db, 'User');

        if ($rankID <= 0)
            throw new RuntimeException('The built-in User rank could not be found.');

        $members = [
            'alice' => [
                'email' => 'alice@example.test',
                'bio' => 'Front-end tinkerer who likes clean themes, tidy notes, and good coffee.',
                'reputation' => 42,
                'joined_days_ago' => 90,
                'active_seconds_ago' => 0,
            ],
            'bruno' => [
                'email' => 'bruno@example.test',
                'bio' => 'Backend developer, home-lab builder, and note-taking enthusiast.',
                'reputation' => 31,
                'joined_days_ago' => 60,
                'active_seconds_ago' => 120,
            ],
            'casey' => [
                'email' => 'casey@example.test',
                'bio' => 'Community moderator at heart and an avid reader.',
                'reputation' => 18,
                'joined_days_ago' => 30,
                'active_seconds_ago' => 14400,
            ],
            'daria' => [
                'email' => 'daria@example.test',
                'bio' => 'QA tester who enjoys finding edge cases and sharing helpful tips.',
                'reputation' => 9,
                'joined_days_ago' => 10,
                'active_seconds_ago' => 172800,
            ],
        ];

        $ids = [];

        foreach ($members as $username => $member)
        {
            $row = $db->Query('SELECT id FROM bit_accounts WHERE username = ? LIMIT 1', $username)->FetchArray();
            $userID = (int) ($row['id'] ?? 0);

            if ($userID <= 0)
            {
                AccountController::Create(
                    $db,
                    $username,
                    PasswordUtils::GetHash(bin2hex(random_bytes(16))),
                    $member['email'],
                    $rankID
                );
                $userID = (int) $db->LastInsertID();
            }

            $db->Query('UPDATE bit_accounts
                SET email_verified_at = ?, bio = ?, reputation = ?, reg_date = ?, last_active = ?, last_login = ?
                WHERE id = ?',
                Timezone::StorageNow(),
                $member['bio'],
                $member['reputation'],
                Timezone::StorageNow('-' . $member['joined_days_ago'] . ' days'),
                Timezone::StorageNow('-' . $member['active_seconds_ago'] . ' seconds'),
                Timezone::StorageNow('-' . $member['active_seconds_ago'] . ' seconds'),
                $userID
            );

            $ids[$username] = $userID;
        }

        return $ids;
    }

    /**
     * Add example threads and replies authored by the first administrator and example members.
     *
     * @param array<string, int> $members Optional username-to-ID map from SeedMembers().
     */
    public static function SeedPosts(Database $db, int $authorID, array $members = []): void
    {
        if ($members === [])
            $members = self::SeedMembers($db);

        $memberIDs = [];

        foreach (['alice', 'bruno', 'casey', 'daria'] as $username)
        {
            $userID = (int) ($members[$username] ?? 0);

            if ($userID <= 0)
                throw new RuntimeException('The example member "' . $username . '" could not be found.');

            $memberIDs[$username] = $userID;
        }
        $generalID = self::RequireID(
            $db,
            'SELECT id FROM bit_forums WHERE forum_name = ? LIMIT 1',
            'General Discussion',
            'General Discussion forum'
        );
        $supportID = self::RequireID(
            $db,
            'SELECT id FROM bit_forums WHERE forum_name = ? LIMIT 1',
            'Feedback & Support',
            'Feedback & Support forum'
        );
        $offTopicID = self::RequireID(
            $db,
            'SELECT id FROM bit_forums WHERE forum_name = ? LIMIT 1',
            'Off Topic',
            'Off Topic forum'
        );
        $bugsID = self::RequireID(
            $db,
            'SELECT id FROM bit_subforums WHERE subforum_name = ? LIMIT 1',
            'Bug Reports',
            'Bug Reports subforum'
        );

        $threadID = ThreadController::Create(
            $db,
            $authorID,
            'What are you working on this week?',
            '<p>This is an example discussion thread created by the installer. Share a small project, a hobby, or something you learned recently.</p><p>Try replying, editing, quoting, or reacting to explore BitBoard.</p>',
            false,
            false,
            0,
            $generalID
        );
        PostController::Create($db, $authorID, $threadID, '<p>I have been tidying up my desk and trying a new note-taking setup. What about you?</p>');
        PostController::Create($db, $authorID, $threadID, '<p>This is another example reply so you can see how a conversation looks on the thread page.</p>');
        PostController::Create($db, $memberIDs['alice'], $threadID, '<p>I have been trying a new note-taking setup and cleaning up my desk. What are you working on, @bruno?</p>');
        PostController::Create($db, $memberIDs['bruno'], $threadID, '<p>Mostly PHP and a small home-lab dashboard. Thanks for asking, @alice! @casey, have you tried the new editor preview yet?</p>');

        $threadID = ThreadController::Create(
            $db,
            $authorID,
            'Forum tips and tricks',
            '<p>Here are a few things you can try on your new forum:</p><ul><li>Create categories, forums, and subforums in the admin panel.</li><li>Write a thread or reply with the Markdown editor and live preview.</li><li>Subscribe to threads and mention members with <strong>@username</strong>.</li></ul><p>Use this thread to test editing, quoting, reactions, and moderation tools.</p>',
            false,
            true,
            0,
            $supportID
        );
        PostController::Create($db, $authorID, $threadID, '<p>Try pinning or locking a thread from the moderation controls to see how staff tools work.</p>');

        $threadID = ThreadController::Create(
            $db,
            $authorID,
            'How do I customize my forum?',
            '<p>This is an example question thread in Feedback &amp; Support. Start with Admin → Settings to change the forum name, description, timezone, and theme.</p>',
            false,
            false,
            0,
            $supportID
        );
        PostController::Create($db, $authorID, $threadID, '<p>You can also manage categories, forums, ranks, themes, and mods from the admin panel. The exact admin URL is the path you chose in installer step 5.</p>');

        $threadID = ThreadController::Create(
            $db,
            $authorID,
            'Introduce yourself',
            '<p>Welcome to the community! Tell us a little about yourself, your interests, or what you would like to see on this forum.</p>',
            false,
            false,
            0,
            $offTopicID
        );
        PostController::Create($db, $authorID, $threadID, '<p>This example reply shows how a conversation looks in an off-topic forum.</p>');

        $threadID = ThreadController::Create(
            $db,
            $authorID,
            'Example bug report template',
            '<p>Use this thread as a template when reporting an issue. Include the page URL, what you expected to happen, and what actually happened.</p><ul><li><strong>Steps to reproduce:</strong> ...</li><li><strong>Expected result:</strong> ...</li><li><strong>Actual result:</strong> ...</li></ul>',
            false,
            false,
            0,
            $supportID,
            $bugsID
        );
        PostController::Create($db, $authorID, $threadID, '<p>This subforum exists to demonstrate nested forums. Replies here work the same way as in top-level forums.</p>');

        $threadID = ThreadController::Create(
            $db,
            $memberIDs['alice'],
            'Which tools do you use every day?',
            '<p>I am always looking for useful tools. @bruno mentioned a note-taking setup, and I am curious what everyone else reaches for first. Share a favorite app, shortcut, or workflow.</p>',
            false,
            false,
            0,
            $generalID
        );
        PostController::Create($db, $memberIDs['bruno'], $threadID, '<p>I use a plain text editor and a small terminal dashboard. @alice, your editor setup sounds interesting too.</p>');
        PostController::Create($db, $memberIDs['casey'], $threadID, '<p>A paper notebook for planning and a Markdown file for everything else. @bruno and @alice, do you keep separate notes for work and hobbies?</p>');

        $threadID = ThreadController::Create(
            $db,
            $memberIDs['bruno'],
            'How do you organize your notes?',
            '<p>I am trying to keep project notes and ideas in one place. @alice suggested a new note-taking setup; how do you keep yours organized?</p>',
            false,
            false,
            0,
            $generalID
        );
        PostController::Create($db, $memberIDs['alice'], $threadID, '<p>I use one folder per project and a single inbox file for quick thoughts. @bruno, keep it simple and review it weekly.</p>');
        PostController::Create($db, $memberIDs['daria'], $threadID, '<p>I like short daily notes with tags. @alice and @bruno, that makes it easy to find things later.</p>');

        $threadID = ThreadController::Create(
            $db,
            $memberIDs['casey'],
            'Weekend reading or watching?',
            '<p>What is everyone enjoying this weekend? I just finished a short mystery novel and need another recommendation. @daria, you always have good suggestions.</p>',
            false,
            false,
            0,
            $offTopicID
        );
        PostController::Create($db, $memberIDs['daria'], $threadID, '<p>Try a cozy detective series or a documentary about deep-sea life. @casey, let me know what you pick!</p>');
        PostController::Create($db, $memberIDs['alice'], $threadID, '<p>I am watching a documentary series about space. @casey and @daria, I can share the title later.</p>');

        $threadID = ThreadController::Create(
            $db,
            $memberIDs['daria'],
            'How do I update my profile?',
            '<p>I found the account settings page and changed my timezone, but I am not sure where to edit my bio or avatar. @alice, do you know the steps?</p>',
            false,
            false,
            0,
            $supportID
        );
        PostController::Create($db, $memberIDs['casey'], $threadID, '<p>Open Account settings from the member menu; bio and avatar live there. @daria, if the upload fails, include the file type and size here so we can help.</p>');
    }

    private static function FindID(Database $db, string $sql, string $value): int
    {
        $row = $db->Query($sql, $value)->FetchArray();

        return (int) ($row['id'] ?? 0);
    }

    private static function RequireID(Database $db, string $sql, string $value, string $label): int
    {
        $id = self::FindID($db, $sql, $value);

        if ($id <= 0)
            throw new RuntimeException('The example ' . $label . ' could not be created.');

        return $id;
    }
}
