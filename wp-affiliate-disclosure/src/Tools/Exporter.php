<?php
declare(strict_types=1);
namespace WPADC\Tools;

defined( 'ABSPATH' ) || exit;

use WP_Error;
use WP_Post;
use WPADC\Disclosure\Markup;
use WPADC\Styling\SiteStyle;
use WPADC\Styling\StyleResolver;

/**
 * Builds the export document (format v1.1, TL-3; v1.0 was fix 05.1 / 05.2).
 */
final class Exporter {

    /** Settings option and its writable keys. */
    const SETTINGS_OPTION = 'wpadc_settings';

    /**
     * Rule meta key (without `_wpadc_`) => [ JSON path inside the rule object, kind ].
     *
     * One map for both directions: Exporter reads meta into these paths and
     * Importer writes these paths back to meta. Every key of
     * wpadcb_default_meta() must be here (ImportRoundTripTest checks it).
     * Kinds: text, placement, csv, post_refs, term_refs, int, bool_on, string, exclude.
     */
    const FIELD_MAP = [
        'disclosure_statement'    => [ 'text', 'text' ],
        'statement_position'      => [ 'placement', 'placement' ],
        'post_type'               => [ 'conditions.post_types', 'csv' ],
        'condition'               => [ 'conditions.match', 'string' ],
        'ids'                     => [ 'conditions.include_posts', 'post_refs' ],
        'taxonomies'              => [ 'conditions.include_terms', 'term_refs' ],
        'advanced_filter'         => [ 'conditions.exclude', 'exclude' ],
        'excludes_ids'            => [ 'conditions.exclude_posts', 'post_refs' ],
        'exclude_taxonomies'      => [ 'conditions.exclude_terms', 'term_refs' ],
        'priority'                => [ 'priority', 'int' ],
        'customize_appearance'    => [ 'styling.customize_appearance', 'bool_on' ],
        'style_preset'            => [ 'preset', 'string' ],
        'style_bg_color'          => [ 'styling.bg_color', 'string' ],
        'style_text_color'        => [ 'styling.text_color', 'string' ],
        'style_border_color'      => [ 'styling.border_color', 'string' ],
        'style_border_style'      => [ 'styling.border_style', 'string' ],
        'style_border_width'      => [ 'styling.border_width', 'int' ],
        'style_border_radius'     => [ 'styling.border_radius', 'int' ],
        'style_padding_y'         => [ 'styling.padding_y', 'int' ],
        'style_padding_x'         => [ 'styling.padding_x', 'int' ],
        'style_margin_y'          => [ 'styling.margin_y', 'int' ],
        'style_margin_x'          => [ 'styling.margin_x', 'int' ],
        'template_id'             => [ 'template_id', 'string' ],
        'template_variant'        => [ 'template_variant', 'string' ],
        'content_parent_selector' => [ 'content_parent_selector', 'string' ],
    ];

    /**
     * 2.0 rule meta (ENG-11, ENG-12) exported as their own fields (`label`,
     * `style.mode`) since 1.1, so they never travel in `extra_meta`.
     */
    const V2_KEYS = [ 'label', 'style_mode' ];

    /**
     * Writable settings defaults. Mirrors SettingsController::get_defaults();
     * spec 05.2 wants a public static SettingsController::defaults() as the one
     * source, which is outside this module.
     */
    public static function settings_defaults(): array {
        return [
            'default_position' => 'before-content',
            // Legacy, for 1.x compatibility: exported and imported, but not
            // read at render; the shortcodes always run (S12).
            'enable_shortcode' => true,
            'css_class_prefix' => 'wpadc',
        ];
    }

