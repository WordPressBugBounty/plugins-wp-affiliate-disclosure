<?php
declare(strict_types=1);
namespace WPADC\Compat;

/**
 * Guards the v1.5 additions below the WordPress floor (WPADC_MIN_WP).
 *
 * Below the floor the v1.4 core keeps running (rules builder, content filter
 * callbacks, shortcode, widget, the existing REST routes). Only the v1.5
 * registrations listed in Plugin::register_v15_services() are skipped, and one
 * dismissible admin notice explains why.
 *
 * Asset audit (floor 6.6): every dependency in the build asset manifests is a script
 * handle registered by WP 6.6 (react-jsx-runtime, wp-api-fetch, wp-block-editor,
 * wp-blocks, wp-components, wp-core-data, wp-data, wp-editor, wp-element,
 * wp-i18n, wp-plugins). `PluginDocumentSettingPanel` is imported from
 * @wordpress/editor (available from 6.6). Block apiVersion 3 needs 6.3+.
 * A new handle must be reviewed against the floor before it is added.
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
        $version = (string) apply_filters( 'wpadc_detected_wp_version', $GLOBALS['wp_version'] );
        $version = (string) preg_replace( '/-.*$/', '', $version );
        return version_compare( $version, WPADC_MIN_WP, '>=' );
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
        if ( ! current_user_can( 'update_core' ) ) {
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

    public function show_notice(): void {
        // Only show to users who can update WordPress, and only until dismissed.
        if ( ! current_user_can( 'update_core' ) || $this->is_dismissed() ) {
            return;
        }
        $dismiss_url = wp_nonce_url(
            add_query_arg( self::DISMISS_ACTION, '1', admin_url( 'index.php' ) ),
            self::DISMISS_ACTION
        );
        printf(
            '<div class="notice notice-warning is-dismissible wpadc-wp-floor-notice" data-dismiss-url="%1$s"><p>%2$s</p></div>',
            esc_url( $dismiss_url ),
            wp_kses(
                sprintf(
                    /* translators: 1: update URL, 2: minimum WordPress version */
                    __( '<a href="%1$s">Update WordPress</a> to %2$s to use the block editor features.', 'wp-affiliate-disclosure' ),
                    esc_url( admin_url( 'update-core.php' ) ),
                    esc_html( WPADC_MIN_WP )
                ),
                array( 'a' => array( 'href' => array() ) )
            )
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
