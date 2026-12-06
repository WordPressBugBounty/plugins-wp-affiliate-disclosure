<?php
declare(strict_types=1);
namespace WPADC\Editor;

defined( 'ABSPATH' ) || exit;

/**
 * Registers post meta keys for per-post disclosure overrides.
 * All four keys are show_in_rest=true so the block editor can read/write them,
 * returned in the `edit` context only (hide_in_view_context()). Who may write
 * them: user_can_override() (filter `wpadc_override_capability`).
 *
 * Placement values use the hyphen form of the v1.4 rule positions
 * (`before-content`, `after-content`), because PostOverrides copies the value
 * straight into the rule's position list. The underscore aliases
 * `before_content` / `after_content` are accepted on write and stored in the
 * hyphen form (fix 03.5).
 */
final class PostMeta {

    /** Valid placement values (empty string = use rule default). Owned by Rule (fix 04.2). */
    const VALID_PLACEMENTS = \WPADC\Disclosure\Rule::OVERRIDE_PLACEMENTS;

    /** Input-only aliases, normalized to the hyphen form on write. */
    const PLACEMENT_ALIASES = \WPADC\Disclosure\Rule::PLACEMENT_ALIASES;

    /** Valid preset values (empty string = use rule default). Owned by Presets (fix 04.2). */
    const VALID_PRESETS = [ ...\WPADC\Styling\Presets::SLUGS, \WPADC\Styling\Presets::MATCH, \WPADC\Styling\Presets::CUSTOM ];

    /** Option caching the post types named by rules (fix 03.6). Not autoloaded. */
    const RULE_TYPES_OPTION = 'wpadc_rule_post_types';

    /** Rule statuses whose post types count (same list as export/backup, D11). */
    const RULE_STATUSES = \WPADC\Disclosure\Rule::STATUSES;

    public function register(): void {
        $post_types = self::supported_post_types();
        foreach ( $post_types as $post_type ) {
            $post_type = (string) $post_type;
            if ( '' === $post_type || ! post_type_exists( $post_type ) ) {
                continue;
            }
            // Core only exposes registered meta in REST for types with custom-fields support.
            if ( ! post_type_supports( $post_type, 'custom-fields' ) ) {
                add_post_type_support( $post_type, 'custom-fields' );
            }
            $this->register_for_post_type( $post_type );
        }
        self::register_write_gate();
    }

    /**
     * Free tier: refuse a new premium `_wpadc_override_placement` on every
     * write path that is not the REST one (XML-RPC `custom_fields`, direct
     * add/update by a signed-in user). Same rule as gate_premium_placement():
     * a value equal to the one stored is kept. Writes with no signed-in user
     * (cron, WP-CLI without --user, site code) are not gated. Idempotent.
     */
    public static function register_write_gate(): void {
        add_filter( 'add_post_metadata', [ self::class, 'gate_add_placement' ], 10, 4 );
        add_filter( 'update_post_metadata', [ self::class, 'gate_update_placement' ], 10, 4 );
        add_filter( 'update_post_metadata_by_mid', [ self::class, 'gate_update_placement_by_mid' ], 10, 4 );
    }

    /**
     * `add_post_metadata` short-circuit (see register_write_gate()).
     *
     * @param mixed      $check      Null, or another filter's result.
     * @param int|string $object_id  Post ID.
     * @param string     $meta_key   Meta key.
     * @param mixed      $meta_value Value, already through sanitize_meta().
     * @return mixed False to refuse, else $check.
     */
    public static function gate_add_placement( $check, $object_id, $meta_key, $meta_value ) {
        return self::refuses_placement( (int) $object_id, (string) $meta_key, $meta_value ) ? false : $check;
    }

    /**
     * `update_post_metadata` short-circuit (see register_write_gate()).
     *
     * @param mixed      $check      Null, or another filter's result.
     * @param int|string $object_id  Post ID.
     * @param string     $meta_key   Meta key.
     * @param mixed      $meta_value Value, already through sanitize_meta().
     * @return mixed False to refuse, else $check.
     */
    public static function gate_update_placement( $check, $object_id, $meta_key, $meta_value ) {
        return self::refuses_placement( (int) $object_id, (string) $meta_key, $meta_value ) ? false : $check;
    }

