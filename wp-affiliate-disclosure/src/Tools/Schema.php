<?php
declare(strict_types=1);
namespace WPADC\Tools;

/**
 * Export format v1.0 (fix 05.1): the JSON schema both Exporter and Importer use.
 *
 * Schemas use the subset of JSON Schema that rest_validate_value_from_schema()
 * understands (type, properties, additionalProperties, patternProperties,
 * required, enum, pattern, min/max*, uniqueItems).
 */
final class Schema {

    /** Value of the top-level `format` field. */
    const FORMAT = 'wpadc-config';

    /** Payload format version this code writes. Same-major files are accepted. */
    const FORMAT_VERSION = '1.0';

    /** Most rules one document may hold (`wpadc_import_max_rules` filters the import cap). */
    const MAX_RULES = 500;

    /**
     * Placement values the builder writes (form.php, start-wizard step 4,
     * RulesController). Owned by WPADC\Disclosure\Rule::PLACEMENTS (fix 04.2, 05.3).
     */
    const PLACEMENTS = \WPADC\Disclosure\Rule::PLACEMENTS;

    /** Placement spellings accepted from stored meta and mapped to the canonical form. */
    const PLACEMENT_ALIASES = \WPADC\Disclosure\Rule::PLACEMENT_ALIASES;

    const RULE_STATUSES    = \WPADC\Disclosure\Rule::STATUSES;
    const PRESETS          = [ ...\WPADC\Styling\Presets::SLUGS, \WPADC\Styling\Presets::CUSTOM, '' ];
    const TEMPLATE_IDS     = [ ...\WPADC\Templates\TemplateLibrary::IDS, '' ];
    const TEMPLATE_VARS    = [ 'short', 'long', '' ];
    const MATCH_VALUES     = [ 'none', 'ids', 'taxonomy' ];
    const EXCLUDE_VALUES   = [ 'none', 'exclude_ids', 'exclude_taxonomy' ];
    const BORDER_STYLES    = [ 'solid', 'dashed', 'dotted', 'none', '' ];
    const DEFAULT_POSITION = [ 'before-content', 'after-content', 'both' ];

    const POST_TYPE_PATTERN   = '^[a-z0-9_-]{1,20}$';
    const EXTRA_META_PATTERN  = '^[a-z0-9_]{1,64}$';
    const CSS_PREFIX_PATTERN  = '^[a-z][a-z0-9-]*$';
    // No hash directly before a bracket here: pack.sh --verify reads that as a PHP 8 attribute.
    const COLOR_PATTERN       = '^(#([0-9a-fA-F]{3}){1,2}|transparent)?$';
    const HEX_PATTERN         = '^(#([0-9a-fA-F]{3}){1,2})?$';

    /**
     * Validate a value against a JSON schema (WP REST-compatible).
     *
     * @param mixed  $value
     * @param array  $schema
     * @param string $param
     * @return true|\WP_Error
     */
    public static function validate( $value, array $schema, string $param = 'value' ) {
        return rest_validate_value_from_schema( $value, $schema, $param );
    }

    /**
     * Whole document. `data.rules` items use rule_schema().
     */
    public static function document_schema(): array {
        return [
            'type'                 => 'object',
            'required'             => [ 'format', 'format_version', 'plugin_version', 'exported_at', 'site_url', 'data' ],
            'additionalProperties' => false,
            'properties'           => [
                'format'         => [ 'type' => 'string', 'enum' => [ self::FORMAT ] ],
                'format_version' => [ 'type' => 'string', 'pattern' => '^\d+\.\d+$' ],
                'plugin_version' => [ 'type' => 'string', 'maxLength' => 50 ],
                'exported_at'    => [ 'type' => 'string', 'maxLength' => 50 ],
                'site_url'       => [ 'type' => 'string', 'maxLength' => 2000 ],
                'data'           => [
                    'type'                 => 'object',
                    'required'             => [ 'settings', 'rules', 'templates', 'styling_presets' ],
                    'additionalProperties' => false,
                    'properties'           => [
                        'settings'        => self::settings_schema(),
                        'rules'           => [
                            'type'     => 'array',
                            'maxItems' => self::MAX_RULES,
                            'items'    => self::rule_schema(),
                        ],
                        'templates'       => [ 'type' => 'array', 'maxItems' => 0 ],
                        'styling_presets' => [ 'type' => 'array', 'maxItems' => 0 ],
                    ],
                ],
            ],
        ];
    }

    /**
     * `data.settings` (the writable keys of the `wpadc_settings` option).
     */
    public static function settings_schema(): array {
        return [
            'type'                 => 'object',
            'additionalProperties' => false,
            'properties'           => [
                'default_position' => [ 'type' => 'string', 'enum' => self::DEFAULT_POSITION ],
                'enable_shortcode' => [ 'type' => 'boolean' ],
                'css_class_prefix' => [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 30, 'pattern' => self::CSS_PREFIX_PATTERN ],
            ],
        ];
    }