    /**
     * The export document, after the `wpadc_export_payload` filter.
     *
     * @param bool $apply_filter False for a backup (BackupStore): a backup is
     *                           the site's own state and must restore as is.
     */
    public function build_payload( bool $apply_filter = true ): array {
        $payload = [
            'format'         => Schema::FORMAT,
            'format_version' => Schema::FORMAT_VERSION,
            'plugin_version' => defined( 'WPADC_VERSION' ) ? (string) WPADC_VERSION : '',
            'exported_at'    => gmdate( 'c' ),
            'site_url'       => home_url(),
            'data'           => [
                'settings'        => $this->collect_settings(),
                'rules'           => $this->collect_rules(),
                'templates'       => [], // No custom template store in 1.5.
                'styling_presets' => [], // No custom preset store in 1.5.
            ],
        ];

        if ( ! $apply_filter ) {
            return $payload;
        }

        /**
         * Filters the export document before it is validated and sent.
         *
         * The result must still validate against Schema::document_schema(),
         * otherwise the export fails with `wpadc_export_invalid`.
         *
         * @param array $payload Export document (format v1.1).
         */
        $filtered = apply_filters( 'wpadc_export_payload', $payload );
        return is_array( $filtered ) ? $filtered : [];
    }

    /**
     * The three writable keys of `wpadc_settings`, merged with defaults, plus
     * (1.1) `site_style` and `accessible_markup`. Invalid stored values fall
     * back to the default so the file validates.
     */
    public function collect_settings(): array {
        $stored   = get_option( self::SETTINGS_OPTION, [] );
        $stored   = is_array( $stored ) ? $stored : [];
        $defaults = self::settings_defaults();
        $schema   = Schema::settings_schema()['properties'];
        $out      = [];
        foreach ( $defaults as $key => $default ) {
            $value = array_key_exists( $key, $stored ) ? $stored[ $key ] : $default;
            if ( 'enable_shortcode' === $key ) {
                $value = rest_sanitize_boolean( $value );
            }
            if ( true !== Schema::validate( $value, $schema[ $key ], $key ) ) {
                $value = $default;
            }
            $out[ $key ] = $value;
        }

        $site_style = SiteStyle::get();
        if ( true !== Schema::validate( $site_style, Schema::site_style_schema(), 'site_style' ) ) {
            $site_style = SiteStyle::defaults();
        }
        $out['site_style']        = $site_style;
        $out['accessible_markup'] = Markup::is_accessible();
        return $out;
    }

    /**
     * Rules in every RULE_STATUSES status in ENG-4 order: priority ASC then
     * ID, rules without a priority meta after the ranked ones by ID. A rule
     * without a priority is exported with the next priority after the
     * highest one, so the file keeps the order when it is imported.
     */
    public function collect_rules(): array {
        $posts = get_posts( [
            'post_type'        => 'wpadc',
            'post_status'      => Importer::RULE_STATUSES,
            'posts_per_page'   => -1,
            'orderby'          => 'ID',
            'order'            => 'ASC',
            'suppress_filters' => true,
            'no_found_rows'    => true,
        ] );

        $metas = [];
        $ids   = [];
        foreach ( $posts as $post ) {
            $metas[ $post->ID ] = $this->read_meta( (int) $post->ID );
            foreach ( [ 'ids', 'excludes_ids' ] as $key ) {
                $ids = array_merge( $ids, self::csv_ids( (string) ( $metas[ $post->ID ][ $key ] ?? '' ) ) );
            }
        }
        if ( $ids ) {
            _prime_post_caches( array_values( array_unique( $ids ) ), false, false );
        }

        $ranked   = [];
        $unranked = [];
        foreach ( $posts as $post ) {
            $rule = $this->build_rule( $post, $metas[ $post->ID ] );
            if ( array_key_exists( 'priority', $metas[ $post->ID ] ) ) {
                $ranked[] = $rule;
            } else {
                $unranked[] = $rule;
            }
        }

        usort( $ranked, static function ( $a, $b ) {
            return [ $a['priority'], $a['id'] ] <=> [ $b['priority'], $b['id'] ];
        } );

        $next = 0;
        foreach ( $ranked as $rule ) {
            $next = max( $next, (int) $rule['priority'] );
        }
        foreach ( $unranked as $i => $rule ) {
            $unranked[ $i ]['priority'] = $next + $i + 1;
        }

        return array_merge( $ranked, $unranked );
    }

