<?php

declare(strict_types=1);

namespace App\Forum\Structs;

use App\Classes\Struct;

/**
 * Class ForumDataStruct
 *
 * This class represents the structure of forum data.
 */
class ForumDataStruct extends Struct
{
    /**
     * @var bool Whether the forum is online or not.
     */
    public bool $forum_online;

    /**
     * @var string The name of the forum.
     */
    public string $forum_name;

    /**
     * @var string The description of the forum.
     */
    public string $forum_description;

    /**
     * @var string The message displayed when the forum is online.
     */
    public string $forum_online_msg;

    /**
     * @var string The theme of the forum.
     */
    public string $forum_theme;

    /**
     * @var string Default interface locale for guests and members without a preference.
     */
    public string $forum_locale = 'en';

    /**
     * @var string IANA timezone used for displayed dates and times.
     */
    public string $forum_timezone = 'UTC';

    /**
     * @var bool Force visitors to login before view the forum.
     */
    public bool $forum_force_login;

    /**
     * @var bool Whether to show the BitBoard credit in the footer.
     */
    public bool $forum_credits = true;

    /**
     * @var string Uploaded logo file; empty uses the theme's logo.
     */
    public string $forum_logo = '';

    /**
     * @var string Uploaded header banner file; empty uses the theme's banner.
     */
    public string $forum_banner = '';

    /**
     * @var bool Whether avatar uploads are enabled.
     */
    public bool $avatar_uploads = true;

    /**
     * @var int Maximum avatar file size in kilobytes.
     */
    public int $avatar_max_size = 2048;

    /**
     * @var string Comma-separated avatar file extensions.
     */
    public string $avatar_formats = 'jpg,png,webp,gif';

    /**
     * @var int Maximum avatar width in pixels; 0 means unlimited.
     */
    public int $avatar_max_width = 0;

    /**
     * @var int Maximum avatar height in pixels; 0 means unlimited.
     */
    public int $avatar_max_height = 0;

    /**
     * @var string Configurable admin panel route segment.
     */
    public string $admin_path = 'admin';

    /**
     * @var string Terms text shown on the registration form.
     */
    public string $registration_terms = 'By registering, you agree to follow the forum rules and keep your account secure.';

    /**
     * @var bool Whether new registrations are accepted.
     */
    public bool $registration_enabled = true;

    /**
     * @var bool Whether members must open an emailed link before signing in.
     */
    public bool $registration_email_activation = true;

    /**
     * @var string Message shown when registration is closed.
     */
    public string $registration_closed_message = 'Registration is currently closed. Please check back later.';

    /**
     * @var int Minimum seconds between opening and submitting the registration form.
     */
    public int $registration_min_delay = 3;

    /**
     * @var int Maximum registration attempts from one IP per hour.
     */
    public int $registration_ip_limit = 5;

    /**
     * @var int Minimum seconds between new threads and replies.
     */
    public int $flood_post_delay = 15;

    /**
     * @var int Minimum seconds between searches.
     */
    public int $flood_search_delay = 5;

    /**
     * @var int Minimum seconds between reports.
     */
    public int $flood_report_delay = 30;

    /**
     * @var bool Whether post attachments are enabled.
     */
    public bool $attachment_uploads = true;

    /**
     * @var int Maximum attachment size in kilobytes.
     */
    public int $attachment_max_size = 5120;

    /**
     * @var int Maximum attachments per post.
     */
    public int $attachment_max_files = 5;

    /**
     * @var string Comma-separated attachment extensions.
     */
    public string $attachment_formats = 'jpg,png,gif,webp,pdf,txt,zip';

    /**
     * @var string Mail transport: log, mail, or smtp.
     */
    public string $mail_transport = 'log';

    /**
     * @var string From name used for outgoing mail.
     */
    public string $mail_from_name = 'BitBoard';

    /**
     * @var string From address used for PHP mail() and SMTP.
     */
    public string $mail_from_email = '';

    /**
     * @var string SMTP server host. The password is kept outside this struct.
     */
    public string $smtp_host = '';

    /**
     * @var int SMTP server port.
     */
    public int $smtp_port = 587;

    /**
     * @var string SMTP encryption: tls (STARTTLS), ssl, or none.
     */
    public string $smtp_encryption = 'tls';

    /**
     * @var string SMTP username. Empty when the server needs no sign-in.
     */
    public string $smtp_username = '';

    /**
     * @var string Email-domain policy: off, allow, or block.
     */
    public string $registration_email_mode = 'off';

    /**
     * @var string Newline-separated email domains used by the policy.
     */
    public string $registration_email_domains = "gmail.com\noutlook.com\nhotmail.com\nyahoo.com\nicloud.com\nprotonmail.com";

    /**
     * @var string Accent color as #rrggbb. Empty for the colors of the theme.
     */
    public string $forum_accent = '';

    /**
     * @var string "image" or "none".
     */
    public string $forum_logo_mode = 'image';

    /**
     * @var string "image", "color", or "none".
     */
    public string $forum_banner_mode = 'image';

    /**
     * @var string Header color as #rrggbb, used in the "color" mode.
     */
    public string $forum_banner_color = '';

    /**
     * @var string Uploaded footer logo file; empty uses the theme's one.
     */
    public string $forum_footer_logo = '';

    /**
     * @var string "image" or "none".
     */
    public string $forum_footer_logo_mode = 'image';

    /**
     * @var array The array of splitted URL. (/)
     * Note: Can be empty.
     */
    public array $actionParameters = [];
}

?>