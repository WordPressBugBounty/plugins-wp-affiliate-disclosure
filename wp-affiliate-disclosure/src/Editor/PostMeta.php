<?php
declare(strict_types=1);
namespace WPADC\Editor;

/**
 * Registers post meta keys for per-post disclosure overrides.
 * All four keys are show_in_rest=true so the block editor can read/write them.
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
    const VALID_PRESETS = [ ...\WPADC\Styling\Presets::SLUGS, \WPADC\Styling\Presets::CUSTOM ];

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
            'auth_callback'     => function( $allowed, $meta_key, $object_id ) {
                return current_user_can( 'edit_post', $object_id );
            },
        ] );

        // Override disclosure text.
        register_post_meta( $post_type, '_wpadc_override_text', [
            'show_in_rest'      => true,
            'single'            => true,
            'type'              => 'string',
            'default'           => '',
            'sanitize_callback' => 'wp_kses_post',
            'auth_callback'     => function( $allowed, $meta_key, $object_id ) {
                return current_user_can( 'edit_post', $object_id );
            },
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
            'auth_callback'     => function( $allowed, $meta_key, $object_id ) {
                return current_user_can( 'edit_post', $object_id );
            },
        ] );

        // Free tier (TC-D14): premium placements are refused before the post is saved.
        add_filter( 'rest_pre_insert_' . $post_type, [ self::class, 'gate_premium_placement' ], 10, 2 );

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
            'auth_callback'     => function( $allowed, $meta_key, $object_id ) {
                return current_user_can( 'edit_post', $object_id );
            },
        ] );
    }
}