    /**
     * One rule post as an export rule object (also used by Importer to
     * compare a stored rule with an incoming one).
     */
    public function export_rule( WP_Post $post ): array {
        return $this->build_rule( $post, $this->read_meta( (int) $post->ID ) );
    }

    /**
     * Every `_wpadc_*` meta value of a rule, keyed without the prefix.
     * Missing keys are absent. Non-scalar values are kept as-is.
     */
    private function read_meta( int $id ): array {
        $all = get_post_meta( $id );
        $out = [];
        foreach ( (array) $all as $key => $values ) {
            $key = (string) $key;
            if ( 0 !== strpos( $key, '_wpadc_' ) ) {
                continue;
            }
            $out[ substr( $key, 7 ) ] = get_post_meta( $id, $key, true );
        }
        return $out;
    }

    /**
     * Turn one rule post and its meta into a rule object.
     */
    private function build_rule( WP_Post $post, array $meta ): array {
        $defaults = function_exists( 'wpadcb_default_meta' ) ? (array) wpadcb_default_meta() : [];

        // Clamp and normalize the styling/template values the same way the builder does.
        $clean = $meta;
        if ( function_exists( 'wpadcb_sanitize_meta_values' ) ) {
            $clean = (array) wpadcb_sanitize_meta_values( $meta );
        }

        $name = (string) $post->post_title;
        if ( '' === trim( $name ) ) {
            /* translators: %d: rule ID */
            $name = sprintf( __( 'Untitled rule #%d', 'wp-affiliate-disclosure' ), $post->ID );
        }
        if ( function_exists( 'mb_substr' ) ) {
            $name = mb_substr( $name, 0, 200 );
        }

        $rule = [
            'id'          => (int) $post->ID,
            'name'        => $name,
            'post_status' => (string) $post->post_status,
            'enabled'     => 'publish' === $post->post_status,
        ];

        foreach ( self::FIELD_MAP as $key => $spec ) {
            list( $path, $kind ) = $spec;
            $has   = array_key_exists( $key, $meta );
            $raw   = $has ? $clean[ $key ] : ( $defaults[ $key ] ?? '' );
            $value = $this->export_value( $kind, $raw, $key, $defaults );
            self::set_path( $rule, $path, $value );
        }

        // 1.1: the 2.0 rule meta as their own fields.
        $label         = $meta['label'] ?? '';
        $rule['label'] = is_string( $label ) ? StyleResolver::sanitize_label( $label ) : '';
        $rule['style'] = [ 'mode' => StyleResolver::MODE_SITE === ( $meta['style_mode'] ?? '' ) ? StyleResolver::MODE_SITE : StyleResolver::MODE_OWN ];

        // Every other `_wpadc_*` key travels in extra_meta so nothing is dropped silently.
        $extra = [];
        foreach ( $meta as $key => $value ) {
            $key = (string) $key;
            if ( isset( self::FIELD_MAP[ $key ] ) || in_array( $key, self::V2_KEYS, true ) || ! Schema::is_extra_meta_key( $key ) ) {
                continue;
            }
            if ( ! is_scalar( $value ) ) {
                continue; // Arrays/objects are not portable; skipped.
            }
            $value = (string) $value;
            if ( strlen( $value ) > 10000 ) {
                continue;
            }
            $extra[ $key ] = $value;
        }
        ksort( $extra );
        $rule['extra_meta'] = array_slice( $extra, 0, Schema::MAX_EXTRA_META, true ); // The import cap (S7).

        return $rule;
    }

