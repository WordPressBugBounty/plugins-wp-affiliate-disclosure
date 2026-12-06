<?php
declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

use WPADC\Templates\TemplateLibrary;

if ( ! function_exists( 'wpadc_get_block_patterns' ) ) {
    /**
     * Returns the affiliate-disclosure block pattern definitions (fix 04.7, ED-18):
     * "FTC disclosure" and "Amazon Associates disclosure". The 1.5 patterns
     * "Sponsored Post Header" and "Minimal Inline" are no longer registered;
     * blocks inserted from them keep rendering (ED-20).
     * Called from PatternRegistrar::register_patterns() so text resolves in the
     * current locale on each load.
     *
     * Both patterns store only the template id (D8), so inserted blocks follow
     * the library text, and start on the site style (`preset: ""`, ED-4). When
     * `wpadc_block_pattern_text` changes a pattern's text, the pattern stores
     * that literal text instead (detached).
     *
     * @return array[]
     */
    function wpadc_get_block_patterns(): array {
        $definitions = [
            [
                'name'        => 'affiliate-disclosure/standard-ftc',
                'title'       => __( 'FTC disclosure', 'wp-affiliate-disclosure' ),
                'description' => __( 'A general affiliate disclosure for any programme.', 'wp-affiliate-disclosure' ),
                'keywords'    => [ 'affiliate', 'disclosure', 'ftc', 'notice' ],
                'template'    => 'ftc',
                'text'        => TemplateLibrary::get_text( 'ftc', 'short' ),
            ],
            [
                'name'        => 'affiliate-disclosure/amazon-affiliate',
                'title'       => __( 'Amazon Associates disclosure', 'wp-affiliate-disclosure' ),
                'description' => __( 'The sentence the Amazon Associates agreement asks for.', 'wp-affiliate-disclosure' ),
                'keywords'    => [ 'affiliate', 'disclosure', 'amazon', 'associates', 'notice' ],
                'template'    => 'amazon',
                'text'        => TemplateLibrary::get_text( 'amazon', 'short' ),
            ],
        ];

        $patterns = [];
        foreach ( $definitions as $def ) {
            $default_text = (string) $def['text'];

            /**
             * Filters a block pattern's disclosure text.
             *
             * For the template patterns, returning anything other than the
             * default makes the pattern store literal text instead of the
             * template id.
             *
             * @param string $default_text Pattern text (template short text, or the literal copy).
             * @param string $slug         Pattern name, e.g. `affiliate-disclosure/amazon-affiliate`.
             */
            $text = (string) apply_filters( 'wpadc_block_pattern_text', $default_text, $def['name'] );

            $attrs = [ 'preset' => '' ];
            if ( $text === $default_text ) {
                $attrs['template'] = $def['template'];
            } else {
                $attrs['text'] = $text;
            }

            $patterns[] = [
                'name'        => $def['name'],
                'title'       => $def['title'],
                'description' => $def['description'],
                'categories'  => [ 'affiliate-disclosure' ],
                'blockTypes'  => [ 'affiliate-disclosure/notice' ],
                'keywords'    => $def['keywords'],
                // A narrow preview keeps the one-paragraph box readable in the inserter.
                'viewportWidth' => 640,
                // serialize_block() escapes `--`, `<` and `>` inside the comment JSON.
                'content'     => serialize_block( [
                    'blockName'    => 'affiliate-disclosure/notice',
                    'attrs'        => $attrs,
                    'innerBlocks'  => [],
                    'innerHTML'    => '',
                    'innerContent' => [],
                ] ),
            ];
        }

        return $patterns;
    }
}
