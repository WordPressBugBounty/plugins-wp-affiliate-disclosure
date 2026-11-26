<?php
declare(strict_types=1);
namespace WPADC\Admin;

/**
 * Admin Tools page — submenu under wpadc-builder with import/export React UI.
 */
final class ToolsPage {

    public function register(): void {
        add_action( 'admin_menu', array( $this, 'add_submenu' ), 20 );
        add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
    }

    public function add_submenu(): void {
        add_submenu_page(
            'wpadc-builder',
            __( 'Tools — WP Affiliate Disclosure', 'wp-affiliate-disclosure' ),
            __( 'Tools', 'wp-affiliate-disclosure' ),
            'manage_options',
            'wpadc-tools',
            array( $this, 'render_page' )
        );
    }

    public function render_page(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You do not have permission to access this page.', 'wp-affiliate-disclosure' ) );
        }
        echo '<div class="wrap"><div id="wpadc-tools-root"></div></div>';
    }

    public function enqueue_assets( string $hook ): void {
        // WordPress prefixes the hook with the parent menu slug.
        // The parent slug is 'wpadc-builder', registered by the legacy builder.
        if ( false === strpos( $hook, 'wpadc-tools' ) ) {
            return;
        }

        $asset_file = WPADC_PATH . 'build/tools/ui.asset.php';
        $asset      = file_exists( $asset_file ) ? require $asset_file : [
            'dependencies' => [ 'wp-element', 'wp-components', 'wp-api-fetch', 'wp-i18n', 'wp-data', 'wp-url' ],
            'version'      => WPADC_VERSION,
        ];

        wp_enqueue_script(
            'wpadc-tools-ui',
            WPADC_URL . 'build/tools/ui.js',
            $asset['dependencies'],
            $asset['version'],
            true
        );

        // Fix 04.9: JSON translations from the plugin's lang/ directory.
        wp_set_script_translations( 'wpadc-tools-ui', 'wp-affiliate-disclosure', WPADC_PATH . 'lang' );

        wp_enqueue_style(
            'wpadc-tools-ui',
            WPADC_URL . 'build/tools/ui.css',
            [ 'wp-components' ],
            WPADC_VERSION
        );

        wp_localize_script( 'wpadc-tools-ui', 'wpAdcTools', [
            'exportUrl'       => rest_url( 'wpadc/v1/export' ),
            'validateUrl'     => rest_url( 'wpadc/v1/import/validate' ),
            'commitUrl'       => rest_url( 'wpadc/v1/import/commit' ),
            'backupUrl'       => rest_url( 'wpadc/v1/import/backup' ),
            // wpscan:ignore WP-CSRF-005  (FP: 'wp_rest' nonce is verified by the WP core REST layer, not plugin PHP)
            'nonce'           => wp_create_nonce( 'wp_rest' ),
        ] );
    }
}
