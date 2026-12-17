<?php

declare(strict_types=1);

namespace App\Forum\Controllers;

use App\Classes\Database;
use App\Classes\Timezone;
use App\Classes\Schema;

class PostController
{
    public const POSTS_PER_PAGE = 7;

    /**
     * CreateTable creates the 'bit_posts' and 'bit_posts_likes' tables in the database if they do not already exist.
     *
     * @param Database db The database instance.
     *
     * @return void
     */
    public static function CreateTable(Database $db)
    {
        Schema::CreateTable($db, 'bit_posts');
        Schema::CreateTable($db, 'bit_posts_likes');
        Schema::CreateTable($db, 'bit_post_edits');
    }

    /**
     * Create inserts a new post record into the 'bit_posts' table.
     *
     * @param Database  db The database instance.
     * @param int       authorID The ID of the post author.
     * @param int       threadID The ID of the thread to which the post belongs.
     * @param string    postContent The content of the post.
     *
     * @return int The new post ID.
     */
    public static function Create(Database $db, int $authorID, int $threadID, string $postContent): int
    {
        $db->Query('INSERT INTO bit_posts (id,user_id,thread_id,post_content,post_likes,post_timestamp,post_edited_timestamp) VALUES (?,?,?,?,?,?,?)', array(0, $authorID, $threadID, $postContent, 0, Timezone::StorageNow(), Timezone::StorageNow()));

        return (int) $db->LastInsertID();
    }
}

?>