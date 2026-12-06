<?php
declare(strict_types=1);
namespace WPADC\Tools;

defined( 'ABSPATH' ) || exit;

use WP_Error;
use WPADC\API\RulesController;
use WPADC\Compat\Tier;
use WPADC\Compat\Upgrade;
use WPADC\Disclosure\CountCache;
use WPADC\Disclosure\Markup;
use WPADC\Disclosure\RuleSummary;
use WPADC\Disclosure\RuleValidator;
use WPADC\Styling\SiteStyle;
use WPADC\Styling\StyleResolver;

/**
 * Validates an export document into a server-side ImportPlan, commits it and
 * restores the backup (fix 05.3 / 05.4 / 05.5 / 05.7; 2.0 TL-9, TL-13,
 * TL-14, TL-18, TL-20).
 *
 * Replace matches incoming rules to current rules by normalised name and
 * updates a matched rule in place, so it keeps its ID (TL-9).
 */
final class Importer {

    /** Rule statuses that export, backup, the Replace match set and the merge name set all use (D11). */
    const RULE_STATUSES = Schema::RULE_STATUSES;

    /** Commit lock row in wp_options (atomic INSERT IGNORE, like WP_Upgrader::create_lock()). */
    const LOCK_OPTION = 'wpadc_import.lock';

    /** A lock older than this many seconds is stale and replaced. */
    const LOCK_TTL = 300;

    /**
     * The lock row value this instance wrote ("<time>:<random>"), or null
     * while it holds no lock; release_lock() deletes only that row (S10).
     *
     * @var string|null
     */
    private $lock_value = null;

    /** Meta keys of each review field (TL-8), in display order. Status and Label are not meta of FIELD_MAP. */
    const FIELD_GROUPS = [
        'status'         => [],
        'statement'      => [ 'disclosure_statement' ],
        'placement'      => [ 'statement_position' ],
        'post_types'     => [ 'post_type' ],
        'condition'      => [ 'condition' ],
        'specific_posts' => [ 'ids' ],
        'terms'          => [ 'taxonomies' ],
        'exceptions'     => [ 'advanced_filter', 'excludes_ids', 'exclude_taxonomies' ],
        'style'          => [ 'customize_appearance', 'style_preset', 'style_bg_color', 'style_text_color', 'style_border_color', 'style_border_style', 'style_border_width', 'style_border_radius', 'style_padding_y', 'style_padding_x', 'style_margin_y', 'style_margin_x' ],
        'order'          => [ 'priority' ],
        'label'          => [],
        'other'          => [ 'template_id', 'template_variant', 'content_parent_selector' ],
    ];

    /**
     * Decode, version-check, filter and validate an export file, then build
     * the plan for $mode.
     *
     * @throws ImportException With a WP_Error code and HTTP status.
     */
    public function validate( string $json, string $mode = 'merge', string $file_name = '' ): ImportPlan {
        return $this->validate_document( self::decode( $json ), $mode, $file_name );
    }