    /**
     * `update_post_metadata_by_mid` short-circuit (XML-RPC updates an existing
     * row by its meta ID). Runs before sanitize_meta(), so the value is
     * normalized here.
     *
     * @param mixed        $check      Null, or another filter's result.
     * @param int|string   $meta_id    Meta ID.
     * @param mixed        $meta_value Raw value.
     * @param string|false $meta_key   New key, or false to keep the row's key.
     * @return mixed False to refuse, else $check.
     */
    public static function gate_update_placement_by_mid( $check, $meta_id, $meta_value, $meta_key = false ) {
        $row = get_metadata_by_mid( 'post', (int) $meta_id );
        if ( ! $row || ! isset( $row->post_id ) ) {
            return $check;
        }
        $key = is_string( $meta_key ) ? $meta_key : (string) $row->meta_key;
        return self::refuses_placement( (int) $row->post_id, $key, $meta_value ) ? false : $check;
    }

    /**
     * Whether a write of `$value` to `$meta_key` on a post must be refused:
     * the placement key, the free tier, a signed-in user, a premium placement
     * that differs from the stored one.
     *
     * @param int    $post_id  Post ID.
     * @param string $meta_key Meta key.
     * @param mixed  $value    Value.
     */
    private static function refuses_placement( int $post_id, string $meta_key, $value ): bool {
        if ( \WPADC\Disclosure\PostOverrides::META_PLACEMENT !== $meta_key || get_current_user_id() <= 0 ) {
            return false;
        }
        $value = self::normalize_placement( $value );
        if ( ! \WPADC\Compat\Tier::is_premium_placement( $value ) || \WPADC\Compat\Tier::is_premium() ) {
            return false;
        }
        return $value !== self::normalize_placement( get_post_meta( $post_id, $meta_key, true ) );
    }

    /**
     * `auth_callback` of the four override keys: the user holds the override
     * capability on the post.
     *
     * @param bool       $allowed   Core's default (false for protected keys).
     * @param string     $meta_key  Meta key.
     * @param int|string $object_id Post ID.
     * @param int|string $user_id   User being checked (the current user in practice).
     */
    public static function auth_override( $allowed, $meta_key, $object_id, $user_id = 0 ): bool {
        $user_id = (int) $user_id > 0 ? (int) $user_id : get_current_user_id();
        return self::user_can_override( $user_id, (int) $object_id, (string) $meta_key );
    }

    /**
     * Whether a user may remove or change a post's automatic disclosure:
     * write the override meta, or (through a synced pattern they wrote, see
     * State) put a disclosure block on it.
     *
     * Filters:
     * - `wpadc_override_capability` (below) picks the capability, checked as
     *   `user_can( $user_id, $cap, $post_id )`. Default `edit_post`; return
     *   e.g. `edit_others_posts` or `manage_options` so only editors or admins
     *   may write the four override meta keys (turn the disclosure off for
     *   the post, or change its text, placement or style) or replace it
     *   through a notice block in a synced pattern.
     * - Scope: it does not cover a notice block written into the post content
     *   itself. Anyone who can edit the post can add one, and a notice block
     *   that renders replaces the automatic disclosure (State). Restrict who
     *   may insert the `affiliate-disclosure/notice` block (for example with
     *   core's `allowed_block_types_all` filter), or return `false` from
     *   `wpadc_post_has_disclosure_block`, to keep the automatic disclosure.
     * - `wpadc_post_has_disclosure_block` (State) still decides, last, whether
     *   a block on the post replaces the automatic disclosure.
     *
     * @param int    $user_id User ID.
     * @param int    $post_id Post the disclosure belongs to.
     * @param string $context The override meta key, or `synced_pattern`.
     */
    public static function user_can_override( int $user_id, int $post_id, string $context ): bool {
        if ( $user_id <= 0 || $post_id <= 0 ) {
            return false;
        }
        /**
         * Filters the capability a user needs on a post to override its
         * automatic disclosure (write `_wpadc_disable_for_post`,
         * `_wpadc_override_text`, `_wpadc_override_placement` or
         * `_wpadc_override_preset`), and that the author of a synced pattern
         * needs on the host post for a disclosure block in the pattern to
         * replace the automatic disclosure. It does not cover a disclosure
         * block written into the post content itself: anyone who can edit
         * the post can add one, and it replaces the automatic disclosure.
         *
         * @param string $cap     Capability, checked with the post ID. Default 'edit_post'.
         * @param int    $post_id Post ID.
         * @param string $context The meta key, or 'synced_pattern'.
         * @param int    $user_id User ID.
         */
        $cap = apply_filters( 'wpadc_override_capability', 'edit_post', $post_id, $context, $user_id );
        if ( ! is_string( $cap ) || '' === $cap ) {
            $cap = 'edit_post';
        }
        return user_can( $user_id, $cap, $post_id );
    }

