<?php
declare(strict_types=1);
namespace WPADC\Blocks;

use WPADC\Disclosure\RuleResolver;
use WPADC\Disclosure\State;
use WPADC\Styling\CssGenerator;
use WPADC\Styling\Presets;
use WPADC\Templates\TemplateLibrary;

/**
 * Disclosure block renderer. The automatic (the_content) disclosure uses the
 * v1.4 markup from WPADC_Disclosure_Statement_View; the block keeps its own
 * markup (fix 03.1, D6).
 *
 * resolve() is the single place that decides whether a block produces output
 * and what it shows (fix 04.4, D8). render() and will_render() both go through
 * it, so the block render callback and block detection in State can never
 * disagree (fix 06.1, D10).
 */
final class NoticeRenderer {

    /** Registered block name. */
    const BLOCK_NAME = 'affiliate-disclosure/notice';

    /**
     * block.json attribute defaults. parse_blocks() omits attributes that equal
     * their default, so detection must merge these before resolving.
     */
    const DEFAULT_ATTRIBUTES = array(
        'text'       => '',
        'preset'     => 'boxed',
        'template'   => '',
        'ruleId'     => 0,
        'bindToRule' => false,
    );

    /**
     * Resolve a block's attributes to what it renders, or null when it renders
     * nothing. Pure: no output, no State marking, no dependence on the global
     * query (it runs inside `the_content` at priority 5 and in REST contexts).
     *
     * Precedence (fix 04.3): bound rule (published, non-empty text) > literal
     * non-empty `text` > `template` library text (resolved now, D8) > nothing.
     * Bound mode never falls back to the block's own text or preset.
     *
     * @param array          $attrs Block attributes (raw parse_blocks() attrs or render-callback attributes).
     * @param \WP_Block|null $block Block instance when rendering; null during detection.
     * @return array{text:string,preset:string,rule_id:int,attrs:array}|null
     *         `attrs` is the default-merged, filtered attribute array.
     */
    public static function resolve( array $attrs, $block = null ): ?array {
        // Validate against block.json exactly as core does before rendering
        // (invalid values revert to their defaults), so raw parse_blocks()
        // attributes and render-callback attributes resolve identically.
        $type = \WP_Block_Type_Registry::get_instance()->get_registered( self::BLOCK_NAME );
        if ( $type instanceof \WP_Block_Type ) {
            $attrs = $type->prepare_attributes_for_render( $attrs );
        }
        $attrs = array_merge( self::DEFAULT_ATTRIBUTES, $attrs );

        /**
         * Filters the notice block's attributes before they are resolved.
         * Applies to rendering and to block detection alike.
         *
         * @param array          $attrs Default-merged block attributes.
         * @param \WP_Block|null $block Block instance, or null during detection.
         */
        $filtered = apply_filters( 'wpadc_block_attributes', $attrs, $block );
        $attrs    = is_array( $filtered ) ? array_merge( self::DEFAULT_ATTRIBUTES, $filtered ) : $attrs;

        // Strict types: only a real boolean binds and only an integer is a rule ID.
        if ( true === $attrs['bindToRule'] ) {
            /**
             * Filters the rule a bound notice block reads.
             *
             * @param int   $rule_id Rule (wpadc post) ID from the block.
             * @param array $attrs   Block attributes.
             */
            $rule_id = (int) apply_filters( 'wpadc_block_rule_id', is_int( $attrs['ruleId'] ) ? $attrs['ruleId'] : 0, $attrs );
            $rule    = $rule_id > 0 ? RuleResolver::find( $rule_id ) : null;
            if ( ! $rule || self::is_blank( $rule->text ) ) {
                return null;
            }
            return array(
                'text'    => $rule->text,
                'preset'  => $rule->preset,
                'rule_id' => $rule->id,
                'attrs'   => $attrs,
            );
        }

        $text = is_string( $attrs['text'] ) ? $attrs['text'] : '';
        if ( self::is_blank( $text ) ) {
            $template = is_string( $attrs['template'] ) ? $attrs['template'] : '';
            $text     = '' !== $template ? TemplateLibrary::get_text( $template, 'short' ) : '';
        }
        if ( self::is_blank( $text ) ) {
            return null;
        }

        $preset = is_string( $attrs['preset'] ) ? $attrs['preset'] : '';

        return array(
            'text'    => $text,
            'preset'  => '' !== $preset ? $preset : 'boxed',
            'rule_id' => 0,
            'attrs'   => $attrs,
        );
    }

    /**
     * Whether a block with these attributes produces output. Exactly
     * `null !== resolve( $attrs )` (D10); used by State block detection.
     *
     * @param array $attrs Block attributes.
     * @return bool
     */
    public static function will_render( array $attrs ): bool {
        return null !== self::resolve( $attrs );
    }

