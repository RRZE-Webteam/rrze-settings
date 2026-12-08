<?php

/**
 * Check the network XML-RPC block using WordPress hooks and real HTTP status handling.
 *
 * Run: php tests/xmlrpc-settings.php [WordPress root]
 */
if (PHP_SAPI !== 'cli' || defined('ABSPATH')) {
    exit(1);
}

use RRZE\Settings\WebsiteFunctions\XMLRPC;

define('ABSPATH', rtrim($argv[1] ?? dirname(__DIR__, 4), '/') . '/');
define('WPINC', 'wp-includes');
foreach (['plugin', 'load', 'functions'] as $file) {
    require ABSPATH . WPINC . '/' . $file . '.php';
}
require dirname(__DIR__) . '/includes/WebsiteFunctions/XMLRPC.php';

/**
 * Escape the plugin's message without loading translations.
 *
 * @param string $message Original message.
 * @param string $domain Translation domain.
 * @return string HTML-escaped message.
 */
function esc_html__(string $message, string $domain): string
{
    return htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
}

/**
 * Dispatch init with an isolated network policy and capture the status at wp_die().
 *
 * @param bool $block Whether the network XML-RPC block is enabled.
 * @param string $uri Request URI presented to WordPress.
 * @return array{?int, int} Status at wp_die() (null if never called) and final HTTP status.
 */
function runXmlrpcRequest(bool $block, string $uri): array
{
    $GLOBALS['wp_filter'] = [];
    $_SERVER['REQUEST_URI'] = $uri;
    status_header(200);
    $statusAtDie = null;

    /**
     * Observe the status before WordPress calls its terminating handler.
     *
     * @return string A no-op handler that lets the CLI test continue.
     */
    $capture = static function () use (&$statusAtDie): string {
        $statusAtDie = http_response_code();
        return '__return_null';
    };
    add_filter('wp_die_handler', $capture);
    add_filter('wp_die_xmlrpc_handler', $capture);
    $options = (object) ['general' => (object) ['disable_xmlrpc' => $block]];
    (new XMLRPC($options))->loaded();
    do_action('init');

    return [$statusAtDie, http_response_code()];
}

$errors = [];
if (runXmlrpcRequest(true, '/?s=xmlrpc.php') !== [null, 200]) {
    $errors[] = 'Searching for xmlrpc.php must keep the original status and allow the request to continue.';
}

define('XMLRPC_REQUEST', true);
if (runXmlrpcRequest(true, '/xmlrpc.php') !== [403, 403]) {
    $errors[] = 'A blocked XML-RPC request must set HTTP 403 before calling wp_die().';
}
if (runXmlrpcRequest(false, '/xmlrpc.php') !== [null, 200]) {
    $errors[] = 'Disabling the block must let an XML-RPC request continue with its original status.';
}

if ($errors) {
    fwrite(STDERR, implode(PHP_EOL, $errors) . PHP_EOL);
    exit(1);
}
echo "XML-RPC settings checks passed.\n";
