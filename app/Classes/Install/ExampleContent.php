<?php

declare(strict_types=1);

namespace App\Classes\Install;

use App\Classes\Database;
use App\Forum\Controllers\CategoryController;
use App\Forum\Controllers\ForumController;
use App\Forum\Controllers\PostController;
use App\Forum\Controllers\SubForumController;
use App\Forum\Controllers\ThreadController;
use RuntimeException;

/**
 * Seeds example boards, threads, and replies on a fresh installation.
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
     * Add example threads and replies authored by the first administrator.
     */
    public static function SeedPosts(Database $db, int $authorID): void
    {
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