    /**
     * Convert one stored meta value to its JSON form.
     *
     * @param string $kind
     * @param mixed  $raw
     * @param string $key
     * @param array  $defaults
     * @return mixed
     */
    private function export_value( string $kind, $raw, string $key, array $defaults ) {
        switch ( $kind ) {
            case 'text':
                return is_scalar( $raw ) ? (string) $raw : '';
            case 'placement':
                $list = self::placements_from_csv( is_scalar( $raw ) ? (string) $raw : '' );
                if ( ! $list ) {
                    $list = self::placements_from_csv( (string) ( $defaults[ $key ] ?? 'before-content' ) );
                }
                return $list ?: [ 'before-content' ];
            case 'csv':
                $list = array_values( array_filter(
                    self::csv( is_scalar( $raw ) ? (string) $raw : '' ),
                    static function ( $type ) {
                        return 1 === preg_match( '/' . Schema::POST_TYPE_PATTERN . '/D', $type );
                    }
                ) );
                return $list ?: [ 'post' ];
            case 'post_refs':
                return array_map( [ $this, 'post_ref' ], self::csv_ids( is_scalar( $raw ) ? (string) $raw : '' ) );
            case 'term_refs':
                return $this->term_refs( self::csv( is_scalar( $raw ) ? (string) $raw : '' ) );
            case 'int':
                $int = is_numeric( $raw ) ? (int) $raw : 0;
                return 'priority' === $key ? max( 1, $int ) : $int;
            case 'bool_on':
                return 'on' === $raw;
            case 'exclude':
                $value = is_scalar( $raw ) ? (string) $raw : '';
                return in_array( $value, Schema::EXCLUDE_VALUES, true ) ? $value : 'none';
            case 'string':
            default:
                $value = is_scalar( $raw ) ? (string) $raw : '';
                if ( 'condition' === $key && ! in_array( $value, Schema::MATCH_VALUES, true ) ) {
                    return 'none';
                }
                if ( 'content_parent_selector' === $key && function_exists( 'mb_substr' ) ) {
                    return mb_substr( $value, 0, 200 );
                }
                return $value;
        }
    }

    /**
     * PostRef for one post ID (slug/post_type null when the post is gone).
     */
    private function post_ref( int $id ): array {
        $post = get_post( $id );
        return [
            'id'        => $id,
            'slug'      => $post ? (string) $post->post_name : null,
            'post_type' => $post ? (string) $post->post_type : null,
        ];
    }

    /**
     * TermRefs for a list of term slugs, with the taxonomies each slug exists in.
     *
     * @param string[] $slugs
     */
    private function term_refs( array $slugs ): array {
        $slugs = array_values( array_unique( array_filter( $slugs, static function ( $slug ) {
            return strlen( $slug ) <= 200;
        } ) ) );
        if ( ! $slugs ) {
            return [];
        }
        $found = [];
        $terms = get_terms( [
            'taxonomy'   => array_values( get_taxonomies() ),
            'slug'       => $slugs,
            'hide_empty' => false,
        ] );
        if ( is_array( $terms ) ) {
            foreach ( $terms as $term ) {
                $found[ $term->slug ][] = (string) $term->taxonomy;
            }
        }
        $refs = [];
        foreach ( $slugs as $slug ) {
            $taxonomies = array_values( array_unique( $found[ $slug ] ?? [] ) );
            sort( $taxonomies );
            $refs[] = [ 'slug' => $slug, 'taxonomies' => $taxonomies ];
        }
        return $refs;
    }

    /**
     * The JSON file body, or WP_Error when the (filtered) payload breaks the schema.
     *
     * @return string|WP_Error
     */
    public function export_json() {
        $payload = $this->export_document();
        return is_wp_error( $payload ) ? $payload : self::encode( $payload );
    }

