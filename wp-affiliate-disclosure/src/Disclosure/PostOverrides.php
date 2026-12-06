<?php
declare(strict_types=1);
namespace WPADC\Disclosure;

defined( 'ABSPATH' ) || exit;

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

    /** Skip reason: the per-post "Disable" toggle. */
    const SKIP_DISABLED = 'disabled';

    /** Skip reason: a disclosure block replaces the automatic disclosure. */
    const SKIP_BLOCK = 'block';

    /** Skip reason: the `wpadc_skip_auto_insertion` filter. */
    const SKIP_FILTER = 'filter';

    /** The four override meta keys. */
    const META_KEYS = array( self::META_DISABLE, self::META_TEXT, self::META_PLACEMENT, self::META_PRESET );

    /** @var bool */
    private static $registered = false;

    /**
     * Unsaved override values in effect for this request only, by post ID
     * then meta key (see with_unsaved()). Empty on every render.
     *
     * @var array<int,array<string,mixed>>
     */
    private static $unsaved = array();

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
        return '' !== self::skip_reason( $post_id );
    }

    /**
     * The one skip order (render path and Resolver alike): the per-post
     * toggle, then a disclosure block that renders ("block wins"), then the
     * `wpadc_skip_auto_insertion` filter. The first that applies is returned.
     *
     * @param int       $post_id Post ID.
     * @param bool|null $block   Whether a disclosure block shows, when the caller
     *                           already knows (Resolver); null asks block_present(),
     *                           only once the toggle is known to be off.
     * @return string '' or a SKIP_* reason.
     */
    public static function skip_reason( int $post_id, ?bool $block = null ): string {
        if ( self::is_disabled( $post_id ) ) {
            return self::SKIP_DISABLED;
        }

        if ( null === $block ? self::block_present( $post_id ) : $block ) {
            return self::SKIP_BLOCK;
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
        if ( apply_filters( 'wpadc_skip_auto_insertion', false, $post_id ) ) {
            return self::SKIP_FILTER;
        }
        return '';
    }

    /**
     * Whether the per-post "Disable" toggle is on and honoured for a post.
     *
     * @param int $post_id Post ID.
     */
    public static function is_disabled( int $post_id ): bool {
        return self::is_active( $post_id ) && (bool) self::meta( $post_id, self::META_DISABLE );
    }

    /**
     * Run a callback with unsaved override values in place of the stored
     * ones for one post (the editor's unsaved state, POST /rules/resolve).
     * Nothing is written; the previous values are back when it returns or
     * throws. Keys other than the four override keys are ignored; a key not
     * given keeps the stored value. Values are sanitized as on save.
     *
     * @param int      $post_id Post ID.
     * @param array    $values  Meta key => unsaved value.
     * @param callable $fn      Callback; its return value is returned.
     * @return mixed
     */
    public static function with_unsaved( int $post_id, array $values, callable $fn ) {
        $clean = array();
        foreach ( self::META_KEYS as $key ) {
            if ( array_key_exists( $key, $values ) ) {
                $clean[ $key ] = self::sanitize_unsaved( $key, $values[ $key ] );
            }
        }
        if ( array() === $clean || $post_id <= 0 ) {
            return $fn();
        }

        $had      = array_key_exists( $post_id, self::$unsaved );
        $previous = $had ? self::$unsaved[ $post_id ] : array();

        self::$unsaved[ $post_id ] = array_merge( $previous, $clean );
        try {
            return $fn();
        } finally {
            if ( $had ) {
                self::$unsaved[ $post_id ] = $previous;
            } else {
                unset( self::$unsaved[ $post_id ] );
            }
        }
    }

    /**
     * One override value: the unsaved one when with_unsaved() set it, else
     * the stored meta.
     *
     * @param int    $post_id Post ID.
     * @param string $key     Meta key.
     * @return mixed
     */
    private static function meta( int $post_id, string $key ) {
        if ( isset( self::$unsaved[ $post_id ] ) && array_key_exists( $key, self::$unsaved[ $post_id ] ) ) {
            return self::$unsaved[ $post_id ][ $key ];
        }
        return get_post_meta( $post_id, $key, true );
    }

    /**
     * Sanitize one unsaved value the way the registered meta stores it.
     *
     * @param string $key   Meta key.
     * @param mixed  $value Raw value.
     * @return mixed
     */
    private static function sanitize_unsaved( string $key, $value ) {
        if ( self::META_DISABLE === $key ) {
            return rest_sanitize_boolean( $value ) ? '1' : '';
        }
        if ( ! is_scalar( $value ) ) {
            return '';
        }
        if ( self::META_TEXT === $key ) {
            return wp_kses_post( (string) $value );
        }
        if ( self::META_PLACEMENT === $key ) {
            return PostMeta::normalize_placement( (string) $value );
        }
        return (string) $value;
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

        // kses at read as well as at save (PostMeta sanitize_callback): meta
        // written while the key was not registered for the post type (WXR
        // import, below the floor) never reaches the page raw.
        $text      = wp_kses_post( (string) self::meta( $post_id, self::META_TEXT ) );
        $placement = PostMeta::normalize_placement( (string) self::meta( $post_id, self::META_PLACEMENT ) );
        $preset    = (string) self::meta( $post_id, self::META_PRESET );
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
            // kses'd in get(), whatever wrote the meta.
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
