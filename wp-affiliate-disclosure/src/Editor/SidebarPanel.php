<?php
declare(strict_types=1);
namespace WPADC\Editor;

final class SidebarPanel {

    /**
     * `window.wpAdcSidebar` (fix 04.2): preset and placement options from PHP,
     * labels for every rule placement (for the rule pills), whether the
     * user can open the rule builder, and the tier (premium placements are
     * disabled in the override select on free).
     *
     * @return array
     */
    public static function data(): array {
        $labels     = PostMeta::placement_labels();
        $placements = [];
        foreach ( PostMeta::VALID_PLACEMENTS as $slug ) {
            $placements[] = [
                'value' => $slug,
                'label' => $labels[ $slug ] ?? $slug,
            ];
        }

        return [
            'presets'         => \WPADC\Blocks\EditorData::sidebar_presets(),
            'placements'      => $placements,
            'placementLabels' => $labels,
            'canManageRules'  => current_user_can( 'manage_options' ),
            // Free tier (TC-D14): premium override placements are shown disabled.
            'isPremium'         => \WPADC\Compat\Tier::is_premium(),
            'premiumPlacements' => \WPADC\Compat\Tier::PREMIUM_PLACEMENTS,
        ];
    }

    public function register(): void {
        add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue' ) );
    }

    public function enqueue(): void {
        global $post;

        // Only enqueue on supported post types.
        if ( ! $post || ! in_array( $post->post_type, PostMeta::supported_post_types(), true ) ) {
            return;
        }

        $asset_file = WPADC_PATH . 'build/editor/sidebar.asset.php';
        $asset      = file_exists( $asset_file ) ? require $asset_file : [
            'dependencies' => [ 'wp-plugins', 'wp-edit-post', 'wp-element', 'wp-components', 'wp-data', 'wp-api-fetch', 'wp-i18n' ],
            'version'      => WPADC_VERSION,
        ];

        wp_enqueue_script(
            'wpadc-sidebar',
            WPADC_URL . 'build/editor/sidebar.js',
            $asset['dependencies'],
            $asset['version'],
            true
        );

        $sidebar_css = WPADC_PATH . 'build/editor/sidebar.css';
        if ( file_exists( $sidebar_css ) ) {
            wp_enqueue_style(
                'wpadc-sidebar-editor',
                WPADC_URL . 'build/editor/sidebar.css',
                [],
                WPADC_VERSION
            );
        }

        // Fix 04.9: JSON translations from the plugin's lang/ directory.
        wp_set_script_translations( 'wpadc-sidebar', 'wp-affiliate-disclosure', WPADC_PATH . 'lang' );

        wp_localize_script( 'wpadc-sidebar', 'wpAdcSidebar', self::data() );
    }
}
