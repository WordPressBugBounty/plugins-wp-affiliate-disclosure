<?php
declare(strict_types=1);
namespace WPADC\Tools;

use WP_Error;
use WPADC\Compat\Tier;

/**
 * Validates an export document into a server-side ImportPlan and commits it
 * (fix 05.3 / 05.4 / 05.5 / 05.7).
 */
final class Importer {

    /** Rule statuses that export, backup, the Replace delete set and the merge name set all use (D11). */
    const RULE_STATUSES = Schema::RULE_STATUSES;

    /** Commit lock row in wp_options (atomic INSERT IGNORE, like WP_Upgrader::create_lock()). */
    const LOCK_OPTION = 'wpadc_import.lock';

    /** A lock older than this many seconds is stale and replaced. */
    const LOCK_TTL = 300;

    /**
     * Decode, version-check, filter and validate an export file, then build
     * the plan for $mode.
     *
     * @throws ImportException With a WP_Error code and HTTP status.
     */
    public function validate( string $json, string $mode = 'merge' ): ImportPlan {
        $data = json_decode( $json, true );
        if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $data ) ) {
            throw new ImportException( __( 'Invalid JSON — could not parse file.', 'wp-affiliate-disclosure' ), 'wpadc_import_invalid_json', 400 );
        }

        $parsed = $this->parse( $data, true );
        $plan   = $this->build_plan( $parsed, $mode );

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
        $filtered->mode = $mode;

        // Free tier: applied after the filter, so a filter cannot lift the limits.
        if ( ! Tier::is_premium() ) {
            $this->apply_free_tier( $filtered );
            if ( 'replace' === $filtered->mode && ! $filtered->rules_to_add ) {
                throw new ImportException( __( 'The file has no rule this site can import. A Replace import would delete every rule, so it was refused.', 'wp-affiliate-disclosure' ), 'wpadc_import_empty_replace', 422 );
            }
        }

        return $filtered;
    }

    /**
     * Free-tier limits on a plan (TC-D13), stored in the plan so commit enforces them.
     *
     * - At most Tier::FREE_RULE_LIMIT rules after the import. Merge counts the
     *   site's existing rules (every status in RULE_STATUSES, the set a Replace
     *   would delete); Replace starts from zero.
     * - Rules are taken by priority (lower first, then file order).
     * - Premium-only options on a kept rule are removed: after-paragraph,
     *   shortcode and widget placements, every post type but the first, and
     *   the exclusion filter with its posts and terms. One warning per option.
     * - A rule left with no placement is skipped, and the next rule by
     *   priority may take the free slot.
     * - Every skipped rule is listed in rules_to_skip and gets a warning.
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
                $this->skip_for_tier(
                    $plan,
                    $rule,
                    $entry[1],
                    sprintf(
                        /* translators: %d: number of rules the free version allows */
                        _n( 'the free version is limited to %d disclosure rule.', 'the free version is limited to %d disclosure rules.', Tier::FREE_RULE_LIMIT, 'wp-affiliate-disclosure' ),
                        Tier::FREE_RULE_LIMIT
                    )
                );
                continue;
            }

            $meta = (array) ( $rule['meta'] ?? [] );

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
            throw new ImportException( __( 'Not a WP Affiliate Disclosure config file (missing or wrong "format" key).', 'wp-affiliate-disclosure' ), 'wpadc_import_wrong_format', 400 );
        }

        $version = $data['format_version'] ?? null;
        if ( ! is_string( $version ) || ! preg_match( '/^(\d+)\.(\d+)$/', $version, $m ) ) {
            throw new ImportException( __( 'Missing or malformed "format_version" key.', 'wp-affiliate-disclosure' ), 'wpadc_import_wrong_format', 400 );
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
        } else {
            $plan->rules_to_delete = count( $existing );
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
            $plan->settings = $parsed['settings'];
            $current        = $this->current_settings();
            foreach ( $plan->settings as $key => $value ) {
                if ( ! array_key_exists( $key, $current ) || $current[ $key ] !== $value ) {
                    $plan->settings_changes[ $key ] = [ 'from' => $current[ $key ] ?? null, 'to' => $value ];
                }
            }
        }

        return $plan;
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

        return [
            'name'          => $name,
            'original_name' => $original,
            'renamed'       => false,
            'post_status'   => (string) $rule['post_status'],
            'meta'          => $meta,
            'extra_meta'    => $extra,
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

    /**
     * Commit a plan. Replace: backup → delete → insert → settings, rolled back
     * from the backup when an insert fails or a hook throws.
     *
     * The caller holds the lock (acquire_lock()) around this call.
     *
     * @return ImportResult|WP_Error
     */
    public function commit( ImportPlan $plan ) {
        $result       = new ImportResult();
        $result->mode = $plan->mode;
        $store        = new BackupStore();
        $backup       = null;
        $old_settings = get_option( Exporter::SETTINGS_OPTION, null );

        try {
            if ( 'replace' === $plan->mode ) {
                $backup = ( new Exporter() )->build_payload();
                if ( ! $store->backup( $backup ) ) {
                    return new WP_Error( 'wpadc_import_backup_failed', __( 'The backup could not be saved, so nothing was changed.', 'wp-affiliate-disclosure' ), [ 'status' => 500 ] );
                }
                $result->backup        = $store->describe();
                $result->rules_deleted = $this->delete_rules();
            }

            foreach ( $plan->rules_to_add as $rule ) {
                $id = $this->insert_rule( (array) $rule );
                if ( is_wp_error( $id ) ) {
                    $result->rules_failed[] = [ 'name' => (string) ( $rule['name'] ?? '' ), 'reason' => $id->get_error_message() ];
                    continue;
                }
                $result->rules_added++;
                $result->inserted_ids[] = $id;
            }

            if ( 'replace' === $plan->mode && $plan->settings ) {
                $result->settings_updated = $this->apply_settings( $plan->settings );
            }
        } catch ( \Throwable $e ) {
            // E.g. a third-party save_post / delete_post hook threw. Undo a
            // Replace from the backup; nothing to undo before the backup exists.
            if ( 'replace' !== $plan->mode || ! is_array( $backup ) ) {
                throw $e;
            }
            // Delete every rule now present (old ones a failed delete left,
            // new ones including a half-inserted one), then restore the backup.
            $this->rollback( array_map( static function ( $row ) {
                return (int) $row->ID;
            }, $this->existing_rules() ), $backup, $old_settings );
            $this->invalidate_caches();
            return new WP_Error(
                'wpadc_import_failed',
                __( 'The import failed, so the Replace import was undone and your previous rules were restored.', 'wp-affiliate-disclosure' ),
                [ 'status' => 500 ]
            );
        }

        if ( 'replace' === $plan->mode && $result->rules_failed && is_array( $backup ) ) {
            $this->rollback( $result->inserted_ids, $backup, $old_settings );
            $this->invalidate_caches();
            return new WP_Error(
                'wpadc_import_failed',
                __( 'Some rules could not be imported, so the Replace import was undone and your previous rules were restored.', 'wp-affiliate-disclosure' ),
                [ 'status' => 500, 'rules_failed' => $result->rules_failed ]
            );
        }

        $result->warnings = $plan->warnings;
        $this->invalidate_caches();
        return $result;
    }

    /**
     * Undo a failed Replace: delete what was inserted and re-insert the backup.
     *
     * @param int[]      $inserted
     * @param array      $backup
     * @param mixed|null $old_settings
     */
    private function rollback( array $inserted, array $backup, $old_settings ): void {
        foreach ( $inserted as $id ) {
            wp_delete_post( (int) $id, true );
        }
        try {
            $parsed = $this->parse( $backup, false );
            foreach ( $parsed['rules'] as $rule ) {
                $warnings = [];
                $this->insert_rule( $this->prepare_rule( $rule, true, $warnings ) );
            }
        } catch ( ImportException $e ) {
            // The backup is our own export; nothing more can be done here.
            unset( $e );
        }
        if ( null === $old_settings ) {
            delete_option( Exporter::SETTINGS_OPTION );
        } else {
            update_option( Exporter::SETTINGS_OPTION, $old_settings );
        }
    }

    /**
     * Insert one prepared rule with every default meta key.
     *
     * @return int|WP_Error Post ID.
     */
    private function insert_rule( array $rule ) {
        $status = in_array( $rule['post_status'] ?? '', self::RULE_STATUSES, true ) ? $rule['post_status'] : 'publish';
        $name   = sanitize_text_field( (string) ( $rule['name'] ?? '' ) );

        $post_id = wp_insert_post( [
            'post_type'   => 'wpadc',
            'post_status' => $status,
            'post_title'  => wp_slash( $name ),
        ], true );
        if ( is_wp_error( $post_id ) ) {
            return $post_id;
        }
        if ( ! $post_id ) {
            return new WP_Error( 'wpadc_import_insert_failed', __( 'The rule could not be saved.', 'wp-affiliate-disclosure' ) );
        }

        $defaults = function_exists( 'wpadcb_default_meta' ) ? (array) wpadcb_default_meta() : [];
        $values   = array_merge( $defaults, array_intersect_key( (array) ( $rule['meta'] ?? [] ), Exporter::FIELD_MAP ) );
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

        foreach ( $values as $key => $value ) {
            update_post_meta( $post_id, '_wpadc_' . $key, wp_slash( $value ) );
        }
        foreach ( (array) ( $rule['extra_meta'] ?? [] ) as $key => $value ) {
            $key = (string) $key;
            if ( isset( Exporter::FIELD_MAP[ $key ] ) || ! preg_match( '/' . Schema::EXTRA_META_PATTERN . '/', $key ) ) {
                continue;
            }
            update_post_meta( $post_id, '_wpadc_' . $key, wp_slash( sanitize_text_field( (string) $value ) ) );
        }

        return (int) $post_id;
    }

    /**
     * Delete every rule in RULE_STATUSES (trash is never touched).
     *
     * @return int Rules deleted.
     */
    private function delete_rules(): int {
        $count = 0;
        foreach ( $this->existing_rules() as $row ) {
            if ( wp_delete_post( (int) $row->ID, true ) ) {
                $count++;
            }
        }
        return $count;
    }

    private function apply_settings( array $settings ): bool {
        $stored = get_option( Exporter::SETTINGS_OPTION, [] );
        $stored = is_array( $stored ) ? $stored : [];
        $new    = $stored;
        foreach ( $settings as $key => $value ) {
            if ( ! array_key_exists( $key, Exporter::settings_defaults() ) ) {
                continue;
            }
            if ( 'css_class_prefix' === $key ) {
                $value = sanitize_html_class( strtolower( (string) $value ) );
            }
            $new[ $key ] = $value;
        }
        if ( $new === $stored ) {
            return false;
        }
        return (bool) update_option( Exporter::SETTINGS_OPTION, $new );
    }

    private function current_settings(): array {
        $stored = get_option( Exporter::SETTINGS_OPTION, [] );
        return array_merge( Exporter::settings_defaults(), is_array( $stored ) ? $stored : [] );
    }

    private function invalidate_caches(): void {
        if ( class_exists( '\\WPADC\\Editor\\PostMeta' ) && method_exists( '\\WPADC\\Editor\\PostMeta', 'invalidate_rule_post_types' ) ) {
            \WPADC\Editor\PostMeta::invalidate_rule_post_types();
        }
    }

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
     * Hash of the current rule set; a commit is refused when it changed since validate.
     */
    public function fingerprint(): string {
        $rows = array_map( static function ( $row ) {
            return [ (int) $row->ID, (string) $row->post_status, (string) $row->post_modified_gmt, (string) $row->post_title ];
        }, $this->existing_rules() );
        return md5( (string) wp_json_encode( $rows ) );
    }

    /**
     * Take the commit lock. False when another import holds a fresh lock.
     */
    public function acquire_lock(): bool {
        global $wpdb;
        $now = time();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic lock, as WP_Upgrader::create_lock().
        $inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::LOCK_OPTION, (string) $now ) );
        if ( $inserted ) {
            wp_cache_delete( 'notoptions', 'options' );
            return true;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $held = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK_OPTION ) );
        if ( null === $held ) {
            // Released between the two queries: try once more.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            return (bool) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::LOCK_OPTION, (string) $now ) );
        }
        if ( (int) $held > $now - self::LOCK_TTL ) {
            return false;
        }
        // Stale lock: take it over only if nobody else did first.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $taken = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", (string) $now, self::LOCK_OPTION, (string) $held ) );
        wp_cache_delete( self::LOCK_OPTION, 'options' );
        return (bool) $taken;
    }

    public function release_lock(): void {
        delete_option( self::LOCK_OPTION );
    }

    /**
     * Title form used for collision checks: entities decoded, trimmed.
     */
    public static function normalize_title( string $title ): string {
        return trim( html_entity_decode( wp_specialchars_decode( $title, ENT_QUOTES ), ENT_QUOTES, 'UTF-8' ) );
    }

    /**
     * "{name}-imported", then "{name}-imported-2", … not in $taken (normalized keys).
     */
    private function unique_name( string $name, array $taken ): string {
        $candidate = $name . '-imported';
        $counter   = 2;
        while ( isset( $taken[ self::normalize_title( $candidate ) ] ) ) {
            $candidate = $name . '-imported-' . $counter;
            $counter++;
        }
        return $candidate;
    }
}
