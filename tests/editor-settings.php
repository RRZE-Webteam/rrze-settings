<?php

// phpcs:ignoreFile -- Isolated CLI regression tests with no database writes.

/**
 * Exercise editor option validation, WordPress hooks and preservation of block providers.
 * Run: php tests/editor-settings.php [WordPress root]
 */
if (PHP_SAPI !== 'cli' || defined('ABSPATH')) {
    exit(1);
}
define('ABSPATH', rtrim($argv[1] ?? dirname(__DIR__, 4), '/') . '/');
require ABSPATH . 'wp-includes/plugin.php';
require ABSPATH . 'wp-includes/class-wp-block-editor-context.php';
require ABSPATH . 'wp-includes/class-wp-block-type.php';
require ABSPATH . 'wp-includes/class-wp-block-type-registry.php';
require dirname(__DIR__) . '/includes/Config.php';
require dirname(__DIR__) . '/includes/Main.php';
require dirname(__DIR__) . '/includes/Settings.php';
require dirname(__DIR__) . '/includes/Writing/Settings.php';
require dirname(__DIR__) . '/includes/Writing/Writing.php';
require dirname(__DIR__) . '/includes/Writing/BlockEditor/Editor.php';
require dirname(__DIR__) . '/includes/Writing/BlockEditor/Blocks.php';
require_once dirname(__DIR__) . '/includes/Writing/BlockEditor/TemplateEditing.php';

$networkContext = true;
$blockTheme = false;
$superAdmin = true;
$registeredEditorFields = [];
$checks = 0;

/**
 * Select the isolated network or website validation path.
 * @return bool Whether this fixture represents network administration.
 */
function is_network_admin() { return $GLOBALS['networkContext']; }

/**
 * Select the theme's mechanism for switching templates.
 * @return bool Whether the editor is using a block theme.
 */
function wp_is_block_theme() { return $GLOBALS['blockTheme']; }

/**
 * Change the active user's network privileges without loading account storage.
 * @param int|null $userId Checked account. User 13 is always a regular site user.
 * @return bool Whether this fixture represents a network super administrator.
 */
function is_super_admin($userId = null) { return $userId !== 13 && $GLOBALS['superAdmin']; }

/**
 * Merge the array-only arguments used by the exercised classes.
 * @param array $args Explicit values.
 * @param array $defaults Fallback values.
 * @return array Merged values.
 */
function wp_parse_args($args, $defaults = []) { return array_merge($defaults, (array) $args); }

/**
 * Convert the lock interval as WordPress does.
 * @param mixed $value Input value.
 * @return int Non-negative integer.
 */
function absint($value) { return abs((int) $value); }

/**
 * Keep source labels available without loading translations.
 * @param string $text Source text.
 * @param string $domain Translation domain.
 * @return string Source text.
 */
function __($text, $domain = 'default') { return $text; }

/**
 * Accept section registration without rendering the administration page.
 * @param mixed ...$args Section registration arguments.
 * @return void
 */
function add_settings_section(...$args) {}

/**
 * Record field registration for both editor policies.
 * @param string $id Field identifier.
 * @param mixed ...$args Remaining field registration arguments.
 * @return void
 */
function add_settings_field($id, ...$args) { $GLOBALS['registeredEditorFields'][] = $id; }

/**
 * Create independent option fixtures from the actual plugin defaults.
 * @return object Options grouped into section objects.
 */
function editorOptions(): object
{
    return json_decode(json_encode(\RRZE\Settings\Config::get('options')));
}

/**
 * Assert an observable result without relying on PHP assertion configuration.
 * @param bool $condition Result to verify.
 * @param string $message Failure description.
 * @return void
 */
function checkEditor(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $GLOBALS['checks']++;
}

/** Supply options to the actual runtime without its storage-reading constructor. */
class EditorWritingFixture extends \RRZE\Settings\Writing\Writing
{
    /**
     * Initialize in-memory network and website options.
     * @param object $local Website options.
     * @param object $network Network options.
     */
    public function __construct(object $local, object $network)
    {
        $this->optionName = 'rrze_settings';
        $this->options = $local;
        $this->siteOptions = $network;
        $this->defaultOptions = editorOptions();
    }
}