    /**
     * `sanitize_callback` of `_wpadc_disable_for_post`: '1' or ''.
     *
     * @param mixed $value Raw value.
     */
    public static function sanitize_disable( $value ): string {
        return ( is_scalar( $value ) && rest_sanitize_boolean( $value ) ) ? '1' : '';
    }

    /**
     * `rest_prepare_{$post_type}`: drop the four override keys from `meta`
     * unless the request is in the `edit` context (the block editor and the
     * sidebar read in it). Anonymous and view reads never see them.
     *
     * @param mixed $response Response.
     * @param mixed $post     Post.
     * @param mixed $request  Request.
     * @return mixed
     */
    public static function hide_in_view_context( $response, $post, $request ) {
        if ( ! $response instanceof \WP_REST_Response || ( $request instanceof \WP_REST_Request && 'edit' === $request['context'] ) ) {
            return $response;
        }
        $data = $response->get_data();
        if ( ! is_array( $data ) || ! isset( $data['meta'] ) || ! is_array( $data['meta'] ) ) {
            return $response;
        }
        foreach ( \WPADC\Disclosure\PostOverrides::META_KEYS as $key ) {
            unset( $data['meta'][ $key ] );
        }
        $response->set_data( $data );
        return $response;
    }

    /**
     * Map a placement value to its canonical (hyphen) form.
     *
     * @param mixed $value Raw value.
     * @return string A value from VALID_PLACEMENTS, or '' when invalid or empty.
     */
    public static function normalize_placement( $value ): string {
        if ( ! is_string( $value ) ) {
            return '';
        }
        $value = trim( $value );
        if ( isset( self::PLACEMENT_ALIASES[ $value ] ) ) {
            $value = self::PLACEMENT_ALIASES[ $value ];
        }
        return in_array( $value, self::VALID_PLACEMENTS, true ) ? $value : '';
    }

    /**
     * Translated labels for every rule placement (Rule::PLACEMENTS), keyed by
     * slug. Used by the editor sidebar for the override select and the rule
     * pills (fix 04.2, 04.8).
     *
     * @return array<string,string>
     */
    public static function placement_labels(): array {
        return [
            'before-content' => __( 'Before content', 'wp-affiliate-disclosure' ),
            'after-content'  => __( 'After content', 'wp-affiliate-disclosure' ),
            'after_p1'       => __( 'After paragraph 1', 'wp-affiliate-disclosure' ),
            'after_p2'       => __( 'After paragraph 2', 'wp-affiliate-disclosure' ),
            'after_p3'       => __( 'After paragraph 3', 'wp-affiliate-disclosure' ),
            'shortcode'      => __( 'Shortcode only', 'wp-affiliate-disclosure' ),
            'widget'         => __( 'Widget', 'wp-affiliate-disclosure' ),
        ];
    }

