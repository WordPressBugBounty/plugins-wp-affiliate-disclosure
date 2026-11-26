<?php
declare(strict_types=1);
namespace WPADC\Disclosure;

use WPADC\Compat\VersionGate;
use WPADC\Editor\PostMeta;

/**
 * Per-post disclosure overrides and the v1.5 auto-insert skip checks (fix 03, D6).
 *
 * The v1.4 `the_content` callbacks in WPADC_Builder (priorities 5, 8, 11) are
 * the only automatic insert path. This helper plugs the v1.5 behaviour into
 * that path in two places:
 *
 *  - WPADC_Builder::should_inject_disclosure() calls should_skip() after the
 *    v1.4 guard (disable toggle, block present, wpadc_skip_auto_insertion).
 *  - The internal `wpadc_disclosure_statement/auto_rule` filter in
 *    WPADC_Disclosure_Statement::render() lets apply_to_rule() change a rule's
 *    text, preset class and position list for the post being rendered.
 *
 * A post without overrides runs exactly the v1.4 path. Registered only at or
 * above WPADC_MIN_WP (Plugin::register_v15_services()).
 */
final class PostOverrides {

    /** Internal v1.4 render-path hook (see includes/disclosure_statement/controller.php). */
    const AUTO_RULE_HOOK = 'wpadc_disclosure_statement/auto_rule';

    const META_DISABLE   = '_wpadc_disable_for_post';
    const META_TEXT      = '_wpadc_override_text';
    const META_PLACEMENT = '_wpadc_override_placement';
    const META_PRESET    = '_wpadc_override_preset';

    /** Positions the automatic path renders. Overrides never touch shortcode or widget output here. */
    const AUTO_POSITIONS = array( 'before-content', 'after-content', 'after_p1', 'after_p2', 'after_p3' );

    /** @var bool */
    private static $registered = false;

    /**
     * Attach the render-path filter. Called once from Plugin::register_v15_services().
     */
    public static function register(): void {
        if ( self::$registered ) {
            return;
        }
        add_filter( self::AUTO_RULE_HOOK, array( self::class, 'apply_to_rule' ), 10, 3 );
        self::$registered = true;
    }

    /**
     * Whether register() ran in this request (false below WPADC_MIN_WP).
     */
    public static function is_registered(): bool {
        return self::$registered;
    }

    /**
     * Whether per-post overrides are honoured for a post.
     *
     * When the `wpadc_override_active` filter returns false, all four override
     * meta keys (including `_wpadc_disable_for_post`) are ignored for that post.
     * Block detection and `wpadc_skip_auto_insertion` still apply.
     *
     * @param int $post_id Post ID.
     */
    public static function is_active( int $post_id ): bool {
        /**
         * Filters whether the per-post override meta is honoured for a post.
         *
         * @param bool $active  Default true.
         * @param int  $post_id Post ID.
         */
        return (bool) apply_filters( 'wpadc_override_active', true, $post_id );
    }

    /**
     * The v1.5 skip checks, in order. True means "no automatic disclosure".
     *
     * Called from WPADC_Builder::should_inject_disclosure(), so it may run up to
     * three times per `the_content` call (priorities 5, 8 and 11).
     *
     * @param int $post_id Post ID.
     */
    public static function should_skip( int $post_id ): bool {
        if ( self::is_active( $post_id ) && get_post_meta( $post_id, self::META_DISABLE, true ) ) {
            return true;
        }

        if ( self::block_present( $post_id ) ) {
            return true;
        }

        /**
         * Filters whether to skip the automatic disclosure for a post.
         *
         * May be called more than once per request for the same post (once per
         * v1.4 `the_content` callback); callbacks must be pure.
         *
         * @param bool $skip    Default false.
         * @param int  $post_id Post ID.
         */
        return (bool) apply_filters( 'wpadc_skip_auto_insertion', false, $post_id );
    }

    /**
     * Whether a disclosure block on the post replaces the automatic disclosure.
     *
     * The one place the content filter asks about block presence (D10). State
     * counts a notice block only when NoticeRenderer::will_render() is true and
     * any reusable block holding it is published and not password-protected
     * (fixes 06.1, 06.2), so an invalid block never suppresses the automatic
     * disclosure.
     *
     * @param int $post_id Post ID.
     */
    public static function block_present( int $post_id ): bool {
        return State::post_has_disclosure_block( $post_id );
    }

    /**
     * Validated override values for a post. Empty strings mean "no override"
     * (and all values are empty when is_active() is false).
     *
     * @param int $post_id Post ID.
     * @return array{text:string,placement:string,preset:string}
     */
    public static function get( int $post_id ): array {
        $empty = array(
            'text'      => '',
            'placement' => '',
            'preset'    => '',
        );
        if ( $post_id <= 0 || ! self::is_active( $post_id ) ) {
            return $empty;
        }

        $text      = (string) get_post_meta( $post_id, self::META_TEXT, true );
        $placement = PostMeta::normalize_placement( (string) get_post_meta( $post_id, self::META_PLACEMENT, true ) );
        $preset    = (string) get_post_meta( $post_id, self::META_PRESET, true );
        if ( ! in_array( $preset, PostMeta::VALID_PRESETS, true ) ) {
            $preset = '';
        }

        return array(
            'text'      => '' === trim( $text ) ? '' : $text,
            'placement' => $placement,
            'preset'    => $preset,
        );
    }

    /**
     * `wpadc_disclosure_statement/auto_rule` callback: apply the post's
     * overrides to one rule on the automatic path.
     *
     * Overrides apply to every rule evaluated for the post, not only the first
     * match. A placement override replaces the rule's whole position list, so
     * `shortcode` means "no automatic disclosure on this post".
     *
     * @param mixed  $rule     Rule array from the v1.4 model.
     * @param string $selected Position being rendered.
     * @param int    $post_id  Current post ID.
     * @return mixed
     */
    public static function apply_to_rule( $rule, $selected = '', $post_id = 0 ) {
        if ( ! is_array( $rule ) || ! in_array( (string) $selected, self::AUTO_POSITIONS, true ) ) {
            return $rule;
        }
        // Belt and braces for D5: below the floor the v1.4 path runs unchanged.
        if ( ! VersionGate::is_supported() ) {
            return $rule;
        }
        $overrides = self::get( (int) $post_id );

        if ( '' !== $overrides['text'] ) {
            // Already wp_kses_post at save (PostMeta sanitize_callback).
            $rule['disclosure_statement'] = $overrides['text'];
        }

        if ( 'custom' === $overrides['preset'] ) {
            // Drop the rule's stored named preset; its own .wpadc-rule-N CSS still applies.
            $rule['style_class']          = '';
            $rule['customize_appearance'] = 0;
        } elseif ( '' !== $overrides['preset'] ) {
            // The view gives style_class priority over the rule preset.
            $rule['style_class'] = 'wpadc-preset-' . $overrides['preset'];
        }

        if ( '' !== $overrides['placement'] ) {
            $rule['statement_position'] = $overrides['placement'];
        }

        return $rule;
    }
}
