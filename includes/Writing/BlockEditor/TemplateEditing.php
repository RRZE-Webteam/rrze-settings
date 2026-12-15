<?php

namespace RRZE\Settings\Writing\BlockEditor;

defined('ABSPATH') || exit;

/** Restrict changes to site templates without affecting template selection or template parts. */
final class TemplateEditing
{
    private const WRITE_CAP = 'rrze_edit_site_templates';
    private const REST_BASE = '/wp/v2/templates';

    /**
     * Register the network restriction while it is enabled.
     */
    public function loaded(): void
    {
        add_filter('block_editor_settings_all', [$this, 'filterEditorSettings'], 20, 2);
        add_filter('register_wp_template_post_type_args', [$this, 'filterTemplateCapabilities']);
        add_filter('map_meta_cap', [$this, 'checkTemplateCapability'], 10, 3);
        add_filter('rest_endpoints', [$this, 'filterTemplateEndpoints']);
    }

    /**
     * Disable template authoring for every post type, retaining availableTemplates.
     *
     * @param array $settings Editor settings for the current screen.
     * @param object $context WordPress block editor context.
     * @return array Editor settings with the theme's existing choices intact.
     */
    public function filterEditorSettings(array $settings, object $context): array
    {
        // Block themes need template mode to switch layouts. Gutenberg checks
        // REST write permissions separately before offering Create and Edit.
        if (($context->name ?? '') === 'core/edit-post' && !wp_is_block_theme() && !is_super_admin()) {
            $settings['supportsTemplateMode'] = false;
        }
        return $settings;
    }

    /**
     * Give wp_template its own write capability. Core otherwise shares edit_theme_options
     * with menus, widgets and other unrelated tools.
     *
     * @param array $args Registration arguments for wp_template.
     * @return array Registration arguments with the original read capabilities.
     */
    public function filterTemplateCapabilities(array $args): array
    {
        $writeCapabilities = [
            'create_posts', 'publish_posts',
            'edit_posts', 'edit_others_posts', 'edit_private_posts', 'edit_published_posts',
            'delete_posts', 'delete_others_posts', 'delete_private_posts', 'delete_published_posts',
        ];
        foreach ($writeCapabilities as $capability) {
            $args['capabilities'][$capability] = self::WRITE_CAP;
        }
        return $args;
    }

    /**
     * Check the actual acting user, who may authenticate after post type registration.
     *
     * @param string[] $caps Primitive capabilities after WordPress mapped the request.
     * @param string $cap Requested capability.
     * @param int $userId User whose permissions are being checked.
     * @return string[] Required capabilities.
     */
    public function checkTemplateCapability(array $caps, string $cap, int $userId): array
    {
        if (in_array(self::WRITE_CAP, $caps, true) && !is_super_admin($userId)) {
            return ['do_not_allow'];
        }
        return $caps;
    }

    /**
     * The REST template controller directly checks edit_theme_options. Deny its
     * write handlers here so both dispatch and the editor's Allow header agree.
     *
     * @param array $endpoints REST handlers before WordPress normalizes methods.
     * @return array Routes with template reads and unrelated resources preserved.
     */
    public function filterTemplateEndpoints(array $endpoints): array
    {
        if (is_super_admin()) {
            return $endpoints;
        }

        foreach ($endpoints as $route => $handlers) {
            if ($route !== self::REST_BASE && !str_starts_with($route, self::REST_BASE . '/')) {
                continue;
            }

            foreach ($handlers as $index => $handler) {
                if (!is_int($index) || empty($handler['methods'])) {
                    continue;
                }
                $methods = preg_split('/\s*,\s*/', strtoupper(implode(',', (array) $handler['methods'])));
                $readMethods = array_diff($methods, ['POST', 'PUT', 'PATCH', 'DELETE']);
                if (!$readMethods) {
                    $endpoints[$route][$index]['permission_callback'] = '__return_false';
                } elseif ($readMethods !== $methods) {
                    $endpoints[$route][$index]['methods'] = array_values($readMethods);
                }
            }
        }
        return $endpoints;
    }
}
