<?php
declare(strict_types=1);
namespace WPADC;

defined( 'ABSPATH' ) || exit;

use WPADC\Admin\HelpPage;
use WPADC\API\InfoController;
use WPADC\API\RulesController;
use WPADC\API\SettingsController;
use WPADC\Styling\CssGenerator;
use WPADC\Compat\Upgrade;
use WPADC\Compat\VersionGate;

final class Plugin {

    public function init(): void {
        add_action('rest_api_init', array($this, 'register_api'));
        add_action('current_screen', array($this, 'register_help_tabs'));

        // v1.4 — CSS generator for styling presets and per-rule overrides.
        (new CssGenerator())->register();

        // 2.0 — One-time upgrade step (ENG-26, RP-12). Core: runs on every
        // WordPress version, below the floor too, before any render. Never
        // move this into register_v15_services().
        add_action('init', array(Upgrade::class, 'maybe_run'), 1);

        // 2.0 — Count cache invalidation, cron recompute and admin fallback
        // (ENG-18–ENG-20). Core: registered on every WordPress version so the
        // data version keeps moving below the floor. Never move this into
        // register_v15_services().
        \WPADC\Disclosure\CountCache::register();

        // v1.5 — Version gate (dismissible admin notice below WPADC_MIN_WP).
        (new VersionGate())->register();

        // v1.5 additions, gated on WPADC_MIN_WP. Below the floor the v1.4 core keeps running.
        if (VersionGate::is_supported()) {
            $this->register_v15_services();
        } else {
            // 2.0 (FLR-5, FLR-7): below the floor the admin is one update page.
            (new \WPADC\Admin\FloorPage())->register();
        }
    }

    /**
     * Everything registered here is a v1.5 addition and is skipped below
     * WPADC_MIN_WP: the per-post overrides and skip checks (PostOverrides),
     * block, patterns, override post meta, sidebar assets, the editor resolve
     * and rule-picker REST routes, the Tools REST routes and the admin app (menu, page roots, assets).
     *
     * NOT gated (v1.4, must keep working below the floor): register_api()
     * (the settings, rules and info REST routes, which behave as in 1.5 there
     * and leave out their 2.0-only routes, FLR-9), CssGenerator,
     * the shortcodes and the legacy the_content callbacks
     * (always registered at priorities 5, 8 and 11, fix 03.1).
     * Below the floor Plugin::init() registers FloorPage instead.
     */
    private function register_v15_services(): void {
        // Fix 03.2/03.3: per-post overrides and skip checks inside the v1.4 content path.
        \WPADC\Disclosure\PostOverrides::register();
        // Security review S19: track the synced patterns being rendered.
        \WPADC\Disclosure\State::register();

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

        // 2.0: the Posts and Pages "Disclosure" column and its row action (ED-37).
        (new \WPADC\Editor\PostsColumn())->register();

        // Task 9: Tools REST endpoints. 2.0 (Task 34): includes POST
        // /import/restore (TL-26), which FLR-9 keeps unregistered below the floor.
        add_action('rest_api_init', array($this, 'register_tools_api'));

        // 2.0: the admin app (menu, page roots, assets). Replaces the 1.5 Tools submenu.
        add_action('init', array($this, 'register_admin_app'));

        // 2.0: rules summary and preview REST routes (API-6, API-7).
        add_action('rest_api_init', array($this, 'register_summary_api'));

        // 2.0: the Help checker REST routes (HLP-17, HLP-18).
        add_action('rest_api_init', array($this, 'register_help_api'));

        // 2.0: opt-in and notice dismissal REST routes (API-13, API-16).
        add_action('rest_api_init', array($this, 'register_site_state_api'));

        // 2.0: a dismissed notice returns when its condition clears and comes back (APP-35).
        \WPADC\API\NoticesController::register_hooks();
    }

    public function register_help_api(): void {
        (new \WPADC\API\HelpController())->register_routes();
    }

    public function register_site_state_api(): void {
        (new \WPADC\API\OptinController())->register_routes();
        (new \WPADC\API\NoticesController())->register_routes();
    }

    public function register_summary_api(): void {
        (new \WPADC\API\RulesSummaryController())->register_routes();
    }

    public function register_api(): void {
        (new SettingsController())->register_routes();
        (new RulesController())->register_routes();
        (new InfoController())->register_routes();
    }

    public function register_help_tabs(): void {
        // The contextual help links to the Help screen, which does not exist below the floor (FLR-7).
        if (!VersionGate::is_supported()) {
            return;
        }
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

    public function register_admin_app(): void {
        if ( ! is_admin() ) {
            return;
        }
        ( new \WPADC\Admin\App() )->register();
    }
}