    /**
     * Decode a file body.
     *
     * @throws ImportException wpadc_import_invalid_json.
     */
    public static function decode( string $json ): array {
        $data = json_decode( $json, true );
        if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $data ) ) {
            throw new ImportException( __( 'This file isn\'t a WP Affiliate Disclosure export (it isn\'t valid JSON). Your rules weren\'t changed.', 'wp-affiliate-disclosure' ), 'wpadc_import_invalid_json', 400 );
        }
        return $data;
    }

    /**
     * Validate a decoded document and build the plan for $mode.
     *
     * @throws ImportException With a WP_Error code and HTTP status.
     */
    public function validate_document( array $data, string $mode = 'merge', string $file_name = '' ): ImportPlan {
        return $this->plan_from_parsed( $this->parse( $data, true ), $mode, $file_name );
    }

    /**
     * Build, filter, tier-limit and resolve the plan for $mode from a parsed
     * file (parse()). The Tools route stores the parsed file with the plan,
     * so a re-run in the other mode starts here.
     *
     * @param array  $parsed    parse() result.
     * @param string $mode      merge|replace.
     * @param string $file_name File name for the review header.
     * @throws ImportException With a WP_Error code and HTTP status.
     */
    public function plan_from_parsed( array $parsed, string $mode = 'merge', string $file_name = '' ): ImportPlan {
        $plan = $this->build_plan( $parsed, $mode );

        /**
         * Filters the import plan before it is stored for commit.
         *
         * @param ImportPlan $plan Plan built from the validated file.
         * @param string     $mode merge|replace.
         */
        $filtered = apply_filters( 'wpadc_import_plan', $plan, $mode );
        if ( ! $filtered instanceof ImportPlan ) {
            throw new ImportException( __( 'The import plan was changed into an invalid value.', 'wp-affiliate-disclosure' ), 'wpadc_import_plan_invalid', 500 );
        }
        $filtered->mode      = $mode;
        $filtered->file_name = $file_name;

        // Free tier: applied after the filter, so a filter cannot lift the limits.
        if ( ! Tier::is_premium() ) {
            $this->apply_free_tier( $filtered );
            if ( 'replace' === $filtered->mode && ! $filtered->rules_to_add ) {
                throw new ImportException( __( 'The file has no rule this site can import. A Replace import would delete every rule, so it was refused.', 'wp-affiliate-disclosure' ), 'wpadc_import_empty_replace', 422 );
            }
        }

        $this->resolve( $filtered );
        return $filtered;
    }

    /**
     * Free-tier limits on a plan (TC-D13, TL-14), stored in the plan so
     * commit enforces them. Every cap and strip is also a review row
     * (`skipped` and `changed_by_plan`).
     *
     * - At most Tier::FREE_RULE_LIMIT rules after the import. Merge counts the
     *   site's existing rules (every status in RULE_STATUSES); Replace starts
     *   from zero.
     * - Rules are taken by priority (lower first, then file order).
     * - Premium-only options on a kept rule are removed: after-paragraph,
     *   shortcode and widget placements, every post type but the first, and
     *   the exclusion filter with its posts and terms. One warning per option.
     * - A rule left with no placement is skipped, and the next rule by
     *   priority may take the free slot.
     * - Every skipped rule is listed in rules_to_skip and gets a warning.
     *
     * Running it again on its own result changes nothing (commit re-applies it).
     *
     * @param ImportPlan $plan Plan to change in place.
     */
    private function apply_free_tier( ImportPlan $plan ): void {
        $slots = Tier::FREE_RULE_LIMIT;
        if ( 'merge' === $plan->mode ) {
            $slots -= count( $this->existing_rules() );
        }

        $order = [];
        foreach ( array_values( $plan->rules_to_add ) as $i => $rule ) {
            $order[] = [ (int) ( $rule['meta']['priority'] ?? 1 ), $i, (array) $rule ];
        }
        usort( $order, static function ( $a, $b ) {
            return $a[0] === $b[0] ? $a[1] <=> $b[1] : $a[0] <=> $b[0];
        } );

        $kept = [];
        foreach ( $order as $entry ) {
            $rule = $entry[2];
            $name = (string) ( $rule['name'] ?? '' );
            if ( $slots <= 0 ) {
                $plan->tier_capped = true;
                $this->skip_for_tier(
                    $plan,
                    $rule,
                    $entry[1],
                    sprintf(
                        /* translators: %d: number of rules the free plan allows */
                        _n( 'the free plan is limited to %d disclosure rule.', 'the free plan is limited to %d disclosure rules.', Tier::FREE_RULE_LIMIT, 'wp-affiliate-disclosure' ),
                        Tier::FREE_RULE_LIMIT
                    )
                );
                continue;
            }

            $meta  = (array) ( $rule['meta'] ?? [] );
            $strip = [];

            if ( isset( $meta['statement_position'] ) ) {
                $positions = array_values( array_filter( array_map( 'trim', explode( ',', (string) $meta['statement_position'] ) ), 'strlen' ) );
                $premium   = array_values( array_filter( $positions, [ Tier::class, 'is_premium_placement' ] ) );
                if ( $premium ) {
                    $free = array_values( array_diff( $positions, $premium ) );
                    if ( ! $free ) {
                        $this->skip_for_tier(
                            $plan,
                            $rule,
                            $entry[1],
                            sprintf(
                                /* translators: %s: placement slugs, e.g. "after_p1, shortcode" */
                                __( 'its placements (%s) require the premium version.', 'wp-affiliate-disclosure' ),
                                implode( ', ', $premium )
                            )
                        );
                        continue;
                    }
                    $meta['statement_position'] = implode( ',', $free );
                    $plan->warnings[]           = sprintf(
                        /* translators: 1: rule name, 2: placement slugs */
                        __( 'Rule "%1$s": the %2$s placement requires the premium version and was removed.', 'wp-affiliate-disclosure' ),
                        $name,
                        implode( ', ', $premium )
                    );
                    foreach ( $premium as $placement ) {
                        $strip[] = sprintf(
                            /* translators: %s: placement name, e.g. "After paragraph 2" (TL-8 "Changed by plan" row). */
                            __( '%s removed (Premium)', 'wp-affiliate-disclosure' ),
                            RuleValidator::placement_label( $placement )
                        );
                    }
                }
            }

            if ( isset( $meta['post_type'] ) ) {
                $types = array_values( array_filter( array_map( 'trim', explode( ',', (string) $meta['post_type'] ) ), 'strlen' ) );
                if ( count( $types ) > 1 ) {
                    $meta['post_type'] = $types[0];
                    $plan->warnings[]  = sprintf(
                        /* translators: 1: rule name, 2: the post type kept */
                        __( 'Rule "%1$s": targeting more than one post type requires the premium version; only "%2$s" was kept.', 'wp-affiliate-disclosure' ),
                        $name,
                        $types[0]
                    );
                    foreach ( array_slice( $types, 1 ) as $type ) {
                        $strip[] = sprintf(
                            /* translators: %s: post type name, e.g. "Page" (TL-8 "Changed by plan" row). */
                            __( 'Post type %s removed (Premium)', 'wp-affiliate-disclosure' ),
                            self::post_type_label( $type )
                        );
                    }
                }
            }

            $filter = (string) ( $meta['advanced_filter'] ?? 'none' );
            if ( '' !== $filter && 'none' !== $filter ) {
                $meta['advanced_filter']    = 'none';
                $meta['excludes_ids']       = '';
                $meta['exclude_taxonomies'] = '';
                $plan->warnings[]           = sprintf(
                    /* translators: %s: rule name */
                    __( 'Rule "%s": the exclusion filter requires the premium version and was removed.', 'wp-affiliate-disclosure' ),
                    $name
                );
                $strip[] = __( 'Exceptions removed (Premium)', 'wp-affiliate-disclosure' );
            }

            if ( $strip ) {
                $plan->tier_changes[] = [ 'name' => $name, 'changes' => $strip ];
            }

            $rule['meta']      = $meta;
            $kept[ $entry[1] ] = $rule;
            $slots--;
        }

        ksort( $kept );
        $plan->rules_to_add = array_values( $kept );
    }

    /**
     * Record a rule the free tier cannot import.
     *
     * @param ImportPlan $plan     Plan.
     * @param array      $rule     Prepared rule.
     * @param int        $position 0-based position in rules_to_add (used when the rule has no file index).
     * @param string     $reason   Why it was skipped.
     */
    private function skip_for_tier( ImportPlan $plan, array $rule, int $position, string $reason ): void {
        $name                  = (string) ( $rule['name'] ?? '' );
        $plan->rules_to_skip[] = [
            'index'  => (int) ( $rule['index'] ?? $position + 1 ),
            'name'   => $name,
            'reason' => $reason,
        ];
        $plan->warnings[] = sprintf(
            /* translators: 1: rule name, 2: reason */
            __( 'Rule "%1$s" skipped: %2$s', 'wp-affiliate-disclosure' ),
            $name,
            $reason
        );
    }

    /**
     * Steps 2–6 of 05.3 on a decoded document.
     *
     * @param array $data          Decoded document.
     * @param bool  $apply_filters Run `wpadc_import_payload` (false for restoring a backup).
     * @return array { rules: array[], indexes: int[] (1-based file position of each rule), skipped: array[], settings: array, warnings: string[], site_url: string }
     * @throws ImportException
     */
    public function parse( array $data, bool $apply_filters = true ): array {
        $warnings = [];

        if ( ! isset( $data['format'] ) || Schema::FORMAT !== $data['format'] ) {
            throw new ImportException( __( 'This file isn\'t a WP Affiliate Disclosure export. Your rules weren\'t changed.', 'wp-affiliate-disclosure' ), 'wpadc_import_wrong_format', 400 );
        }

        $version = $data['format_version'] ?? null;
        if ( ! is_string( $version ) || ! preg_match( '/^(\d+)\.(\d+)$/', $version, $m ) ) {
            throw new ImportException( __( 'This file isn\'t a WP Affiliate Disclosure export. Your rules weren\'t changed.', 'wp-affiliate-disclosure' ), 'wpadc_import_wrong_format', 400 );
        }
        list( $cur_major, $cur_minor ) = array_map( 'intval', explode( '.', Schema::FORMAT_VERSION ) );
        $major = (int) $m[1];
        $minor = (int) $m[2];
        if ( $major > $cur_major ) {
            throw new ImportException( __( 'This export was created by a newer plugin version. Update WP Affiliate Disclosure and try again.', 'wp-affiliate-disclosure' ), 'wpadc_import_newer_version', 400 );
        }
        if ( $major === $cur_major && $minor > $cur_minor ) {
            $stripped = 0;
            $data     = Schema::strip_unknown( $data, Schema::document_schema(), $stripped );
            $warnings[] = __( 'This export was created by a newer version; unknown fields were ignored.', 'wp-affiliate-disclosure' );
        }

        if ( $apply_filters ) {
            /**
             * Filters the decoded import document after the version check and
             * before schema validation.
             *
             * @param array $data Decoded export document.
             */
            $data = apply_filters( 'wpadc_import_payload', $data );
            if ( ! is_array( $data ) ) {
                throw new ImportException( __( 'The import file is not valid.', 'wp-affiliate-disclosure' ), 'wpadc_import_invalid_payload', 400 );
            }
        }

        if ( ! array_key_exists( 'data', $data ) && array_key_exists( 'rules', $data ) ) {
            throw new ImportException(
                __( 'This file uses an old pre-release export layout. Export it again with this version of WP Affiliate Disclosure.', 'wp-affiliate-disclosure' ),
                'wpadc_import_invalid_payload',
                400,
                [ 'details' => 'data.rules' ]
            );
        }

        $rules = $data['data']['rules'] ?? null;
        if ( is_array( $rules ) ) {
            /**
             * Filters the most rules one import file may hold.
             *
             * @param int $max Default 500.
             */
            $max = (int) apply_filters( 'wpadc_import_max_rules', Schema::MAX_RULES );
            if ( count( $rules ) > $max ) {
                throw new ImportException(
                    /* translators: %d: maximum number of rules */
                    sprintf( __( 'The file has too many rules (the limit is %d).', 'wp-affiliate-disclosure' ), $max ),
                    'wpadc_import_too_many_rules',
                    400
                );
            }
        }

        foreach ( [ 'templates' => __( 'Custom templates are not supported in this version and were ignored.', 'wp-affiliate-disclosure' ), 'styling_presets' => __( 'Custom styling presets are not supported in this version and were ignored.', 'wp-affiliate-disclosure' ) ] as $key => $message ) {
            if ( isset( $data['data'][ $key ] ) && is_array( $data['data'][ $key ] ) && [] !== $data['data'][ $key ] ) {
                $warnings[]             = $message;
                $data['data'][ $key ] = [];
            }
        }

        // Validate the document without the rule items; a failure is fatal.
        $doc = $data;
        if ( isset( $doc['data'] ) && is_array( $doc['data'] ) && is_array( $rules ) ) {
            $doc['data']['rules'] = [];
        }
        $valid = Schema::validate( $doc, Schema::document_schema(), 'document' );
        if ( true !== $valid ) {
            throw new ImportException(
                sprintf(
                    /* translators: %s: validation error */
                    __( 'The import file is not valid: %s', 'wp-affiliate-disclosure' ),
                    $valid->get_error_message()
                ),
                'wpadc_import_invalid_payload',
                400,
                [ 'details' => $valid->get_error_message() ]
            );
        }

        // Validate each rule; a failure skips that rule with a warning.
        $valid_rules = [];
        $indexes     = [];
        $skipped     = [];
        $rule_schema = Schema::rule_schema();
        foreach ( array_values( (array) $rules ) as $i => $rule ) {
            $name = is_array( $rule ) && isset( $rule['name'] ) && is_scalar( $rule['name'] ) ? (string) $rule['name'] : '';
            if ( is_array( $rule ) && ! array_key_exists( 'post_status', $rule ) && isset( $rule['enabled'] ) && is_bool( $rule['enabled'] ) ) {
                $rule['post_status'] = $rule['enabled'] ? 'publish' : 'draft';
            }
            $result = Schema::validate( $rule, $rule_schema, 'rule' );
            if ( true !== $result ) {
                $reason     = $result->get_error_message();
                $skipped[]  = [ 'index' => $i + 1, 'name' => $name, 'reason' => $reason ];
                $warnings[] = sprintf(
                    /* translators: 1: rule number, 2: rule name, 3: reason */
                    __( 'Rule #%1$d "%2$s" skipped: %3$s', 'wp-affiliate-disclosure' ),
                    $i + 1,
                    $name,
                    $reason
                );
                continue;
            }
            $valid_rules[] = rest_sanitize_value_from_schema( $rule, $rule_schema, 'rule' );
            $indexes[]     = $i + 1;
        }

        $settings = rest_sanitize_value_from_schema( (array) $data['data']['settings'], Schema::settings_schema(), 'settings' );

        return [
            'rules'    => $valid_rules,
            'indexes'  => $indexes,
            'skipped'  => $skipped,
            'settings' => is_array( $settings ) ? $settings : [],
            'warnings' => $warnings,
            'site_url' => (string) $data['site_url'],
        ];
    }

    /**
     * Resolve names, refs and settings into a plan.
     *
     * @throws ImportException wpadc_import_empty_replace when Replace would leave no rules.
     */
    public function build_plan( array $parsed, string $mode ): ImportPlan {
        $plan                = new ImportPlan();
        $plan->mode          = 'replace' === $mode ? 'replace' : 'merge';
        $plan->rules_to_skip = $parsed['skipped'];
        $plan->warnings      = $parsed['warnings'];
        $plan->same_site     = untrailingslashit( (string) $parsed['site_url'] ) === untrailingslashit( home_url() );

        if ( 'replace' === $plan->mode && ! $parsed['rules'] ) {
            throw new ImportException( __( 'The file has no valid rules. A Replace import would delete every rule, so it was refused.', 'wp-affiliate-disclosure' ), 'wpadc_import_empty_replace', 422 );
        }

        $existing = $this->existing_rules();
        $taken    = [];
        if ( 'merge' === $plan->mode ) {
            foreach ( $existing as $row ) {
                $taken[ self::normalize_title( (string) $row->post_title ) ] = true;
            }
        }

        foreach ( $parsed['rules'] as $n => $rule ) {
            $prepared          = $this->prepare_rule( $rule, $plan->same_site, $plan->warnings );
            $prepared['index'] = (int) ( $parsed['indexes'][ $n ] ?? $n + 1 ); // 1-based position in the file.
            if ( 'merge' === $plan->mode ) {
                $key = self::normalize_title( $prepared['name'] );
                if ( isset( $taken[ $key ] ) ) {
                    $prepared['name']    = $this->unique_name( $prepared['name'], $taken );
                    $prepared['renamed'] = true;
                    $key                 = self::normalize_title( $prepared['name'] );
                }
                $taken[ $key ] = true;
            }
            $plan->rules_to_add[] = $prepared;
        }

        if ( 'replace' === $plan->mode ) {
            $settings = $parsed['settings'];
            if ( isset( $settings['site_style'] ) ) {
                $style = SiteStyle::sanitize( array_replace_recursive( SiteStyle::defaults(), (array) $settings['site_style'] ), $this->is_upgrade_site() );
                if ( is_wp_error( $style ) ) {
                    unset( $settings['site_style'] );
                    $plan->warnings[] = __( 'The site style in the file can\'t be used on this site, so it was left as it is.', 'wp-affiliate-disclosure' );
                } else {
                    $settings['site_style'] = $style;
                }
            }
            $plan->settings = $settings;
            $current        = $this->current_settings();
            foreach ( $plan->settings as $key => $value ) {
                if ( ! array_key_exists( $key, $current ) || $current[ $key ] !== $value ) {
                    $plan->settings_changes[ $key ] = [ 'from' => $current[ $key ] ?? null, 'to' => $value ];
                }
            }
        }

        $this->resolve( $plan );
        return $plan;
    }

    /**
     * Match the plan's rules to the current rules (TL-9). Replace: each
     * incoming rule takes the first unmatched current rule with the same
     * normalised name (ENG-4 order) and gets `match_id`, `match_name` and its
     * field `changes`; current rules left unmatched are removed. Merge: no
     * match. Safe to run again (commit does).
     */
    public function resolve( ImportPlan $plan ): void {
        $existing              = $this->existing_rules();
        $plan->current_count   = count( $existing );
        $plan->rules_to_remove = [];

        foreach ( $plan->rules_to_add as $i => $rule ) {
            $plan->rules_to_add[ $i ]['match_id']   = 0;
            $plan->rules_to_add[ $i ]['match_name'] = '';
            $plan->rules_to_add[ $i ]['changes']    = [];
        }

        if ( 'replace' !== $plan->mode ) {
            $plan->rules_to_delete = 0;
            return;
        }

        $order  = RulesController::order_map();
        $byname = [];
        $rows   = [];
        foreach ( $existing as $row ) {
            $rows[ (int) $row->ID ] = $row;
        }
        uksort( $rows, static function ( $a, $b ) use ( $order ) {
            $pa = $order[ $a ] ?? PHP_INT_MAX;
            $pb = $order[ $b ] ?? PHP_INT_MAX;
            return $pa === $pb ? $a <=> $b : $pa <=> $pb;
        } );
        foreach ( $rows as $id => $row ) {
            $byname[ self::normalize_title( (string) $row->post_title ) ][] = $id;
        }

        $exporter = new Exporter();
        $matched  = [];
        foreach ( $plan->rules_to_add as $i => $rule ) {
            $key = self::normalize_title( (string) ( $rule['name'] ?? '' ) );
            if ( empty( $byname[ $key ] ) ) {
                continue;
            }
            $id   = (int) array_shift( $byname[ $key ] );
            $post = get_post( $id );
            if ( ! $post ) {
                continue;
            }
            $warnings = [];
            $current  = $this->prepare_rule( $exporter->export_rule( $post ), true, $warnings );
            $current['post_status'] = (string) $post->post_status;

            $plan->rules_to_add[ $i ]['match_id']   = $id;
            $plan->rules_to_add[ $i ]['match_name'] = (string) $post->post_title;
            $plan->rules_to_add[ $i ]['changes']    = $this->diff( $current, (array) $rule );
            $matched[ $id ]                         = true;
        }

        foreach ( $rows as $id => $row ) {
            if ( ! isset( $matched[ $id ] ) ) {
                $plan->rules_to_remove[] = [ 'id' => (int) $id, 'name' => (string) $row->post_title ];
            }
        }
        $plan->rules_to_delete = count( $plan->rules_to_remove );
    }

    /**
     * Convert a validated rule object into the values the writer stores.
     *
     * @param array    $rule
     * @param bool     $same_site
     * @param string[] $warnings
     */
    private function prepare_rule( array $rule, bool $same_site, array &$warnings ): array {
        $original = (string) $rule['name'];
        $name     = sanitize_text_field( $original );
        if ( '' === $name ) {
            $name = __( 'Untitled rule', 'wp-affiliate-disclosure' );
        }

        $meta = [];
        foreach ( Exporter::FIELD_MAP as $key => $spec ) {
            list( $path, $kind ) = $spec;
            $value = Exporter::get_path( $rule, $path );
            if ( null === $value ) {
                continue; // Writer fills the default.
            }
            switch ( $kind ) {
                case 'text':
                    $meta[ $key ] = wp_kses_post( (string) $value );
                    break;
                case 'placement':
                    $meta[ $key ] = implode( ',', array_map( 'strval', (array) $value ) );
                    break;
                case 'csv':
                    $meta[ $key ] = implode( ',', array_map( 'sanitize_key', (array) $value ) );
                    break;
                case 'post_refs':
                    $meta[ $key ] = implode( ',', $this->resolve_post_refs( (array) $value, $same_site, $name, $warnings ) );
                    break;
                case 'term_refs':
                    $slugs = [];
                    foreach ( (array) $value as $ref ) {
                        $slug = trim( str_replace( ',', '', wp_strip_all_tags( (string) ( $ref['slug'] ?? '' ) ) ) );
                        if ( '' !== $slug ) {
                            $slugs[] = $slug;
                        }
                    }
                    $meta[ $key ] = implode( ',', $slugs );
                    break;
                case 'int':
                    $meta[ $key ] = (int) $value;
                    break;
                case 'bool_on':
                    $meta[ $key ] = $value ? 'on' : 0;
                    break;
                default:
                    $meta[ $key ] = (string) $value;
            }
        }

        $extra = [];
        foreach ( (array) ( $rule['extra_meta'] ?? [] ) as $key => $value ) {
            $key = (string) $key;
            if ( ! Schema::is_extra_meta_key( $key ) ) {
                continue; // A trailing newline passed the schema pattern (S8).
            }
            if ( isset( Exporter::FIELD_MAP[ $key ] ) ) {
                $warnings[] = sprintf(
                    /* translators: 1: rule name, 2: meta key */
                    __( 'Rule "%1$s": extra_meta key "%2$s" duplicates a mapped field and was ignored.', 'wp-affiliate-disclosure' ),
                    $name,
                    $key
                );
                continue;
            }
            $extra[ $key ] = sanitize_text_field( (string) $value );
        }

        // 1.1 fields; a 1.0 file carries them in extra_meta, if at all (missing = defaults).
        $label = array_key_exists( 'label', $rule ) ? (string) $rule['label'] : (string) ( $extra['label'] ?? '' );
        $mode  = isset( $rule['style']['mode'] ) ? (string) $rule['style']['mode'] : (string) ( $extra['style_mode'] ?? '' );
        foreach ( Exporter::V2_KEYS as $key ) {
            unset( $extra[ $key ] );
        }

        return [
            'name'          => $name,
            'original_name' => $original,
            'renamed'       => false,
            'post_status'   => (string) $rule['post_status'],
            'meta'          => $meta,
            'extra_meta'    => $extra,
            'label'         => StyleResolver::sanitize_label( $label ),
            'style_mode'    => StyleResolver::MODE_SITE === $mode ? StyleResolver::MODE_SITE : StyleResolver::MODE_OWN,
            'id'            => isset( $rule['id'] ) ? (int) $rule['id'] : 0,
        ];
    }

    /**
     * Same site: keep the IDs. Cross-site: resolve each slug; drop what is not found.
     *
     * @return int[]
     */
    private function resolve_post_refs( array $refs, bool $same_site, string $rule_name, array &$warnings ): array {
        $ids = [];
        foreach ( $refs as $ref ) {
            $id = (int) ( $ref['id'] ?? 0 );
            if ( $same_site ) {
                $ids[] = $id;
                continue;
            }
            $slug = isset( $ref['slug'] ) && is_string( $ref['slug'] ) ? $ref['slug'] : '';
            $type = isset( $ref['post_type'] ) && is_string( $ref['post_type'] ) && '' !== $ref['post_type'] ? $ref['post_type'] : [ 'post', 'page' ];
            $post = '' !== $slug ? get_page_by_path( $slug, OBJECT, $type ) : null;
            if ( $post ) {
                $ids[] = (int) $post->ID;
                continue;
            }
            $warnings[] = sprintf(
                /* translators: 1: rule name, 2: source post ID, 3: post slug */
                __( 'Rule "%1$s": post #%2$d (%3$s) was not found on this site and was removed from the rule.', 'wp-affiliate-disclosure' ),
                $rule_name,
                $id,
                '' !== $slug ? $slug : '?'
            );
        }
        return array_values( array_unique( $ids ) );
    }

    /* ------------------------------------------------------------------ */
    /* Commit and restore                                                 */
    /* ------------------------------------------------------------------ */

    /**
     * Commit a plan. Replace: backup (rules and settings) → update the matched
     * rules in place → insert the new ones → delete the removed ones → the
     * file's settings; put back from the backup when a write fails or a hook
     * throws. Merge: inserts only, settings untouched (TL-13). On the free
     * tier the limits are applied again first (TL-14).
     *
     * The caller holds the lock (acquire_lock()) around this call.
     *
     * @return ImportResult|WP_Error
     */
    public function commit( ImportPlan $plan ) {
        if ( ! Tier::is_premium() ) {
            $this->apply_free_tier( $plan );
            $plan->warnings = array_values( array_unique( $plan->warnings ) );
            if ( 'replace' === $plan->mode && ! $plan->rules_to_add ) {
                return new WP_Error( 'wpadc_import_empty_replace', __( 'The file has no rule this site can import. A Replace import would delete every rule, so it was refused.', 'wp-affiliate-disclosure' ), [ 'status' => 422 ] );
            }
        }
        $this->resolve( $plan );

        $result       = new ImportResult();
        $result->mode = $plan->mode;
        $store        = new BackupStore();
        $backup       = null;

        try {
            if ( 'replace' === $plan->mode ) {
                $backup = BackupStore::snapshot();
                if ( ! $store->backup( $backup ) ) {
                    return new WP_Error( 'wpadc_import_backup_failed', __( 'The backup could not be saved, so nothing was changed.', 'wp-affiliate-disclosure' ), [ 'status' => 500 ] );
                }
                $result->backup = $store->describe();
            }

            foreach ( $plan->rules_to_add as $rule ) {
                $rule  = (array) $rule;
                $match = 'replace' === $plan->mode ? (int) ( $rule['match_id'] ?? 0 ) : 0;
                if ( $match > 0 && empty( $rule['changes'] ) ) {
                    $result->rules_unchanged++;
                    continue;
                }
                $id = $this->write_rule( $match, $rule, 0 === $match );
                if ( is_wp_error( $id ) ) {
                    $result->rules_failed[] = [ 'name' => (string) ( $rule['name'] ?? '' ), 'reason' => $id->get_error_message() ];
                    continue;
                }
                if ( $match > 0 ) {
                    $result->rules_updated++;
                } else {
                    $result->rules_added++;
                    $result->inserted_ids[] = $id;
                }
            }

            if ( 'replace' === $plan->mode && ! $result->rules_failed ) {
                foreach ( $plan->rules_to_remove as $row ) {
                    if ( wp_delete_post( (int) $row['id'], true ) ) {
                        $result->rules_deleted++;
                    }
                }
                if ( $plan->settings ) {
                    $result->settings_updated = $this->apply_settings( $plan->settings );
                }
            }
        } catch ( \Throwable $e ) {
            // E.g. a third-party save_post / delete_post hook threw. Undo a
            // Replace from the backup; nothing to undo before the backup exists.
            if ( 'replace' !== $plan->mode || ! is_array( $backup ) ) {
                throw $e;
            }
            $this->put_back( $backup );
            return new WP_Error(
                'wpadc_import_failed',
                __( 'The import failed, so the Replace import was undone and your previous rules were restored.', 'wp-affiliate-disclosure' ),
                [ 'status' => 500 ]
            );
        }

        if ( 'replace' === $plan->mode && $result->rules_failed && is_array( $backup ) ) {
            $this->put_back( $backup );
            return new WP_Error(
                'wpadc_import_failed',
                __( 'Some rules could not be imported, so the Replace import was undone and your previous rules were restored.', 'wp-affiliate-disclosure' ),
                [ 'status' => 500, 'rules_failed' => $result->rules_failed ]
            );
        }

        $result->imported = $result->rules_added + $result->rules_updated + $result->rules_unchanged;
        $result->message  = sprintf(
            /* translators: %d: number of rules imported (TL-12). */
            _n( '%d rule imported.', '%d rules imported.', $result->imported, 'wp-affiliate-disclosure' ),
            $result->imported
        );
        if ( 'replace' === $plan->mode ) {
            $result->message .= ' ' . __( 'The previous rules are saved in a backup.', 'wp-affiliate-disclosure' );
        }
        $result->warnings = $plan->warnings;
        $this->invalidate_caches();
        return $result;
    }

    /**
     * Undo a failed Replace from its backup payload.
     */
    private function put_back( array $backup ): void {
        try {
            $this->apply_snapshot( $backup );
        } catch ( \Throwable $e ) {
            // The backup is our own export; nothing more can be done here.
            unset( $e );
        }
        $this->invalidate_caches();
    }

    /**
     * Restore the backup (TL-18, TL-20): the current rules and settings become
     * the backup, then the backed-up rules and settings replace them. Every
     * rule comes back as stored, on every tier; a rule gets its original ID
     * when that ID is free. The caller holds the lock.
     *
     * @return array|WP_Error { restored, backup: { created_at, rule_count }, message, restored_from: { created_at, created_at_label } }
     */
    public function restore() {
        $store = new BackupStore();
        $old   = $store->get_latest_backup();
        if ( ! $old ) {
            return BackupStore::no_backup_error();
        }

        try {
            $parsed = $this->parse( $old['payload'], false );
        } catch ( ImportException $e ) {
            return new WP_Error( 'wpadc_restore_invalid', __( 'The backup can\'t be read, so nothing was changed.', 'wp-affiliate-disclosure' ), [ 'status' => 500, 'details' => $e->getMessage() ] );
        }

        $current = BackupStore::snapshot();
        if ( ! $store->backup( $current ) ) {
            return new WP_Error( 'wpadc_import_backup_failed', __( 'The backup could not be saved, so nothing was changed.', 'wp-affiliate-disclosure' ), [ 'status' => 500 ] );
        }

        try {
            $this->write_parsed( $parsed );
        } catch ( \Throwable $e ) {
            $this->put_back( $current );
            $store->write( $old );
            CountCache::bump();
            return new WP_Error( 'wpadc_restore_failed', __( 'The restore failed, so your rules were left as they were.', 'wp-affiliate-disclosure' ), [ 'status' => 500 ] );
        }

        $this->invalidate_caches();
        CountCache::bump();

        $count = count( $parsed['rules'] );
        $label = BackupStore::date_label( $old );
        $new   = (array) $store->describe();

        $message = '' !== $label
            ? sprintf(
                /* translators: 1: number of rules, 2: backup date, e.g. "3 Dec 2026, 14:05" (TL-19). */
                _n( 'Restored %1$d rule from the backup of %2$s. Your rules from before the restore are now the backup.', 'Restored %1$d rules from the backup of %2$s. Your rules from before the restore are now the backup.', $count, 'wp-affiliate-disclosure' ),
                $count,
                $label
            )
            : sprintf(
                /* translators: %d: number of rules. */
                _n( 'Restored %d rule from the backup. Your rules from before the restore are now the backup.', 'Restored %d rules from the backup. Your rules from before the restore are now the backup.', $count, 'wp-affiliate-disclosure' ),
                $count
            );

        return [
            'restored'      => $count,
            'backup'        => [
                'created_at' => (string) ( $new['created_at'] ?? '' ),
                'rule_count' => (int) ( $new['rule_count'] ?? 0 ),
            ],
            'message'       => $message,
            'restored_from' => [
                'created_at'       => (string) ( $old['created_at'] ?? '' ),
                'created_at_label' => $label,
            ],
        ];
    }

    /**
     * Make the site's rules and settings equal a backup payload.
     *
     * @throws ImportException When the payload does not parse.
     */
    private function apply_snapshot( array $payload ): void {
        $this->write_parsed( $this->parse( $payload, false ) );
    }

    /**
     * Write a parsed backup: a rule whose ID is a current rule is updated in
     * place, any other is inserted with its ID when that ID is free; current
     * rules not in the backup are deleted; then the settings. No tier limit.
     */
    private function write_parsed( array $parsed ): void {
        $existing = [];
        foreach ( $this->existing_rules() as $row ) {
            $existing[ (int) $row->ID ] = true;
        }

        $keep = [];
        foreach ( $parsed['rules'] as $rule ) {
            $warnings = [];
            $prepared = $this->prepare_rule( $rule, true, $warnings );
            $id       = (int) $prepared['id'];
            if ( $id > 0 && isset( $existing[ $id ] ) && ! isset( $keep[ $id ] ) ) {
                $written = $this->write_rule( $id, $prepared, true );
            } else {
                $written = $this->write_rule( 0, $prepared, true, $id );
            }
            if ( is_wp_error( $written ) ) {
                throw new \RuntimeException( $written->get_error_message() );
            }
            $keep[ (int) $written ] = true;
        }

        foreach ( array_keys( $existing ) as $id ) {
            if ( ! isset( $keep[ $id ] ) ) {
                wp_delete_post( (int) $id, true );
            }
        }

        if ( $parsed['settings'] ) {
            $settings = $parsed['settings'];
            if ( isset( $settings['site_style'] ) ) {
                $settings['site_style'] = array_replace_recursive( SiteStyle::defaults(), (array) $settings['site_style'] );
            }
            $this->apply_settings( $settings, true );
        }
    }

    /**
     * Write one prepared rule: update rule $id in place, or insert a new rule
     * (with `import_id` when $import_id is given and free). Every builder meta
     * key is written (defaults for the missing ones), then extra_meta, the
     * label and the style mode.
     *
     * @param int   $id        Rule to update; 0 inserts.
     * @param array $rule      Prepared rule.
     * @param bool  $set_name  Write the rule's name (a Replace match keeps the current name).
     * @param int   $import_id Wanted ID for an insert.
     * @return int|WP_Error Post ID.
     */
    private function write_rule( int $id, array $rule, bool $set_name, int $import_id = 0 ) {
        $status = in_array( $rule['post_status'] ?? '', self::RULE_STATUSES, true ) ? $rule['post_status'] : 'publish';
        $name   = sanitize_text_field( (string) ( $rule['name'] ?? '' ) );

        if ( $id > 0 ) {
            $args = [
                'ID'          => $id,
                'post_status' => $status,
            ];
            if ( $set_name ) {
                $args['post_title'] = wp_slash( $name );
            }
            $post_id = wp_update_post( $args, true );
        } else {
            $args = [
                'post_type'   => 'wpadc',
                'post_status' => $status,
                'post_title'  => wp_slash( $name ),
            ];
            if ( $import_id > 0 ) {
                $args['import_id'] = $import_id;
            }
            $post_id = wp_insert_post( $args, true );
        }
        if ( is_wp_error( $post_id ) ) {
            return $post_id;
        }
        if ( ! $post_id ) {
            return new WP_Error( 'wpadc_import_insert_failed', __( 'The rule could not be saved.', 'wp-affiliate-disclosure' ) );
        }

        $values = self::meta_values( (array) ( $rule['meta'] ?? [] ) );
        $mode   = StyleResolver::MODE_SITE === ( $rule['style_mode'] ?? '' ) ? StyleResolver::MODE_SITE : StyleResolver::MODE_OWN;
        foreach ( $values as $key => $value ) {
            update_post_meta( $post_id, '_wpadc_' . $key, wp_slash( $value ) );
        }
        foreach ( (array) ( $rule['extra_meta'] ?? [] ) as $key => $value ) {
            $key = (string) $key;
            if ( isset( Exporter::FIELD_MAP[ $key ] ) || in_array( $key, Exporter::V2_KEYS, true ) || ! Schema::is_extra_meta_key( $key ) ) {
                continue;
            }
            update_post_meta( $post_id, '_wpadc_' . $key, wp_slash( sanitize_text_field( (string) $value ) ) );
        }

        $label = StyleResolver::sanitize_label( (string) ( $rule['label'] ?? '' ) );
        if ( '' === $label ) {
            delete_post_meta( $post_id, StyleResolver::META_LABEL );
        } else {
            update_post_meta( $post_id, StyleResolver::META_LABEL, wp_slash( $label ) );
        }
        // A missing mode reads as `own` (StyleResolver::mode()), so `own` is
        // only written over a stored `site`; a rule without the row keeps none.
        if ( StyleResolver::MODE_SITE === $mode ) {
            update_post_meta( $post_id, StyleResolver::META_MODE, StyleResolver::MODE_SITE );
        } elseif ( metadata_exists( 'post', (int) $post_id, StyleResolver::META_MODE ) && StyleResolver::MODE_OWN !== get_post_meta( (int) $post_id, StyleResolver::META_MODE, true ) ) {
            update_post_meta( $post_id, StyleResolver::META_MODE, StyleResolver::MODE_OWN );
        }

        return (int) $post_id;
    }

    /**
     * The builder meta a prepared rule stores: every default key, the rule's
     * values over them, sanitised as the builder does.
     */
    private static function meta_values( array $meta ): array {
        $defaults = function_exists( 'wpadcb_default_meta' ) ? (array) wpadcb_default_meta() : [];
        $values   = array_merge( $defaults, array_intersect_key( $meta, Exporter::FIELD_MAP ) );
        if ( function_exists( 'wpadcb_sanitize_meta_values' ) ) {
            $values = (array) wpadcb_sanitize_meta_values( $values );
        }
        $values['disclosure_statement'] = wp_kses_post( (string) ( $values['disclosure_statement'] ?? '' ) );
        $values['customize_appearance'] = 'on' === ( $values['customize_appearance'] ?? 0 ) ? 'on' : 0;
        $values['priority']             = max( 1, (int) ( $values['priority'] ?? 1 ) );
        foreach ( [ 'statement_position', 'post_type', 'condition', 'ids', 'taxonomies', 'advanced_filter', 'exclude_taxonomies', 'excludes_ids' ] as $key ) {
            if ( isset( $values[ $key ] ) ) {
                $values[ $key ] = sanitize_text_field( (string) $values[ $key ] );
            }
        }
        return $values;
    }

    /**
     * Write settings. Legacy keys of `wpadc_settings`, plus (1.1) `site_style`
     * and `accessible_markup`.
     *
     * @param array $settings Settings from a file or a backup.
     * @param bool  $as_stored Restore: write the site style without the
     *                         upgraded-site check (it was this site's own value).
     * @return bool Whether anything changed.
     */
    private function apply_settings( array $settings, bool $as_stored = false ): bool {
        $changed = false;
        $stored  = get_option( Exporter::SETTINGS_OPTION, [] );
        $stored  = is_array( $stored ) ? $stored : [];
        $new     = $stored;
        foreach ( $settings as $key => $value ) {
            if ( ! array_key_exists( $key, Exporter::settings_defaults() ) ) {
                continue;
            }
            if ( 'css_class_prefix' === $key ) {
                $value = sanitize_html_class( strtolower( (string) $value ) );
            }
            $new[ $key ] = $value;
        }
        if ( $new !== $stored ) {
            $changed = (bool) update_option( Exporter::SETTINGS_OPTION, $new ) || $changed;
        }

        if ( isset( $settings['site_style'] ) && is_array( $settings['site_style'] ) ) {
            $style = $as_stored ? $settings['site_style'] : SiteStyle::sanitize( $settings['site_style'], $this->is_upgrade_site() );
            if ( is_array( $style ) && $style !== SiteStyle::get() ) {
                SiteStyle::save( $style );
                $changed = true;
            }
        }

        if ( array_key_exists( 'accessible_markup', $settings ) ) {
            $markup = (bool) $settings['accessible_markup'];
            if ( $markup !== Markup::is_accessible() || false === get_option( Upgrade::OPT_ACCESSIBLE_MARKUP, false ) ) {
                if ( false === get_option( Upgrade::OPT_ACCESSIBLE_MARKUP, false ) ) {
                    add_option( Upgrade::OPT_ACCESSIBLE_MARKUP, $markup ? '1' : '0', '', 'yes' );
                } else {
                    update_option( Upgrade::OPT_ACCESSIBLE_MARKUP, $markup ? '1' : '0' );
                }
                $changed = true;
            }
        }

        return $changed;
    }

    /**
     * Current values of every setting a file can carry.
     */
    private function current_settings(): array {
        $stored = get_option( Exporter::SETTINGS_OPTION, [] );
        $out    = array_merge( Exporter::settings_defaults(), is_array( $stored ) ? $stored : [] );
        // Stored values in the types a file carries, so "1" and true are no change.
        $out['default_position']  = (string) $out['default_position'];
        $out['enable_shortcode']  = (bool) rest_sanitize_boolean( $out['enable_shortcode'] );
        $out['css_class_prefix']  = (string) $out['css_class_prefix'];
        $out['site_style']        = SiteStyle::get();
        $out['accessible_markup'] = Markup::is_accessible();
        return $out;
    }

    private function is_upgrade_site(): bool {
        return Upgrade::UPGRADE === get_option( Upgrade::OPT_INSTALL_TYPE, Upgrade::FRESH );
    }

    private function invalidate_caches(): void {
        if ( class_exists( '\\WPADC\\Editor\\PostMeta' ) && method_exists( '\\WPADC\\Editor\\PostMeta', 'invalidate_rule_post_types' ) ) {
            \WPADC\Editor\PostMeta::invalidate_rule_post_types();
        }
        CountCache::bump();
    }

    /* ------------------------------------------------------------------ */
    /* Review texts (TL-8)                                                */
    /* ------------------------------------------------------------------ */

    /**
     * Field diffs between a current rule and an incoming one (both
     * prepared), in TL-8 order: `{ field, label, from, to, from_text, to_text }`.
     */
    private function diff( array $current, array $incoming ): array {
        $a = self::comparable( $current );
        $b = self::comparable( $incoming );

        $changes = [];
        foreach ( self::FIELD_GROUPS as $field => $keys ) {
            if ( 'status' === $field ) {
                $from = $a['status'];
                $to   = $b['status'];
            } elseif ( 'label' === $field ) {
                $from = $a['label'];
                $to   = $b['label'];
            } else {
                $from = array_intersect_key( $a['meta'], array_flip( $keys ) );
                $to   = array_intersect_key( $b['meta'], array_flip( $keys ) );
                if ( 'style' === $field ) {
                    $from = [ 'mode' => $a['mode'] ] + $from;
                    $to   = [ 'mode' => $b['mode'] ] + $to;
                }
                if ( 'other' === $field ) {
                    foreach ( $b['extra'] as $key => $value ) {
                        $from[ 'extra:' . $key ] = $a['extra'][ $key ] ?? '';
                        $to[ 'extra:' . $key ]   = $value;
                    }
                }
            }
            if ( $from === $to ) {
                continue;
            }
            $row = $this->change_row( $field, $from, $to, $a['meta'], $b['meta'] );
            if ( null !== $row ) {
                $changes[] = $row;
            }
        }
        return $changes;
    }

    /**
     * A rule reduced to strings for comparison (both sides go through the
     * writer's normalisation).
     */
    private static function comparable( array $rule ): array {
        $values = self::meta_values( (array) ( $rule['meta'] ?? [] ) );
        $mode   = StyleResolver::MODE_SITE === ( $rule['style_mode'] ?? '' ) ? StyleResolver::MODE_SITE : StyleResolver::MODE_OWN;
        // Compare the style by what renders (StyleResolver::for_rule(), CssGenerator):
        // in site mode, or with appearance customisation off, the stored own
        // preset and colours print nothing, so they are not compared.
        if ( StyleResolver::MODE_SITE === $mode || 'on' !== $values['customize_appearance'] ) {
            foreach ( self::FIELD_GROUPS['style'] as $key ) {
                $values[ $key ] = '';
            }
        }
        $values = array_map( static function ( $value ) {
            return is_scalar( $value ) ? (string) $value : '';
        }, $values );
        $extra = array_map( 'strval', (array) ( $rule['extra_meta'] ?? [] ) );
        ksort( $extra );
        return [
            'status' => (string) ( $rule['post_status'] ?? 'publish' ),
            'meta'   => $values,
            'extra'  => $extra,
            'label'  => self::effective_label( (string) ( $rule['label'] ?? '' ) ),
            'mode'   => $mode,
        ];
    }

    /**
     * The label a rule shows (StyleResolver::label()): the stored text, or
     * the default label when it is blank. Labels are compared by this, so a
     * stored "Affiliate disclosure" and an empty label are the same.
     */
    private static function effective_label( string $label ): string {
        $label = trim( StyleResolver::sanitize_label( $label ) );
        return '' !== $label ? $label : StyleResolver::default_label();
    }

    /**
     * One review row with typed values and plain-text texts.
     *
     * @param string $field    Field key.
     * @param mixed  $from     Comparable value before.
     * @param mixed  $to       Comparable value after.
     * @param array  $ctx_from Every comparable meta value before (context for the text).
     * @param array  $ctx_to   Every comparable meta value after.
     */
    private function change_row( string $field, $from, $to, array $ctx_from, array $ctx_to ): ?array {
        $labels = self::field_labels();
        $row    = [
            'field'     => $field,
            'label'     => $labels[ $field ] ?? $field,
            'from'      => $this->typed( $field, $from ),
            'to'        => $this->typed( $field, $to ),
            'from_text' => $this->field_text( $field, $from, $ctx_from ),
            'to_text'   => $this->field_text( $field, $to, $ctx_to ),
        ];
        return self::with_details( $row, $from, $to );
    }

    /**
     * When a row's two texts read the same, add the values that differ to
     * each side ("Banner (Background: #fff4e5)"); a row with no difference
     * left to show is dropped (null).
     *
     * @param array $row  Review row.
     * @param mixed $from Value before.
     * @param mixed $to   Value after.
     */
    private static function with_details( array $row, $from, $to ): ?array {
        if ( $row['from_text'] !== $row['to_text'] ) {
            return $row;
        }
        list( $a, $b ) = self::details( $from, $to );
        if ( $a === $b ) {
            return null;
        }
        $row['from_text'] .= ' (' . $a . ')';
        $row['to_text']   .= ' (' . $b . ')';
        return $row;
    }

    /**
     * The parts of two values that differ, as "<Name>: <value>; …" per side.
     *
     * @param mixed $from Value before.
     * @param mixed $to   Value after.
     * @return string[] [ before, after ]
     */
    private static function details( $from, $to ): array {
        $show = static function ( $value ): string {
            if ( is_bool( $value ) ) {
                return $value ? __( 'On', 'wp-affiliate-disclosure' ) : __( 'Off', 'wp-affiliate-disclosure' );
            }
            if ( is_array( $value ) ) {
                return (string) wp_json_encode( $value );
            }
            $value = (string) $value;
            return '' === $value ? '–' : $value;
        };
        if ( ! is_array( $from ) || ! is_array( $to ) ) {
            return [ $show( $from ), $show( $to ) ];
        }
        $names = self::detail_names();
        $a     = [];
        $b     = [];
        foreach ( array_unique( array_merge( array_keys( $from ), array_keys( $to ) ) ) as $key ) {
            $x = $from[ $key ] ?? '';
            $y = $to[ $key ] ?? '';
            if ( is_array( $x ) && is_array( $y ) ) {
                list( $tx, $ty ) = self::details( $x, $y );
            } else {
                $tx = $show( $x );
                $ty = $show( $y );
            }
            if ( $tx === $ty ) {
                continue;
            }
            $name = $names[ (string) $key ] ?? ( 0 === strpos( (string) $key, 'extra:' ) ? substr( (string) $key, 6 ) : (string) $key );
            $a[]  = $name . ': ' . $tx;
            $b[]  = $name . ': ' . $ty;
        }
        return [ implode( '; ', $a ), implode( '; ', $b ) ];
    }

    /**
     * Names of the sub-values the review details can list.
     */
    private static function detail_names(): array {
        return [
            'mode'                 => __( 'Style source', 'wp-affiliate-disclosure' ),
            'customize_appearance' => __( 'Own style', 'wp-affiliate-disclosure' ),
            'style_preset'         => __( 'Preset', 'wp-affiliate-disclosure' ),
            'style_bg_color'       => __( 'Background', 'wp-affiliate-disclosure' ),
            'style_text_color'     => __( 'Text colour', 'wp-affiliate-disclosure' ),
            'style_border_color'   => __( 'Border colour', 'wp-affiliate-disclosure' ),
            'style_border_style'   => __( 'Border style', 'wp-affiliate-disclosure' ),
            'style_border_width'   => __( 'Border width', 'wp-affiliate-disclosure' ),
            'style_border_radius'  => __( 'Corner radius', 'wp-affiliate-disclosure' ),
            'style_padding_y'      => __( 'Padding top and bottom', 'wp-affiliate-disclosure' ),
            'style_padding_x'      => __( 'Padding left and right', 'wp-affiliate-disclosure' ),
            'style_margin_y'       => __( 'Margin top and bottom', 'wp-affiliate-disclosure' ),
            'style_margin_x'       => __( 'Margin left and right', 'wp-affiliate-disclosure' ),
            'disclosure_statement' => __( 'HTML', 'wp-affiliate-disclosure' ),
            'ids'                  => __( 'Post IDs', 'wp-affiliate-disclosure' ),
            'excludes_ids'         => __( 'Post IDs', 'wp-affiliate-disclosure' ),
            'taxonomies'           => __( 'Slugs', 'wp-affiliate-disclosure' ),
            'exclude_taxonomies'   => __( 'Slugs', 'wp-affiliate-disclosure' ),
            'template_id'          => __( 'Template', 'wp-affiliate-disclosure' ),
            'template_variant'     => __( 'Template variant', 'wp-affiliate-disclosure' ),
            'content_parent_selector' => __( 'Content selector', 'wp-affiliate-disclosure' ),
            'preset'               => __( 'Preset', 'wp-affiliate-disclosure' ),
            'colors'               => __( 'Colours', 'wp-affiliate-disclosure' ),
            'bg'                   => __( 'Background', 'wp-affiliate-disclosure' ),
            'ink'                  => __( 'Text', 'wp-affiliate-disclosure' ),
            'line'                 => __( 'Border', 'wp-affiliate-disclosure' ),
            'link'                 => __( 'Link', 'wp-affiliate-disclosure' ),
        ];
    }

    /**
     * Review field labels (TL-8).
     */
    public static function field_labels(): array {
        return [
            'status'         => __( 'Status', 'wp-affiliate-disclosure' ),
            'statement'      => __( 'Disclosure text', 'wp-affiliate-disclosure' ),
            'placement'      => __( 'Placement', 'wp-affiliate-disclosure' ),
            'post_types'     => __( 'Post type', 'wp-affiliate-disclosure' ),
            'condition'      => __( 'Shows on', 'wp-affiliate-disclosure' ),
            'specific_posts' => __( 'Specific posts', 'wp-affiliate-disclosure' ),
            'terms'          => __( 'Categories and tags', 'wp-affiliate-disclosure' ),
            'exceptions'     => __( 'Exceptions', 'wp-affiliate-disclosure' ),
            'style'          => __( 'Style', 'wp-affiliate-disclosure' ),
            'order'          => __( 'Order', 'wp-affiliate-disclosure' ),
            'label'          => __( 'Label', 'wp-affiliate-disclosure' ),
            'other'          => __( 'Other settings', 'wp-affiliate-disclosure' ),
        ];
    }

    /**
     * The API value of a field (the REST rule shape where there is one).
     *
     * @param string $field Field key.
     * @param mixed  $value Comparable value.
     * @return mixed
     */
    private function typed( string $field, $value ) {
        switch ( $field ) {
            case 'statement':
                return (string) $value['disclosure_statement'];
            case 'placement':
                return Exporter::placements_from_csv( (string) $value['statement_position'] );
            case 'post_types':
                return Exporter::csv( (string) $value['post_type'] );
            case 'condition':
                return (string) $value['condition'];
            case 'specific_posts':
                return Exporter::csv_ids( (string) $value['ids'] );
            case 'terms':
                return Exporter::csv( (string) $value['taxonomies'] );
            case 'exceptions':
                return [
                    'filter' => '' === $value['advanced_filter'] ? 'none' : (string) $value['advanced_filter'],
                    'posts'  => Exporter::csv_ids( (string) $value['excludes_ids'] ),
                    'terms'  => Exporter::csv( (string) $value['exclude_taxonomies'] ),
                ];
            case 'order':
                return (int) $value['priority'];
            case 'status':
            case 'label':
                return (string) $value;
            default:
                return $value;
        }
    }

    /**
     * Plain text of a field value for the review.
     *
     * @param string $field Field key.
     * @param mixed  $value Comparable value.
     * @param array  $ctx   Every comparable meta value of the same side.
     */
    private function field_text( string $field, $value, array $ctx ): string {
        switch ( $field ) {
            case 'status':
                return self::status_text( (string) $value );
            case 'statement':
                // Display text: "Brew &amp; Bean" (kses storage) reads "Brew & Bean" (bug 4).
                return trim( self::plain_text( wp_strip_all_tags( (string) $value['disclosure_statement'] ) ) );
            case 'placement':
                return self::placements_text( Exporter::placements_from_csv( (string) $value['statement_position'] ) );
            case 'post_types':
                return RuleSummary::join( array_map( [ self::class, 'post_type_label' ], Exporter::csv( (string) $value['post_type'] ) ) );
            case 'condition':
                if ( 'ids' === $value['condition'] ) {
                    return __( 'Specific posts', 'wp-affiliate-disclosure' );
                }
                if ( 'taxonomy' === $value['condition'] ) {
                    return __( 'Categories and tags', 'wp-affiliate-disclosure' );
                }
                return RuleSummary::sentence( [ 'post_type' => (string) ( $ctx['post_type'] ?? 'post' ), 'condition' => 'none' ] );
            case 'specific_posts':
                return self::titles_text( Exporter::csv_ids( (string) $value['ids'] ) );
            case 'terms':
                return self::terms_text( Exporter::csv( (string) $value['taxonomies'] ) );
            case 'exceptions':
                if ( 'exclude_ids' === $value['advanced_filter'] ) {
                    /* translators: %s: post titles (an exception in the import review). */
                    return sprintf( __( 'Posts: %s', 'wp-affiliate-disclosure' ), self::titles_text( Exporter::csv_ids( (string) $value['excludes_ids'] ) ) );
                }
                if ( 'exclude_taxonomy' === $value['advanced_filter'] ) {
                    /* translators: %s: category and tag names (an exception in the import review). */
                    return sprintf( __( 'Categories and tags: %s', 'wp-affiliate-disclosure' ), self::terms_text( Exporter::csv( (string) $value['exclude_taxonomies'] ) ) );
                }
                return __( 'None', 'wp-affiliate-disclosure' );
            case 'style':
                return self::style_text( $value );
            case 'order':
                return (string) (int) $value['priority'];
            case 'label':
                return '' === (string) $value ? StyleResolver::default_label() : (string) $value;
            default:
                $parts = [];
                $names = [
                    'template_id'             => __( 'Template', 'wp-affiliate-disclosure' ),
                    'template_variant'        => __( 'Template variant', 'wp-affiliate-disclosure' ),
                    'content_parent_selector' => __( 'Content selector', 'wp-affiliate-disclosure' ),
                ];
                foreach ( (array) $value as $key => $item ) {
                    $key     = (string) $key;
                    $name    = $names[ $key ] ?? ( 0 === strpos( $key, 'extra:' ) ? substr( $key, 6 ) : $key );
                    $parts[] = $name . ': ' . ( '' === (string) $item ? '–' : (string) $item );
                }
                return implode( '; ', $parts );
        }
    }

    /**
     * "Live", "Draft", "Pending" or "Private".
     */
    public static function status_text( string $status ): string {
        switch ( $status ) {
            case 'publish':
                return __( 'Live', 'wp-affiliate-disclosure' );
            case 'pending':
                return __( 'Pending', 'wp-affiliate-disclosure' );
            case 'private':
                return __( 'Private', 'wp-affiliate-disclosure' );
            default:
                return __( 'Draft', 'wp-affiliate-disclosure' );
        }
    }

    /**
     * "Before the content and After paragraph 2".
     *
     * @param string[] $placements Placement slugs.
     */
    public static function placements_text( array $placements ): string {
        return RuleSummary::join( array_map( [ RuleValidator::class, 'placement_label' ], array_values( $placements ) ) );
    }

    /**
     * A post type's singular name, or the slug.
     */
    public static function post_type_label( string $type ): string {
        $object = get_post_type_object( $type );
        return $object && isset( $object->labels->singular_name ) ? (string) $object->labels->singular_name : $type;
    }

    /**
     * Review text as a person reads it: entities decoded (`&amp;` → `&`).
     * Display only; the plan and what is stored keep their bytes (bug 4).
     *
     * @param string $text Stored or file text, tags already stripped.
     */
    public static function plain_text( string $text ): string {
        return html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
    }

    /**
     * Quoted post titles, or "None".
     *
     * @param int[] $ids Post IDs.
     */
    private static function titles_text( array $ids ): string {
        if ( ! $ids ) {
            return __( 'None', 'wp-affiliate-disclosure' );
        }
        $titles = [];
        foreach ( $ids as $id ) {
            $title    = get_post( $id ) ? get_the_title( $id ) : '';
            $titles[] = '' !== $title ? '"' . self::plain_text( wp_strip_all_tags( $title ) ) . '"' : '#' . $id;
        }
        return implode( ', ', $titles );
    }

    /**
     * Term names for slugs (any taxonomy), or "None".
     *
     * @param string[] $slugs Term slugs.
     */
    private static function terms_text( array $slugs ): string {
        if ( ! $slugs ) {
            return __( 'None', 'wp-affiliate-disclosure' );
        }
        $names = [];
        foreach ( $slugs as $slug ) {
            $name = $slug;
            foreach ( get_taxonomies() as $taxonomy ) {
                $term = get_term_by( 'slug', $slug, $taxonomy );
                if ( $term ) {
                    $name = self::plain_text( (string) $term->name );
                    break;
                }
            }
            $names[] = $name;
        }
        return RuleSummary::join( $names );
    }

    /**
     * "Site style", "No style", "Banner", "Custom (as set in 1.x)", …
     *
     * @param array $value Style values with `mode`.
     */
    private static function style_text( array $value ): string {
        if ( StyleResolver::MODE_SITE === $value['mode'] ) {
            return __( 'Site style', 'wp-affiliate-disclosure' );
        }
        if ( 'on' !== $value['customize_appearance'] ) {
            return __( 'No style', 'wp-affiliate-disclosure' );
        }
        return self::preset_name( (string) $value['style_preset'] );
    }

    /**
     * A stored preset slug's name (ENG-13 names).
     */
    private static function preset_name( string $slug ): string {
        $names = [
            'boxed'   => __( 'Soft', 'wp-affiliate-disclosure' ),
            'minimal' => __( 'Outline', 'wp-affiliate-disclosure' ),
            'banner'  => __( 'Banner', 'wp-affiliate-disclosure' ),
            'inline'  => __( 'Inline', 'wp-affiliate-disclosure' ),
            'match'   => __( 'Match theme', 'wp-affiliate-disclosure' ),
            'custom'  => __( 'Custom (as set in 1.x)', 'wp-affiliate-disclosure' ),
            ''        => __( 'No style', 'wp-affiliate-disclosure' ),
        ];
        return $names[ $slug ] ?? $slug;
    }

    /**
     * A site style preset's name (UI names, ENG-14).
     */
    private static function site_preset_name( string $ui ): string {
        $slug = '' === $ui ? '' : (string) ( \WPADC\Styling\Presets::slug_for_ui( $ui ) ?? $ui );
        return self::preset_name( $slug );
    }

    /**
     * The plan's settings changes as review rows (TL-23 `settings_changes`):
     * `{ key, label, from, to, from_text, to_text }`.
     */
    public static function settings_rows( ImportPlan $plan ): array {
        $labels = [
            'site_style'        => __( 'Site style', 'wp-affiliate-disclosure' ),
            'accessible_markup' => __( 'Accessible markup', 'wp-affiliate-disclosure' ),
            'default_position'  => __( 'Default placement', 'wp-affiliate-disclosure' ),
            'enable_shortcode'  => __( 'Shortcode', 'wp-affiliate-disclosure' ),
            'css_class_prefix'  => __( 'CSS class prefix', 'wp-affiliate-disclosure' ),
        ];
        $rows = [];
        foreach ( $plan->settings_changes as $key => $change ) {
            $key  = (string) $key;
            $from = $change['from'] ?? null;
            $to   = $change['to'] ?? null;
            $row  = [
                'key'       => $key,
                'label'     => $labels[ $key ] ?? $key,
                'from'      => $from,
                'to'        => $to,
                'from_text' => self::setting_text( $key, $from ),
                'to_text'   => self::setting_text( $key, $to ),
            ];
            $row = self::with_details( $row, $from, $to );
            if ( null !== $row ) {
                $rows[] = $row;
            }
        }
        return $rows;
    }

    /**
     * Plain text of a setting value.
     *
     * @param string $key   Setting key.
     * @param mixed  $value Value.
     */
    private static function setting_text( string $key, $value ): string {
        switch ( $key ) {
            case 'site_style':
                return self::site_preset_name( is_array( $value ) ? (string) ( $value['preset'] ?? '' ) : '' );
            case 'accessible_markup':
            case 'enable_shortcode':
                return $value ? __( 'On', 'wp-affiliate-disclosure' ) : __( 'Off', 'wp-affiliate-disclosure' );
            case 'default_position':
                if ( 'both' === $value ) {
                    return __( 'Before and after the content', 'wp-affiliate-disclosure' );
                }
                return RuleValidator::placement_label( (string) $value );
            default:
                return is_scalar( $value ) ? (string) $value : '';
        }
    }

    /* ------------------------------------------------------------------ */
    /* Rule set, fingerprint, lock, names                                 */
    /* ------------------------------------------------------------------ */

    /**
     * ID, post_status, post_modified_gmt and raw post_title of every rule in
     * RULE_STATUSES, by ID.
     *
     * @return object[]
     */
    private function existing_rules(): array {
        global $wpdb;
        $in = implode( ',', array_fill( 0, count( self::RULE_STATUSES ), '%s' ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fresh read; $in is only placeholders.
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_status, post_modified_gmt, post_title FROM {$wpdb->posts} WHERE post_type = 'wpadc' AND post_status IN ($in) ORDER BY ID ASC", self::RULE_STATUSES ) );
        return is_array( $rows ) ? $rows : [];
    }

    /**
     * Hash of the current rule set and every rule's `_wpadc_*` meta; a commit
     * is refused when it changed since validate (TL-24).
     */
    public function fingerprint(): string {
        $rows = array_map( static function ( $row ) {
            $meta = [];
            foreach ( (array) get_post_meta( (int) $row->ID ) as $key => $values ) {
                if ( 0 === strpos( (string) $key, '_wpadc_' ) ) {
                    $meta[ (string) $key ] = $values;
                }
            }
            ksort( $meta );
            return [ (int) $row->ID, (string) $row->post_status, (string) $row->post_modified_gmt, (string) $row->post_title, md5( (string) wp_json_encode( $meta ) ) ];
        }, $this->existing_rules() );
        return md5( (string) wp_json_encode( $rows ) );
    }

    /**
     * Take the commit lock. False when another import holds a fresh lock.
     *
     * The row holds "<time>:<random>" (the time is what the stale check
     * reads), so each holder can tell its own lock from one taken over after
     * it went stale.
     */
    public function acquire_lock(): bool {
        global $wpdb;
        $now   = time();
        $value = $now . ':' . wp_generate_password( 12, false, false );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic lock, as WP_Upgrader::create_lock().
        $inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::LOCK_OPTION, $value ) );
        if ( $inserted ) {
            wp_cache_delete( 'notoptions', 'options' );
            $this->lock_value = $value;
            return true;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $held = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK_OPTION ) );
        if ( null === $held ) {
            // Released between the two queries: try once more.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $taken = (bool) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::LOCK_OPTION, $value ) );
            $this->lock_value = $taken ? $value : null;
            return $taken;
        }
        if ( (int) $held > $now - self::LOCK_TTL ) {
            return false;
        }
        // Stale lock: take it over only if nobody else did first.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $taken = (bool) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $value, self::LOCK_OPTION, (string) $held ) );
        wp_cache_delete( self::LOCK_OPTION, 'options' );
        $this->lock_value = $taken ? $value : null;
        return $taken;
    }

    /**
     * Release the lock this instance holds. A lock another request took over
     * after this one went stale is left alone (security review S10).
     */
    public function release_lock(): void {
        global $wpdb;
        if ( null === $this->lock_value ) {
            return;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- only the row this instance wrote.
        $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::LOCK_OPTION, $this->lock_value ) );
        wp_cache_delete( self::LOCK_OPTION, 'options' );
        $this->lock_value = null;
    }

    /**
     * Name form used to match and to detect collisions (TL-9): entities
     * decoded, trimmed, lower case, runs of white space collapsed to one space.
     */
    public static function normalize_title( string $title ): string {
        $title = html_entity_decode( wp_specialchars_decode( $title, ENT_QUOTES ), ENT_QUOTES, 'UTF-8' );
        $title = (string) preg_replace( '/[\s\x{00A0}]+/u', ' ', $title );
        $title = trim( $title );
        return function_exists( 'mb_strtolower' ) ? mb_strtolower( $title, 'UTF-8' ) : strtolower( $title );
    }

    /**
     * "{name} (2)", then "{name} (3)", … not in $taken (normalised keys), TL-8.
     */
    private function unique_name( string $name, array $taken ): string {
        $counter   = 2;
        $candidate = $name . ' (' . $counter . ')';
        while ( isset( $taken[ self::normalize_title( $candidate ) ] ) ) {
            $counter++;
            $candidate = $name . ' (' . $counter . ')';
        }
        return $candidate;
    }
}