$local = editorOptions();
$network = editorOptions();
checkEditor($network->writing->disable_template_editing === 0, 'Existing networks must opt in to template restrictions.');
$network->writing->disable_template_editing = 1;
$local->writing->post_lock = 360;
$network->writing->post_lock = 240;
$network->writing->autosave_interval = 120;
$network->writing->enable_block_editor_new_sites = 1;
$settings = new \RRZE\Settings\Writing\Settings('rrze_settings', $local, $network, editorOptions());
$saved = $settings->optionsValidate([]);
checkEditor($saved->writing->disable_template_editing === 0, 'Clearing the network checkbox must restore template editing.');
checkEditor($saved->writing->enable_block_editor_new_sites === 0, 'An unchecked new-websites control must switch off.');
checkEditor($saved->writing->post_lock === 240, 'Network save without a lock field must preserve its scalar interval.');
checkEditor($saved->writing->autosave_interval === 120, 'Missing autosave input must preserve the saved interval.');
$saved = $settings->optionsValidate(['enable_block_editor_new_sites' => '1', 'autosave_interval' => '15']);
checkEditor($saved->writing->enable_block_editor_new_sites === 1, 'New websites must be enabled explicitly.');
checkEditor($saved->writing->autosave_interval === 60, 'Autosave must enforce the documented minimum.');
$saved = $settings->optionsValidate(['autosave_interval' => '180', 'disable_template_editing' => '1']);
checkEditor($saved->writing->autosave_interval === 180, 'Autosave must store a numeric interval.');
checkEditor($saved->writing->disable_template_editing === 1, 'The template restriction must be saved as a network flag.');
$networkContext = false;
$saved = $settings->optionsValidate(['post_lock' => '10', 'disable_template_editing' => '1']);
checkEditor($saved->writing->post_lock === 150, 'Website saves must match the displayed lock minimum.');
checkEditor($saved->writing->disable_template_editing === 0, 'A website must not save its own template policy.');
$local->writing->post_lock = 360;
$saved = $settings->optionsValidate([]);
checkEditor($saved->writing->post_lock === 360, 'Absent lock input must preserve the website interval.');
checkEditor($network->writing->disable_template_editing === 1, 'Website saves must leave the network template policy intact.');
$networkContext = true;

foreach ([0, 1] as $policy) {
    $network->writing->enable_block_editor = $policy;
    $registeredEditorFields = [];
    $settings->networkAdminPage();
    checkEditor(count($registeredEditorFields) === 21, 'Both editor policies must expose the complete form.');
    checkEditor(in_array('disable_template_editing', $registeredEditorFields, true), 'Both editor policies must expose the template restriction.');
    foreach (['allowed_post_types', 'themes_exceptions', 'websites_exceptions'] as $field) {
        checkEditor(in_array($field, $registeredEditorFields, true), 'An active exemption must remain visible.');
    }
}

$network = editorOptions();
$network->writing->enable_post_lock = 1;
$runtime = new EditorWritingFixture($local, $network);
$runtime->loaded();
checkEditor(apply_filters('wp_check_post_lock_window', 150) === 360, 'The actual WordPress hook must apply the website lock interval.');
remove_filter('wp_check_post_lock_window', [$runtime, 'filterPostLock']);
$network->writing->enable_post_lock = 0;
$runtime->loaded();
checkEditor(apply_filters('wp_check_post_lock_window', 150) === 150, 'Disabling customization must retain the WordPress lock window.');
$network->writing->sync_autosave = 1;
$network->heartbeat->editor_interval = 60;
checkEditor($runtime->filterBlockEditorSettings([], (object) [])['autosaveInterval'] === 120, 'Autosave synchronization must double the configured Heartbeat interval.');
$network->heartbeat->editor_interval = 15;
checkEditor($runtime->filterBlockEditorSettings([], (object) [])['autosaveInterval'] === 60, 'Synchronized autosave must retain its minimum.');
$network->writing->sync_autosave = 0;
$network->writing->autosave_interval = 90;
checkEditor($runtime->filterBlockEditorSettings([], (object) [])['autosaveInterval'] === 90, 'Unsynchronized autosave must use the explicit interval.');

/**
 * Render a dynamic fixture using existing inner content.
 * @param array $attributes Stored attributes.
 * @param string $content Stored inner content.
 * @return string Rendered content.
 */
function renderExistingEditorBlock($attributes, $content) { return '<div>' . $content . '</div>'; }

$registry = \WP_Block_Type_Registry::get_instance();
$registry->register('example/retained', ['render_callback' => 'renderExistingEditorBlock']);
$registry->register('example/available');
$network->writing->allowed_block_types = '';
$network->writing->disabled_block_types = ['example/retained'];
$blocks = new \RRZE\Settings\Writing\BlockEditor\Blocks($network);
checkEditor($blocks->getFilteredBlocks() === ['example/available'], 'Excluded blocks must be absent from new insertion choices.');
checkEditor($registry->is_registered('example/retained'), 'Excluding a block must retain its registered provider.');
checkEditor($registry->get_registered('example/retained')->render([], 'Existing content') === '<div>Existing content</div>', 'Existing content must still render through the excluded block provider.');

