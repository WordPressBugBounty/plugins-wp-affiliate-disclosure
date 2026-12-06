<?php
declare(strict_types=1);
namespace WPADC\Blocks\Patterns;

defined( 'ABSPATH' ) || exit;

use WPADC\Blocks\NoticeRenderer;
use WPADC\Compat\VersionGate;

/**
 * Registers the affiliate-disclosure block pattern category and its 2 patterns.
 */
final class PatternRegistrar {

    public function register(): void {
        if ( ! VersionGate::is_supported() ) {
            return;
        }
        // Fix 04.7: patterns (and their category) only when the block exists,
        // e.g. not when the block build is missing. Plugin registers this on
        // `init` priority 11, after the block (priority 10).
        if ( ! \WP_Block_Type_Registry::get_instance()->is_registered( NoticeRenderer::BLOCK_NAME ) ) {
            return;
        }
        $this->register_category();
        $this->register_patterns();
    }

    public function register_category(): void {
        register_block_pattern_category(
            'affiliate-disclosure',
            [ 'label' => __( 'WP Affiliate Disclosure', 'wp-affiliate-disclosure' ) ]
        );
    }

    public function register_patterns(): void {
        // data.php is included here so TemplateLibrary::get_text() runs at registration time.
        require_once __DIR__ . '/data.php';

        /**
         * Filters the block patterns before they are registered.
         *
         * @param array[] $patterns Pattern definitions (name, title, description, categories, blockTypes, keywords, content).
         */
        $patterns = (array) apply_filters( 'wpadc_block_patterns', wpadc_get_block_patterns() );

        foreach ( $patterns as $pattern ) {
            if ( ! is_array( $pattern ) || empty( $pattern['name'] ) ) {
                continue;
            }
            register_block_pattern( (string) $pattern['name'], $pattern );
        }
    }
}