    /**
     * Whether disclosure text is empty once tags, entities and whitespace
     * (including non-breaking spaces) are removed. `<p>&nbsp;</p>` is blank.
     *
     * @param string $text Text or HTML.
     * @return bool
     */
    private static function is_blank( string $text ): bool {
        $plain = html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        $plain = preg_replace( '/[\s\x{00A0}\x{200B}\x{FEFF}]+/u', '', $plain );
        if ( null === $plain ) {
            // Invalid UTF-8: fall back to a plain trim.
            $plain = trim( wp_strip_all_tags( $text ) );
        }
        return '' === $plain;
    }

    /**
     * Wrapper classes: `wpadc-disclosure`, `wpadc-preset-{slug}` (when the
     * slug is non-empty) and `wpadc-rule-{id}` (bound blocks). The alignment
     * class comes from core's `align` block support (fix 04.4).
     *
     * @param array $resolved resolve() result.
     * @return string
     */
    private static function classes( array $resolved ): string {
        $classes = [ 'wpadc-disclosure' ];
        $preset  = sanitize_html_class( (string) $resolved['preset'] );
        if ( '' !== $preset ) {
            $classes[] = 'wpadc-preset-' . $preset;
        }
        if ( $resolved['rule_id'] > 0 ) {
            $classes[] = 'wpadc-rule-' . (int) $resolved['rule_id'];
        }
        return implode( ' ', $classes );
    }

    /**
     * Inline style, without margin: the head CSS supplies the preset margin
     * for unaligned blocks, alignment classes keep the theme's margins, and
     * the block's own spacing support adds user margins (fix 04.4).
     *
     * A bound rule with a built-in preset gets that preset (as the head CSS
     * combo selector does); a bound rule with `custom` or no preset gets the
     * rule's own style. A standalone `custom` preset has no style.
     *
     * @param array $resolved resolve() result.
     * @return string
     */
    private static function inline_style( array $resolved ): string {
        $preset = (string) $resolved['preset'];
        if ( null !== Presets::get( $preset ) ) {
            return CssGenerator::inline_style_for_preset( $preset, [ 'margin' => false ] );
        }
        if ( $resolved['rule_id'] > 0 ) {
            return CssGenerator::inline_style_for_rule( (int) $resolved['rule_id'], [ 'margin' => false ] );
        }
        return '';
    }

    /**
     * Wrapper attribute string. Inside a block render this goes through
     * get_block_wrapper_attributes(), so `className`, spacing (margin) and the
     * generated class reach the markup; called outside a block render (tests,
     * direct calls) it builds the same class/style/id by hand.
     *
     * @param array          $resolved resolve() result.
     * @param \WP_Block|null $block    Block instance.
     * @return string
     */
    private static function wrapper_attributes( array $resolved, $block ): string {
        $extra  = [
            'class' => self::classes( $resolved ),
            'style' => self::inline_style( $resolved ),
        ];
        $anchor = isset( $resolved['attrs']['anchor'] ) && is_string( $resolved['attrs']['anchor'] )
            ? $resolved['attrs']['anchor']
            : '';
        if ( '' !== $anchor ) {
            // Core applies `anchor` server-side only from WP 7.0.
            $extra['id'] = $anchor;
        }

        $current = \WP_Block_Supports::$block_to_render;
        if ( $block instanceof \WP_Block && is_array( $current ) && self::BLOCK_NAME === ( $current['blockName'] ?? '' ) ) {
            return get_block_wrapper_attributes( array_filter( $extra, 'strlen' ) );
        }

        // Outside a block render there are no block supports: add the
        // supported alignment class by hand so the markup matches.
        $align = isset( $resolved['attrs']['align'] ) ? $resolved['attrs']['align'] : '';
        if ( 'wide' === $align || 'full' === $align ) {
            $extra['class'] .= ' align' . $align;
        }

        $out = [];
        foreach ( $extra as $name => $value ) {
            if ( '' !== $value ) {
                $out[] = $name . '="' . esc_attr( $value ) . '"';
            }
        }
        return implode( ' ', $out );
    }

    /**
     * Full block render callback — called from src/Blocks/notice/render.php.
     *
     * @param array          $attributes Block attributes.
     * @param string         $content    Inner content (unused for this block).
     * @param \WP_Block|null $block      Block object.
     * @return string
     */
    public static function render( array $attributes, string $content = '', $block = null ): string {
        $resolved = self::resolve( $attributes, $block );
        if ( null === $resolved ) {
            // Nothing to show (empty text, unknown template, missing/unpublished rule).
            // The post is not marked, so the automatic disclosure still runs (D10).
            return '';
        }

        // The post is marked from the block's final output, after this
        // method's `wpadc_block_render` filter and core's `render_block`
        // filters (block visibility), and only when that output is visible.
        State::track_render();

        $html = '<div ' . self::wrapper_attributes( $resolved, $block ) . '>'
            . wpautop( wp_kses_post( $resolved['text'] ) )
            . '</div>';

        /** Filters the block's rendered HTML. */
        return (string) apply_filters( 'wpadc_block_render', $html, $attributes );
    }
}
