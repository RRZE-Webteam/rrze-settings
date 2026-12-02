<?php

/**
 * Exercise the network comment policy against WordPress hooks and cached posts.
 *
 * Run: php tests/discussion-settings.php [WordPress root]
 * The test uses an in-memory object cache and never loads wp-config.php.
 */
if (PHP_SAPI !== 'cli' || defined('ABSPATH')) {
    exit(1);
}

use RRZE\Settings\Config;
use RRZE\Settings\WebsiteFunctions\Discussion;
use RRZE\Settings\WebsiteFunctions\Settings;

define('ABSPATH', rtrim($argv[1] ?? dirname(__DIR__, 4), '/') . '/');
define('WPINC', 'wp-includes');
define('MULTISITE', true);
define('WP_NETWORK_ADMIN', true);
define('DOING_AJAX', true);
foreach (['plugin', 'load', 'functions', 'class-wpdb', 'cache', 'class-wp-post', 'post', 'class-wp-error', 'class-wp-comment', 'comment', 'comment-template'] as $file) {
    require ABSPATH . WPINC . '/' . $file . '.php';
}
require ABSPATH . 'wp-admin/includes/ajax-actions.php';
require dirname(__DIR__) . '/includes/Config.php';
require dirname(__DIR__) . '/includes/Main.php';
require dirname(__DIR__) . '/includes/Settings.php';
require dirname(__DIR__) . '/includes/WebsiteFunctions/Discussion.php';
require dirname(__DIR__) . '/includes/WebsiteFunctions/Settings.php';

/**
 * Supply the login state for the existing comment-defaults policy.
 *
 * @return bool Whether the test visitor is logged in.
 */
function is_user_logged_in(): bool
{
    return $GLOBALS['loggedIn'];
}

/**
 * Read the Core error message without loading translations.
 *
 * @param string $message Original message.
 * @return string Original message.
 */
function __(string $message): string
{
    return $message;
}

/**
 * Render a plain-text error without loading translation files.
 *
 * @param string $message Original message.
 * @return string HTML-escaped message.
 */
function esc_html__(string $message): string
{
    return htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
}

/**
 * Bootstrap the discussion module as on a fresh request, bypassing database reads.
 *
 * @param object $network Options for this network.
 */
function loadDiscussionHooks(object $network): void
{
    $GLOBALS['wp_filter'] = [];
    $runtime = new class($network) extends Discussion {
        /**
         * Inject the same option shape used by the network administration screen.
         *
         * @param object $network Options for this network.
         */
        public function __construct(object $network)
        {
            $this->siteOptions = $network;
        }
    };
    $runtime->loaded();
}

/**
 * Fail the standalone check independently of PHP's assertion configuration.
 *
 * @param bool $condition Expected outcome.
 * @param string $message Failure description.
 */
function checkDiscussion(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * Capture the real wp_die() arguments without terminating this CLI test.
 *
 * @param string $message Error message.
 * @param string $title Error title.
 * @param array $args WordPress response arguments.
 * @return never
 */
function captureDiscussionRejection(string $message, string $title, array $args): never
{
    throw new DomainException($message, $args['response'] ?? 0);
}

$blog_id = 1;
wp_cache_init();
foreach ([1 => 'open', 2 => 'closed', 3 => 'open'] as $id => $status) {
    wp_cache_add($id, (object) [
        'ID' => $id,
        'filter' => 'raw',
        'post_type' => $id === 3 ? 'attachment' : 'post',
        'post_status' => 'publish',
        'comment_status' => $status,
        'ping_status' => $status,
        'comment_count' => '2',
    ], 'posts');
}

$defaults = (object) Config::get('options');
checkDiscussion($defaults->discussion['disable_comments'] === 0, 'Installations must opt in.');
$legacy = (object) ['discussion' => (object) ['default_settings' => 1]];
$settings = new Settings('rrze_settings', new stdClass(), $legacy, $defaults);
$loggedIn = true;
loadDiscussionHooks($legacy);
checkDiscussion(comments_open(1) && pings_open(1), 'Older options must allow open discussions for logged-in users.');

$locked = $settings->optionsValidate(['discussion_disable_comments' => '1']);
checkDiscussion($locked->discussion->disable_comments === 1, 'Checking the network option must enable it.');
loadDiscussionHooks($locked);
// Local filters that normally open discussion must still yield to the network.
add_filter('comments_open', '__return_true', 99);
add_filter('pings_open', '__return_true', 99);
foreach ([true, false] as $loggedIn) {
    foreach ([1, 2, 3] as $id) {
        checkDiscussion(!comments_open($id) && !pings_open($id), 'The network must close comments and pings regardless of local status or login.');
        $rejection = wp_handle_comment_submission(['comment_post_ID' => $id, 'comment' => 'A test comment']);
        checkDiscussion($rejection instanceof WP_Error && $rejection->get_error_code() === 'comment_closed', 'WordPress must reject submissions before insertion.');
        checkDiscussion((int) get_comments_number($id) === 2, 'The count of existing comments must remain available.');
    }
}

$parent = new WP_Comment((object) ['comment_ID' => '17', 'comment_post_ID' => '1', 'comment_approved' => '0']);
$moderation = ['approve' => 'Approve', 'quickedit' => 'Quick Edit', 'edit' => 'Edit', 'spam' => 'Spam', 'trash' => 'Trash'];
$actions = $moderation + ['reply' => 'Reply'];
checkDiscussion(apply_filters('comment_row_actions', $actions, $parent) === $moderation, 'Only the reply action should disappear.');

// Core runs its callback at priority 1 and can approve the parent before inserting a reply.
add_action('wp_ajax_replyto-comment', 'wp_ajax_replyto_comment', 1);
$_POST = ['comment_post_ID' => $parent->comment_post_ID, 'comment_ID' => $parent->comment_ID, 'approve_parent' => '1', 'content' => 'A reply'];
add_filter(
    'wp_die_ajax_handler',
    /** @return string Name of the test AJAX error handler. */
    static fn(): string => 'captureDiscussionRejection'
);
try {
    do_action('wp_ajax_replyto-comment', 'replyto-comment');
    throw new RuntimeException('WordPress must reject the AJAX reply before the Core handler runs.');
} catch (DomainException $error) {
    checkDiscussion($error->getCode() === 403, 'The AJAX response must deny the new reply.');
}

$unlocked = $settings->optionsValidate(['discussion_default_settings' => '1']);
checkDiscussion($unlocked->discussion->disable_comments === 0, 'Unchecking the network option must disable it.');
loadDiscussionHooks($unlocked);
$loggedIn = true;
checkDiscussion(comments_open(1) && !comments_open(2) && pings_open(1) && !pings_open(2), 'Disabling the lock must restore stored post statuses.');
checkDiscussion(apply_filters('comment_row_actions', $actions, $parent) === $actions, 'Replying must become available again.');
$loggedIn = false;
checkDiscussion(!comments_open(1), 'Existing guest restrictions must still apply after unlocking.');

echo "Passed network discussion checks without database writes.\n";
