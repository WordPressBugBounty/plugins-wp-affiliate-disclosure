<?php
declare(strict_types=1);
namespace WPADC\Blocks;

defined( 'ABSPATH' ) || exit;

use WPADC\Compat\VersionGate;
use WPADC\Styling\CssGenerator;

/**
 * Registers the affiliate-disclosure/notice block type.
 */
final class BlocksProvider {

    /** @var string Built block directory (block.json, index.asset.php, ...). */
    private $block_dir;

    /**
     * @param string $block_dir Built block directory. Default `build/Blocks/notice`
     *                          under the plugin; other values are for tests.
     */
    public function __construct( string $block_dir = '' ) {
        $this->block_dir = '' !== $block_dir ? $block_dir : WPADC_PATH . 'build/Blocks/notice';
    }

    public function register(): void {
        if ( ! VersionGate::is_supported() ) {
            return;
        }
        $block_dir = $this->block_dir;
        if ( ! is_readable( $block_dir . '/block.json' ) || ! is_readable( $block_dir . '/index.asset.php' ) ) {
            if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                error_log( 'WPADC: block build missing at ' . $block_dir );
            }
            do_action( 'wpadc_block_build_missing', $block_dir );
            return;
        }
        add_filter(
            'block_type_metadata',
            static function ( array $metadata ): array {
                if ( ( $metadata['name'] ?? '' ) === 'affiliate-disclosure/notice' ) {
                    $metadata['version'] = WPADC_VERSION;
                }
                return $metadata;
            }
        );
        $type = register_block_type( $block_dir );
        if ( ! $type instanceof \WP_Block_Type ) {
            return;
        }

        // Fix 04.9: also look for the plugin's own JSON translations in lang/.
        foreach ( (array) $type->editor_script_handles as $handle ) {
            wp_set_script_translations( $handle, 'wp-affiliate-disclosure', WPADC_PATH . 'lang' );
        }

        add_action( 'enqueue_block_editor_assets', [ self::class, 'enqueue_editor_data' ] );
        add_action( 'enqueue_block_assets', [ self::class, 'enqueue_editor_preset_css' ] );
    }

    /**
     * The block's editor script handle, or '' when the block is not registered.
     *
     * @return string
     */
    public static function editor_script_handle(): string {
        $type = \WP_Block_Type_Registry::get_instance()->get_registered( NoticeRenderer::BLOCK_NAME );
        if ( ! $type || empty( $type->editor_script_handles ) ) {
            return '';
        }
        return (string) reset( $type->editor_script_handles );
    }

    /**
     * `window.wpAdcBlock` (presets and templates) before the editor script
     * (fix 04.2). Runs on enqueue_block_editor_assets, so the user locale is final.
     */
    public static function enqueue_editor_data(): void {
        $handle = self::editor_script_handle();
        if ( '' === $handle ) {
            return;
        }
        wp_add_inline_script(
            $handle,
            'window.wpAdcBlock = ' . wp_json_encode( EditorData::build(), JSON_HEX_TAG | JSON_HEX_AMP ) . ';',
            'before'
        );
    }

    /**
     * The same preset and per-rule CSS as wp_head, inside the editor (also
     * the iframed canvas), so the block preview is styled by CSS rather than
     * a JS copy (fix 04.6). Admin only: the front end gets it from wp_head.
     */
    public static function enqueue_editor_preset_css(): void {
        if ( ! is_admin() ) {
            return;
        }
        $css = ( new CssGenerator() )->get_css();
        if ( '' === $css ) {
            return;
        }
        // The hook can run more than once per request (once more for the
        // iframed canvas, on a fresh WP_Styles); add the CSS once per registry.
        if ( wp_style_is( 'wpadc-block-presets', 'registered' ) ) {
            wp_enqueue_style( 'wpadc-block-presets' );
            return;
        }
        wp_register_style( 'wpadc-block-presets', false, [], WPADC_VERSION );
        wp_add_inline_style( 'wpadc-block-presets', $css );
        wp_enqueue_style( 'wpadc-block-presets' );
    }
}