    /**
     * Post types that support disclosure overrides: post, page and every post
     * type a rule targets (if it exists, is in REST and supports the editor),
     * then the `wpadc_supported_post_types` filter.
     *
     * @return string[]
     */
    public static function supported_post_types(): array {
        $types = [ 'post', 'page' ];
        foreach ( self::rule_post_types() as $type ) {
            if ( in_array( $type, $types, true ) || ! post_type_exists( $type ) ) {
                continue;
            }
            $object = get_post_type_object( $type );
            if ( $object && ! empty( $object->show_in_rest ) && post_type_supports( $type, 'editor' ) ) {
                $types[] = $type;
            }
        }
        return (array) apply_filters( 'wpadc_supported_post_types', $types );
    }

    /**
     * Post types named in `_wpadc_post_type` of any rule (cached in an option).
     *
     * @return string[]
     */
    public static function rule_post_types(): array {
        $cached = get_option( self::RULE_TYPES_OPTION, false );
        if ( is_array( $cached ) ) {
            return array_values( array_filter( array_map( 'strval', $cached ) ) );
        }
        return self::flush_rule_post_types();
    }

    /**
     * Rebuild the cached rule post-type list. Also called after an import commit (fix 05).
     *
     * @return string[] The new list.
     */
    public static function flush_rule_post_types(): array {
        $rule_ids = get_posts( [
            'post_type'              => 'wpadc',
            'post_status'            => self::RULE_STATUSES,
            'posts_per_page'         => -1,
            'fields'                 => 'ids',
            'no_found_rows'          => true,
            'suppress_filters'       => true,
            'update_post_term_cache' => false,
        ] );

        $types = [];
        foreach ( $rule_ids as $rule_id ) {
            $raw = (string) get_post_meta( (int) $rule_id, '_wpadc_post_type', true );
            foreach ( explode( ',', $raw ) as $type ) {
                $type = sanitize_key( $type );
                if ( '' !== $type && ! in_array( $type, $types, true ) ) {
                    $types[] = $type;
                }
            }
        }

        update_option( self::RULE_TYPES_OPTION, $types, false );
        return $types;
    }

    /**
     * Invalidate the rule post-type cache when rules or their post-type meta change.
     * Registered from Plugin::register_v15_services().
     */
    public static function register_cache_hooks(): void {
        add_action( 'save_post_wpadc', [ self::class, 'invalidate_rule_post_types' ] );
        foreach ( [ 'deleted_post', 'trashed_post', 'untrashed_post' ] as $hook ) {
            add_action( $hook, [ self::class, 'maybe_invalidate_for_post' ], 10, 2 );
        }
        foreach ( [ 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ] as $hook ) {
            add_action( $hook, [ self::class, 'maybe_invalidate_for_meta' ], 10, 3 );
        }
    }

    /**
     * Drop the cache; the next supported_post_types() call rebuilds it.
     */
    public static function invalidate_rule_post_types(): void {
        delete_option( self::RULE_TYPES_OPTION );
    }

    /**
     * @param int|string    $post_id Post ID.
     * @param \WP_Post|mixed $post   Post object when the hook passes one.
     */
    public static function maybe_invalidate_for_post( $post_id, $post = null ): void {
        $type = $post instanceof \WP_Post ? $post->post_type : get_post_type( (int) $post_id );
        if ( 'wpadc' === $type ) {
            self::invalidate_rule_post_types();
        }
    }

    /**
     * @param mixed      $meta_ids  Meta ID(s).
     * @param int|string $object_id Post ID.
     * @param string     $meta_key  Meta key.
     */
    public static function maybe_invalidate_for_meta( $meta_ids, $object_id, $meta_key ): void {
        if ( '_wpadc_post_type' === $meta_key ) {
            self::invalidate_rule_post_types();
        }
    }