    /**
     * Pretty-printed JSON; empty `extra_meta` maps are written as `{}`.
     */
    public static function encode( array $payload ): string {
        return (string) wp_json_encode( self::with_objects( $payload ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
    }

    /**
     * The payload with every empty `extra_meta` map as an object, so any JSON
     * encoder (the REST server too) writes `{}`.
     */
    public static function with_objects( array $payload ): array {
        if ( isset( $payload['data']['rules'] ) && is_array( $payload['data']['rules'] ) ) {
            foreach ( $payload['data']['rules'] as $i => $rule ) {
                if ( is_array( $rule ) && isset( $rule['extra_meta'] ) && [] === $rule['extra_meta'] ) {
                    $payload['data']['rules'][ $i ]['extra_meta'] = new \stdClass();
                }
            }
        }
        return $payload;
    }

    /**
     * The validated export document, or WP_Error when the (filtered) payload
     * breaks the schema.
     *
     * @return array|WP_Error
     */
    public function export_document() {
        $payload = $this->build_payload();
        $valid   = Schema::validate( $payload, Schema::document_schema(), 'export' );
        if ( true !== $valid ) {
            return new WP_Error(
                'wpadc_export_invalid',
                sprintf(
                    /* translators: %s: validation error */
                    __( 'The export could not be created: %s', 'wp-affiliate-disclosure' ),
                    $valid->get_error_message()
                ),
                [ 'status' => 500 ]
            );
        }
        return $payload;
    }

    /**
     * Download filename: wpadc-config-{host}-{date}.json (host from home_url()).
     */
    public static function filename( string $prefix = 'wpadc-config' ): string {
        $host = sanitize_title( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
        return $prefix . '-' . $host . '-' . gmdate( 'Y-m-d' ) . '.json';
    }

    /* ---- shared helpers (also used by Importer) ---- */

    /**
     * Split a CSV meta value: explode + trim + drop empties.
     *
     * @return string[]
     */
    public static function csv( string $raw ): array {
        return array_values( array_filter( array_map( 'trim', explode( ',', $raw ) ), static function ( $part ) {
            return '' !== $part;
        } ) );
    }

    /**
     * Positive integer post IDs from a CSV; non-numeric tokens are dropped
     * (the v1.4 matcher compares IDs, so they never matched).
     *
     * @return int[]
     */
    public static function csv_ids( string $raw ): array {
        $ids = [];
        foreach ( self::csv( $raw ) as $part ) {
            if ( ctype_digit( $part ) && (int) $part > 0 ) {
                $ids[] = (int) $part;
            }
        }
        return array_values( array_unique( $ids ) );
    }

    /**
     * Placement list from the stored CSV, order kept, aliases mapped,
     * unknown values dropped.
     *
     * @return string[]
     */
    public static function placements_from_csv( string $raw ): array {
        $out = [];
        foreach ( self::csv( $raw ) as $part ) {
            $part = Schema::PLACEMENT_ALIASES[ $part ] ?? $part;
            if ( in_array( $part, Schema::PLACEMENTS, true ) && ! in_array( $part, $out, true ) ) {
                $out[] = $part;
            }
        }
        return $out;
    }

    /**
     * Read a dotted path from an array.
     *
     * @return mixed|null
     */
    public static function get_path( array $data, string $path ) {
        foreach ( explode( '.', $path ) as $part ) {
            if ( ! is_array( $data ) || ! array_key_exists( $part, $data ) ) {
                return null;
            }
            $data = $data[ $part ];
        }
        return $data;
    }

    /**
     * Write a dotted path into an array.
     *
     * @param array  $data
     * @param string $path
     * @param mixed  $value
     */
    public static function set_path( array &$data, string $path, $value ): void {
        $ref   = &$data;
        $parts = explode( '.', $path );
        $last  = array_pop( $parts );
        foreach ( $parts as $part ) {
            if ( ! isset( $ref[ $part ] ) || ! is_array( $ref[ $part ] ) ) {
                $ref[ $part ] = [];
            }
            $ref = &$ref[ $part ];
        }
        $ref[ $last ] = $value;
    }
}
