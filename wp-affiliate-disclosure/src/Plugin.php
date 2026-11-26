<?php
declare(strict_types=1);
namespace WPADC;

use WPADC\Admin\ConfigurationNotices;
use WPADC\Admin\HelpPage;
use WPADC\API\InfoController;
use WPADC\API\RulesController;
use WPADC\API\SettingsController;
use WPADC\Styling\CssGenerator;
use WPADC\Compat\VersionGate;

final class Plugin {

    public function init(): void {
        add_action('rest_api_init', array($this, 'register_api'));
        add_action('current_screen', array($this, 'register_help_tabs'));

        // v1.4 — CSS generator for styling presets and per-rule overrides.
        (new CssGenerator())->register();

        // v1.4 — Admin configuration notices (no rules / no conditions).
        if (is_admin()) {
            (new ConfigurationNotices())->register();
        }

        // v1.5 — Version gate (dismissible admin notice below WPADC_MIN_WP).
        (new VersionGate())->register();

        // v1.5 additions, gated on WPADC_MIN_WP. Below the floor the v1.4 core keeps running.
        if (VersionGate::is_supported()) {
            $this->register_v15_services();
        }
    }

    /**
     * Everything registered here is a v1.5 addition and is skipped below
     * WPADC_MIN_WP: the per-post overrides and skip checks (PostOverrides),
     * block, patterns, override post meta, sidebar assets, the editor resolve
     * and rule-picker REST routes, the Tools REST routes and the Tools submenu.
     *
     * NOT gated (v1.4, must keep working below the floor): register_api()
     * (settings, rules and info REST routes), CssGenerator, ConfigurationNotices,
     * the legacy builder, the shortcodes and the legacy the_content callbacks
     * (always registered at priorities 5, 8 and 11, fix 03.1).
     */
    private function register_v15_services(): void {
        // Fix 03.2/03.3: per-post overrides and skip checks inside the v1.4 content path.
        \WPADC\Disclosure\PostOverrides::register();

        // Task 4: Block registration.
        add_action('init', array($this, 'register_blocks'));

        // Task 6: Block patterns. Priority 11 so the block (priority 10) is
        // registered first; the registrar skips patterns without it (fix 04.7).
        add_action('init', array($this, 'register_patterns'), 11);

        // Task 7: Post meta for overrides. Priority 99 so post types registered
        // at the default init priority exist (fix 03.6).
        add_action('init', array($this, 'register_post_meta'), 99);
        \WPADC\Editor\PostMeta::register_cache_hooks();

        // Task 8: Sidebar panel + REST resolve endpoint.
        add_action('enqueue_block_editor_assets', array($this, 'enqueue_sidebar'));
        add_action('rest_api_init', array($this, 'register_editor_api'));

        // Task 9: Tools REST endpoints.
        add_action('rest_api_init', array($this, 'register_tools_api'));

        // Task 10: Tools admin page.
        add_action('admin_menu', array($this, 'register_tools_page'), 20);
    }

    public function register_api(): void {
        (new SettingsController())->register_routes();
        (new RulesController())->register_routes();
        (new InfoController())->register_routes();
    }

    public function register_help_tabs(): void {
        (new HelpPage())->register_contextual_help();
    }

    // v1.5 stubs — replaced by real implementations in later tasks.
    public function register_blocks(): void {
        ( new \WPADC\Blocks\BlocksProvider() )->register();
    }

    public function register_patterns(): void {
        ( new \WPADC\Blocks\Patterns\PatternRegistrar() )->register();
    }

    public function register_post_meta(): void {
        ( new \WPADC\Editor\PostMeta() )->register();
    }

    public function enqueue_sidebar(): void {
        ( new \WPADC\Editor\SidebarPanel() )->enqueue();
    }

    public function register_editor_api(): void {
        ( new \WPADC\Editor\ResolveController() )->register_routes();
        // Fix 04.1 (D9): read-only rule list for the block's rule picker.
        ( new \WPADC\Editor\RulePickerController() )->register_routes();
    }

    public function register_tools_api(): void {
        ( new \WPADC\Tools\ToolsController() )->register_routes();
    }

    public function register_tools_page(): void {
        $tools = new \WPADC\Admin\ToolsPage();
        // Called from admin_menu hook, so invoke add_submenu directly.
        $tools->add_submenu();
        add_action( 'admin_enqueue_scripts', array( $tools, 'enqueue_assets' ) );
    }
}