    /**
     * `rest_pre_insert_{$post_type}`: on the free tier, refuse a REST write
     * that sets `_wpadc_override_placement` to a premium placement
     * (after_p1..3, shortcode) with 403 `wpadc_premium_required`. Runs before
     * the post or any meta is written, so nothing changes.
     *
     * Allowed on free: '' (clear), before-content, after-content and their
     * underscore aliases, invalid values (left to the schema's 400), and a
     * value equal to the one already stored (the editor resends all meta on
     * save, so a value kept from a premium licence must not block the save).
     * Rendering is never gated: stored values keep rendering.
     *
     * @param \stdClass|\WP_Error $prepared_post Post prepared for the database.
     * @param \WP_REST_Request    $request       Request.
     * @return \stdClass|\WP_Error
     */
    public static function gate_premium_placement( $prepared_post, $request ) {
        if ( is_wp_error( $prepared_post ) || ! $request instanceof \WP_REST_Request ) {
            return $prepared_post;
        }
        $meta = $request->get_param( 'meta' );
        if ( ! is_array( $meta ) || ! array_key_exists( \WPADC\Disclosure\PostOverrides::META_PLACEMENT, $meta ) ) {
            return $prepared_post;
        }
        $value = self::normalize_placement( $meta[ \WPADC\Disclosure\PostOverrides::META_PLACEMENT ] );
        if ( ! \WPADC\Compat\Tier::is_premium_placement( $value ) || \WPADC\Compat\Tier::is_premium() ) {
            return $prepared_post;
        }
        $post_id = isset( $prepared_post->ID ) ? (int) $prepared_post->ID : 0;
        if ( $post_id > 0 && $value === (string) get_post_meta( $post_id, \WPADC\Disclosure\PostOverrides::META_PLACEMENT, true ) ) {
            return $prepared_post;
        }
        return new \WP_Error(
            'wpadc_premium_required',
            __( 'After-paragraph and Shortcode override placements require the premium version.', 'wp-affiliate-disclosure' ),
            [ 'status' => 403 ]
        );
    }

    private function register_for_post_type( string $post_type ): void {
        // Disable auto-disclosure for this post.
        register_post_meta( $post_type, '_wpadc_disable_for_post', [
            'show_in_rest'      => true,
            'single'            => true,
            'type'              => 'boolean',
            'default'           => false,
            // A clean '1' / '' whatever the writer (XML-RPC custom_fields sent any string).
            'sanitize_callback' => [ self::class, 'sanitize_disable' ],
            'auth_callback'     => [ self::class, 'auth_override' ],
        ] );

        // Override disclosure text.
        register_post_meta( $post_type, '_wpadc_override_text', [
            'show_in_rest'      => true,
            'single'            => true,
            'type'              => 'string',
            'default'           => '',
            'sanitize_callback' => 'wp_kses_post',
            'auth_callback'     => [ self::class, 'auth_override' ],
        ] );

        // Override disclosure placement. Invalid values are rejected by the REST
        // schema (400 rest_invalid_param); aliases are stored in the hyphen form.
        register_post_meta( $post_type, '_wpadc_override_placement', [
            'show_in_rest'      => [
                'schema' => [
                    'type' => 'string',
                    'enum' => array_merge( [ '' ], self::VALID_PLACEMENTS, array_keys( self::PLACEMENT_ALIASES ) ),
                ],
            ],
            'single'            => true,
            'type'              => 'string',
            'default'           => '',
            'sanitize_callback' => [ self::class, 'normalize_placement' ],
            'auth_callback'     => [ self::class, 'auth_override' ],
        ] );

        // Free tier (TC-D14): premium placements are refused before the post is saved.
        add_filter( 'rest_pre_insert_' . $post_type, [ self::class, 'gate_premium_placement' ], 10, 2 );

        // The override keys are editor data: only the `edit` context shows them.
        add_filter( 'rest_prepare_' . $post_type, [ self::class, 'hide_in_view_context' ], 10, 3 );

        // Override disclosure preset.
        register_post_meta( $post_type, '_wpadc_override_preset', [
            'show_in_rest'      => [
                'schema' => [
                    'type' => 'string',
                    'enum' => array_merge( [ '' ], self::VALID_PRESETS ),
                ],
            ],
            'single'            => true,
            'type'              => 'string',
            'default'           => '',
            'sanitize_callback' => function( $value ) {
                return in_array( $value, self::VALID_PRESETS, true ) ? $value : '';
            },
            'auth_callback'     => [ self::class, 'auth_override' ],
        ] );
    }
}