// Exercise the template policy independently of the code editor's exceptions.
$network->writing->disable_code_editor = 0;
$templateSettings = ['supportsTemplateMode' => true, 'availableTemplates' => ['portal.php' => 'Portal']];
$postEditor = new WP_Block_Editor_Context(['post' => (object) ['post_type' => 'page']]);
$writeCaps = array_fill_keys([
    'create_posts', 'publish_posts', 'edit_posts', 'edit_others_posts', 'edit_private_posts',
    'edit_published_posts', 'delete_posts', 'delete_others_posts', 'delete_private_posts', 'delete_published_posts',
], 'edit_theme_options');
$readCaps = ['read' => 'edit_theme_options', 'read_private_posts' => 'edit_theme_options'];
$args = ['capabilities' => $writeCaps + $readCaps];
$read = ['methods' => 'GET', 'permission_callback' => 'check_read'];
$create = ['methods' => 'POST', 'permission_callback' => 'check_create'];
$item = '/wp/v2/templates/(?P<id>.+)';
$routes = [
    '/wp/v2/templates' => [$read, $create, 'namespace' => 'wp/v2'],
    $item => [$read, ['methods' => 'POST, PUT, PATCH'] + $create, ['methods' => 'DELETE'] + $create],
    $item . '/autosaves' => [$read, $create],
    $item . '/extension' => [['methods' => ['GET', 'PUT, PATCH']] + $read],
    '/wp/v2/template-parts' => [$read, $create],
    '/wp/v2/pages' => [$read, $create],
];

$superAdmin = false;
checkEditor(apply_filters('block_editor_settings_all', $templateSettings, $postEditor)['supportsTemplateMode'], 'The default must keep template mode available.');
checkEditor(apply_filters('rest_endpoints', $routes) === $routes, 'Disabled restrictions must preserve REST permissions.');
checkEditor(apply_filters('register_wp_template_post_type_args', $args, 'wp_template') === $args, 'Disabled restrictions must preserve template capabilities.');

// Register before knowing which user will edit the template.
$superAdmin = true;
$network->writing->disable_template_editing = 1;
$runtime->loaded();
$caps = apply_filters('register_wp_template_post_type_args', $args, 'wp_template')['capabilities'];
$writeCap = $caps['create_posts'];
checkEditor(!in_array($writeCap, ['edit_theme_options', 'do_not_allow'], true)
    && array_intersect_key($caps, $writeCaps) === array_fill_keys(array_keys($writeCaps), $writeCap), 'Template writes must share a dedicated capability.');
checkEditor(array_intersect_key($caps, $readCaps) === $readCaps, 'Template read capabilities must remain intact.');
checkEditor(!in_array('do_not_allow', apply_filters('map_meta_cap', [$writeCap], 'edit_post', 12, [99]), true), 'Network super administrators must retain template access.');
checkEditor(apply_filters('map_meta_cap', [$writeCap], 'edit_post', 13, [99]) === ['do_not_allow'], 'A super administrator checking a regular user must receive that user’s permissions.');
checkEditor(apply_filters('rest_endpoints', $routes) === $routes, 'Network super administrators must retain REST access.');
checkEditor(apply_filters('block_editor_settings_all', $templateSettings, $postEditor)['supportsTemplateMode'], 'Network super administrators must retain template editing.');

$superAdmin = false;
foreach (['page', 'post', 'rrze_faq', 'custom_person'] as $type) {
    $postEditor->post->post_type = $type;
    $filtered = apply_filters('block_editor_settings_all', $templateSettings, $postEditor);
    checkEditor($filtered['supportsTemplateMode'] === false, "Template editing must be unavailable for $type.");
    checkEditor($filtered['availableTemplates'] === $templateSettings['availableTemplates'], "Existing layouts must remain selectable for $type.");
}
$widgets = new WP_Block_Editor_Context(['name' => 'core/edit-widgets']);
checkEditor(apply_filters('block_editor_settings_all', $templateSettings, $widgets)['supportsTemplateMode'], 'Widget settings must retain their template mode.');
checkEditor(apply_filters('map_meta_cap', [$writeCap], 'edit_post', 12, [99]) === ['do_not_allow'], 'A regular user must not write templates.');
checkEditor(apply_filters('map_meta_cap', ['edit_theme_options'], 'edit_post', 12, [99]) === ['edit_theme_options'], 'Other theme permissions must remain untouched.');
$restricted = $routes;
$restricted['/wp/v2/templates'][1]['permission_callback'] = '__return_false';
$restricted[$item][1]['permission_callback'] = '__return_false';
$restricted[$item][2]['permission_callback'] = '__return_false';
$restricted[$item . '/autosaves'][1]['permission_callback'] = '__return_false';
$restricted[$item . '/extension'][0]['methods'] = ['GET'];
checkEditor(apply_filters('rest_endpoints', $routes) === $restricted, 'Only template writes, including autosaves, must be denied.');

$blockTheme = true;
checkEditor(apply_filters('block_editor_settings_all', $templateSettings, $postEditor)['supportsTemplateMode'], 'Block themes need template mode to select existing layouts.');
checkEditor(apply_filters('rest_endpoints', $routes) === $restricted, 'Block themes must enforce the same write restrictions.');

echo "Passed $checks editor settings checks without database writes.\n";
