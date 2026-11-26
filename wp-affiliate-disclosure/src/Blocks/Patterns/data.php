<?php
declare(strict_types=1);

use WPADC\Templates\TemplateLibrary;

if ( ! function_exists( 'wpadc_get_block_patterns' ) ) {
    /**
     * Returns all affiliate-disclosure block pattern definitions (fix 04.7).
     * Called from PatternRegistrar::register_patterns() so text resolves in the
     * current locale on each load.
     *
     * The two template patterns store only the template id (D8), so inserted
     * blocks follow the library text. When `wpadc_block_pattern_text` changes a
     * pattern's text, the pattern stores that literal text instead (detached).
     *
     * @return array[]
     */
    function wpadc_get_block_patterns(): array {
        $definitions = [
            [
                'name'        => 'affiliate-disclosure/standard-ftc',
                'title'       => __( 'Standard FTC Disclosure', 'wp-affiliate-disclosure' ),
                'description' => __( 'General-purpose FTC affiliate disclosure with bordered notice styling.', 'wp-affiliate-disclosure' ),
                'keywords'    => [ 'disclosure', 'ftc', 'affiliate' ],
                'preset'      => 'boxed',
                'template'    => 'ftc',
                'text'        => TemplateLibrary::get_text( 'ftc', 'short' ),
            ],
            [
                'name'        => 'affiliate-disclosure/amazon-affiliate',
                'title'       => __( 'Amazon Affiliate Notice', 'wp-affiliate-disclosure' ),
                'description' => __( 'Amazon Associates Operating Agreement compliant disclosure.', 'wp-affiliate-disclosure' ),
                'keywords'    => [ 'amazon', 'associates', 'disclosure' ],
                'preset'      => 'boxed',
                'template'    => 'amazon',
                'text'        => TemplateLibrary::get_text( 'amazon', 'short' ),
            ],
            [
                'name'        => 'affiliate-disclosure/sponsored-header',
                'title'       => __( 'Sponsored Post Header', 'wp-affiliate-disclosure' ),
                'description' => __( 'High-visibility banner marking sponsored content. Place at the top of sponsored posts.', 'wp-affiliate-disclosure' ),
                'keywords'    => [ 'sponsored', 'ad', 'banner', 'disclosure' ],
                'preset'      => 'banner',
                'template'    => '',
                'text'        => __( 'This post is sponsored. The opinions expressed are my own and reflect my honest review of the product.', 'wp-affiliate-disclosure' ),
            ],
            [
                'name'        => 'affiliate-disclosure/minimal-inline',
                'title'       => __( 'Minimal Inline', 'wp-affiliate-disclosure' ),
                'description' => __( 'Subtle inline disclosure for less-emphatic placements.', 'wp-affiliate-disclosure' ),
                'keywords'    => [ 'inline', 'minimal', 'disclosure' ],
                'preset'      => 'inline',
                'template'    => '',
                'text'        => __( '(Affiliate links — I may earn a commission at no cost to you.)', 'wp-affiliate-disclosure' ),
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

            $attrs = [ 'preset' => $def['preset'] ];
            if ( '' !== $def['template'] && $text === $default_text ) {
                $attrs['template'] = $def['template'];
            } else {
                $attrs['text'] = $text;
            }

            $patterns[] = [
                'name'        => $def['name'],
                'title'       => $def['title'],
                'description' => $def['description'],
                'categories'  => [ 'affiliate-disclosure' ],
                'keywords'    => $def['keywords'],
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
