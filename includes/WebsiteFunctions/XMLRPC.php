<?php

namespace RRZE\Settings\WebsiteFunctions;

defined('ABSPATH') || exit;

/**
 * XML-RPC class
 * @package RRZE\Settings\WebsiteFunctions
 */
class XMLRPC
{
    /**
     * @var object
     */
    protected $siteOptions;

    /**
     * Constructor
     *
     * @param object $siteOptions Site options
     */
    public function __construct($siteOptions)
    {
        $this->siteOptions = $siteOptions;
    }

    /**
     * Register the XML-RPC restrictions when the network enables the block.
     *
     * @return void
     */
    public function loaded()
    {
        if ($this->siteOptions->general->disable_xmlrpc) {
            // This filter disables XML-RPC methods that require authentication.
            add_filter('xmlrpc_enabled', '__return_false');
            add_action('init', [$this, 'blockXmlrpcRequests']);
        }
    }

    /**
     * Send HTTP 403 and stop XML-RPC requests before the server starts.
     *
     * @return void
     */
    public function blockXmlrpcRequests()
    {
        if (!defined('XMLRPC_REQUEST') || !XMLRPC_REQUEST) {
            return;
        }

        // The XML-RPC wp_die() handler does not send an HTTP status header.
        status_header(403);
        wp_die(
            esc_html__('XML-RPC services are disabled on this site.', 'rrze-settings'),
            esc_html__('XML-RPC Disabled', 'rrze-settings'),
            ['response' => 403]
        );
    }
}