    /**
     * One rule object.
     */
    public static function rule_schema(): array {
        return [
            'type'                 => 'object',
            'required'             => [ 'name', 'post_status', 'priority', 'text', 'placement', 'conditions' ],
            'additionalProperties' => false,
            'properties'           => [
                'id'                      => [ 'type' => 'integer', 'minimum' => 1 ],
                'name'                    => [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 200 ],
                'post_status'             => [ 'type' => 'string', 'enum' => self::RULE_STATUSES ],
                'enabled'                 => [ 'type' => 'boolean' ],
                'priority'                => [ 'type' => 'integer', 'minimum' => 1 ],
                'text'                    => [ 'type' => 'string', 'maxLength' => 20000 ],
                'placement'               => [
                    'type'        => 'array',
                    'minItems'    => 1,
                    'uniqueItems' => true,
                    'items'       => [ 'type' => 'string', 'enum' => self::PLACEMENTS ],
                ],
                'content_parent_selector' => [ 'type' => 'string', 'maxLength' => 200 ],
                'conditions'              => self::conditions_schema(),
                'preset'                  => [ 'type' => 'string', 'enum' => self::PRESETS ],
                'template_id'             => [ 'type' => 'string', 'enum' => self::TEMPLATE_IDS ],
                'template_variant'        => [ 'type' => 'string', 'enum' => self::TEMPLATE_VARS ],
                'styling'                 => self::styling_schema(),
                'extra_meta'              => [
                    'type'                 => 'object',
                    'additionalProperties' => false,
                    'patternProperties'    => [
                        self::EXTRA_META_PATTERN => [ 'type' => 'string', 'maxLength' => 10000 ],
                    ],
                ],
            ],
        ];
    }

    public static function conditions_schema(): array {
        return [
            'type'                 => 'object',
            'required'             => [ 'post_types', 'match' ],
            'additionalProperties' => false,
            'properties'           => [
                'post_types'    => [
                    'type'     => 'array',
                    'minItems' => 1,
                    'items'    => [ 'type' => 'string', 'pattern' => self::POST_TYPE_PATTERN ],
                ],
                'match'         => [ 'type' => 'string', 'enum' => self::MATCH_VALUES ],
                'include_posts' => [ 'type' => 'array', 'items' => self::post_ref_schema() ],
                'include_terms' => [ 'type' => 'array', 'items' => self::term_ref_schema() ],
                'exclude'       => [ 'type' => 'string', 'enum' => self::EXCLUDE_VALUES ],
                'exclude_posts' => [ 'type' => 'array', 'items' => self::post_ref_schema() ],
                'exclude_terms' => [ 'type' => 'array', 'items' => self::term_ref_schema() ],
            ],
        ];
    }

    /**
     * PostRef: a post ID plus the slug and post type it had on the source site.
     */
    public static function post_ref_schema(): array {
        return [
            'type'                 => 'object',
            'required'             => [ 'id' ],
            'additionalProperties' => false,
            'properties'           => [
                'id'        => [ 'type' => 'integer', 'minimum' => 1 ],
                'slug'      => [ 'type' => [ 'string', 'null' ], 'maxLength' => 200 ],
                'post_type' => [ 'type' => [ 'string', 'null' ], 'maxLength' => 20 ],
            ],
        ];
    }

    /**
     * TermRef: a term slug (`taxonomies` is informational).
     */
    public static function term_ref_schema(): array {
        return [
            'type'                 => 'object',
            'required'             => [ 'slug' ],
            'additionalProperties' => false,
            'properties'           => [
                'slug'       => [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 200 ],
                'taxonomies' => [ 'type' => 'array', 'items' => [ 'type' => 'string', 'maxLength' => 32 ] ],
            ],
        ];
    }

    /**
     * Styling object; caps match wpadcb_sanitize_meta_values().
     */
    public static function styling_schema(): array {
        $spacing = [ 'type' => 'integer', 'minimum' => 0, 'maximum' => 60 ];
        return [
            'type'                 => 'object',
            'additionalProperties' => false,
            'properties'           => [
                'customize_appearance' => [ 'type' => 'boolean' ],
                'bg_color'             => [ 'type' => 'string', 'pattern' => self::COLOR_PATTERN ],
                'text_color'           => [ 'type' => 'string', 'pattern' => self::HEX_PATTERN ],
                'border_color'         => [ 'type' => 'string', 'pattern' => self::HEX_PATTERN ],
                'border_style'         => [ 'type' => 'string', 'enum' => self::BORDER_STYLES ],
                'border_width'         => [ 'type' => 'integer', 'minimum' => 0, 'maximum' => 10 ],
                'border_radius'        => [ 'type' => 'integer', 'minimum' => 0, 'maximum' => 50 ],
                'padding_y'            => $spacing,
                'padding_x'            => $spacing,
                'margin_y'             => $spacing,
                'margin_x'             => $spacing,
            ],
        ];
    }

    /**
     * Drop every object key the schema does not declare (used for same-major,
     * newer-minor files). Returns the stripped value; $stripped counts removals.
     *
     * @param mixed $value
     * @param array $schema
     * @param int   $stripped
     * @return mixed
     */
    public static function strip_unknown( $value, array $schema, int &$stripped = 0 ) {
        $type = $schema['type'] ?? null;
        if ( 'object' === $type && is_array( $value ) ) {
            $props    = $schema['properties'] ?? [];
            $patterns = array_keys( $schema['patternProperties'] ?? [] );
            foreach ( $value as $key => $item ) {
                $key = (string) $key;
                if ( isset( $props[ $key ] ) ) {
                    $value[ $key ] = self::strip_unknown( $item, $props[ $key ], $stripped );
                    continue;
                }
                $matched = false;
                foreach ( $patterns as $pattern ) {
                    if ( preg_match( '/' . str_replace( '/', '\/', (string) $pattern ) . '/', $key ) ) {
                        $matched = true;
                        break;
                    }
                }
                if ( ! $matched && false === ( $schema['additionalProperties'] ?? true ) ) {
                    unset( $value[ $key ] );
                    $stripped++;
                }
            }
            return $value;
        }
        if ( 'array' === $type && is_array( $value ) && isset( $schema['items'] ) && is_array( $schema['items'] ) ) {
            foreach ( $value as $i => $item ) {
                $value[ $i ] = self::strip_unknown( $item, $schema['items'], $stripped );
            }
        }
        return $value;
    }
}
