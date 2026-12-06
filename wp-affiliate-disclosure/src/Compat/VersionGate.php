<?php
declare(strict_types=1);
namespace WPADC\Compat;

defined( 'ABSPATH' ) || exit;

/**
 * Guards the v1.5 additions below the WordPress floor (WPADC_MIN_WP).
 *
 * Below the floor the v1.4 core keeps running (content filter callbacks,
 * shortcodes, widget, the 1.5 behaviour of the rule, settings and info REST
 * routes). Only the registrations listed in Plugin::register_v15_services()
 * are skipped. The admin is one update page (WPADC\Admin\FloorPage) and one
 * dismissible notice on the Dashboard and Plugins screens (FLR-5, FLR-6).
 *
 * Asset audit (floor 6.6): the build has three script manifests,
 * build/admin/index, build/Blocks/notice/index and build/editor/sidebar (the
 * 1.5 Tools UI and the legacy admin stylesheet were removed in 2.0, FLR-18).
 * Every dependency in them is a script handle registered by WP 6.6
 * (react-jsx-runtime, wp-a11y, wp-api-fetch, wp-block-editor, wp-blocks,
 * wp-components, wp-compose, wp-core-data, wp-data, wp-dom, wp-editor,
 * wp-element, wp-escape-html, wp-html-entities, wp-i18n, wp-notices,
 * wp-plugins, wp-preferences, wp-primitives). `PluginDocumentSettingPanel` is
 * imported from @wordpress/editor (available from 6.6). Block apiVersion 3
 * needs 6.3+. A new handle must be reviewed against the floor before it is
 * added.
 */
final class VersionGate {

    const DISMISS_ACTION   = 'wpadc_dismiss_wp_notice';
    const DISMISS_USER_META = 'wpadc_wp_floor_notice_dismissed';

    /**
     * Whether the running WordPress meets WPADC_MIN_WP.
     *
     * The `wpadc_detected_wp_version` filter is an internal test seam so the
     * test suite can simulate an older WordPress. Do not use it in production.
     * Pre-release suffixes are ignored: 6.6-RC1 counts as 6.6.
     */
    public static function is_supported(): bool {
        return version_compare( self::running_version(), WPADC_MIN_WP, '>=' );
    }

    /**
     * The WordPress version the gate compares (the test seam applied,
     * pre-release suffix dropped). The floor page prints it.
     */
    public static function running_version(): string {
        $version = (string) apply_filters( 'wpadc_detected_wp_version', $GLOBALS['wp_version'] );
        return (string) preg_replace( '/-.*$/', '', $version );
    }

    public function register(): void {
        if ( self::is_supported() ) {
            return;
        }
        add_action( 'admin_notices', array( $this, 'show_notice' ) );
        add_action( 'admin_init', array( $this, 'handle_dismiss_request' ) );
    }

    /**
     * Whether the current user has dismissed the notice for the current floor.
     */
    public function is_dismissed( int $user_id = 0 ): bool {
        $user_id = $user_id ? $user_id : get_current_user_id();
        return WPADC_MIN_WP === (string) get_user_meta( $user_id, self::DISMISS_USER_META, true );
    }

    /**
     * Save the dismissal when a valid, nonce-protected request is present.
     *
     * @return bool True when the dismissal was stored.
     */
    public function maybe_dismiss(): bool {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified below.
        if ( ! isset( $_GET[ self::DISMISS_ACTION ] ) ) {
            return false;
        }
        if ( ! current_user_can( 'manage_options' ) ) {
            return false;
        }
        $nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
        if ( ! wp_verify_nonce( $nonce, self::DISMISS_ACTION ) ) {
            return false;
        }
        update_user_meta( get_current_user_id(), self::DISMISS_USER_META, WPADC_MIN_WP );
        return true;
    }

    /**
     * admin_init handler: store the dismissal, then drop the query args.
     */
    public function handle_dismiss_request(): void {
        if ( $this->maybe_dismiss() ) {
            wp_safe_redirect( remove_query_arg( array( self::DISMISS_ACTION, '_wpnonce' ) ) );
            exit;
        }
    }

    /**
     * Whether the current screen is the Dashboard or the Plugins list, the only
     * screens that show the notice (FLR-6).
     */
    private function is_notice_screen(): bool {
        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        return $screen instanceof \WP_Screen && in_array( $screen->id, array( 'dashboard', 'plugins' ), true );
    }

    public function show_notice(): void {
        // Dashboard and Plugins only, for users who can manage the plugin, until dismissed.
        if ( ! current_user_can( 'manage_options' ) || ! $this->is_notice_screen() || $this->is_dismissed() ) {
            return;
        }
        $dismiss_url = wp_nonce_url(
            add_query_arg( self::DISMISS_ACTION, '1', admin_url( 'index.php' ) ),
            self::DISMISS_ACTION
        );
        $text = sprintf(
            /* translators: %s: minimum WordPress version */
            __( 'Your disclosures still show. Update WordPress to %s to manage disclosure rules and to use the disclosure block, the post sidebar and Tools.', 'wp-affiliate-disclosure' ),
            WPADC_MIN_WP
        );
        // The action is for users who can update WordPress; the others get the sentence only.
        $action = '';
        if ( current_user_can( 'update_core' ) ) {
            $action = sprintf(
                '<p><a class="button" href="%1$s">%2$s</a></p>',
                esc_url( admin_url( 'update-core.php' ) ),
                esc_html__( 'Update WordPress', 'wp-affiliate-disclosure' )
            );
        }
        printf(
            '<div class="notice notice-warning is-dismissible wpadc-wp-floor-notice" data-dismiss-url="%1$s"><p>%2$s</p>%3$s</div>',
            esc_url( $dismiss_url ),
            esc_html( $text ),
            $action // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
        );
        // WordPress hides an is-dismissible notice client-side only. Persist the
        // dismissal per user by requesting the nonce-protected URL.
        ?>
        <script>
        document.addEventListener('click', function (e) {
            var btn = e.target.closest ? e.target.closest('.wpadc-wp-floor-notice .notice-dismiss') : null;
            if (!btn) { return; }
            var url = btn.parentNode.getAttribute('data-dismiss-url');
            if (url && window.fetch) { fetch(url, { credentials: 'same-origin', redirect: 'manual' }); }
        });
        </script>
        <?php
    }
}
