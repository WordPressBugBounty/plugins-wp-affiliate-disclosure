<?php
declare(strict_types=1);
namespace WPADC\Disclosure;

/**
 * Adapter over the legacy wpadc CPT rule storage.
 *
 * The front end renders through the v1.4 path (WPADC_Disclosure_Statement::render()).
 * This class answers the same question for a post outside the global query, for
 * the editor sidebar (ResolveController) and for bound blocks (find()). Its
 * matching mirrors includes/disclosure_statement/controller.php (fix 03.4).
 */
final class RuleResolver {

    /** Positions that are not automatic inserts. */
    const NON_AUTO_POSITIONS = array( 'shortcode', 'widget' );

    /**
     * The first rule (v1.4 model order: free = first rule only, premium = all
     * by priority) that matches the post, regardless of its positions.
     * Use auto_positions() to learn whether it inserts automatically.
     *
     * @param int $post_id
     * @return Rule|null
     */
    public static function for_post( int $post_id ): ?Rule {
        if ( ! $post_id ) {
            return null;
        }

        $post = get_post( $post_id );
        if ( ! $post || ! class_exists( 'WPADC_Disclosure_Statement_Model' ) ) {
            return null;
        }

        $model = new \WPADC_Disclosure_Statement_Model( array() );
        $rules = $model->get_disclosure_rules();

        foreach ( (array) $rules as $rule_data ) {
            if ( is_array( $rule_data ) && self::rule_matches( $rule_data, $post ) ) {
                return Rule::from_array( $rule_data );
            }
        }

        return null;
    }

    /**
     * The rule's automatic positions (everything except shortcode and widget).
     *
     * @param Rule $rule
     * @return string[]
     */
    public static function auto_positions( Rule $rule ): array {
        return array_values( array_diff( $rule->positions, self::NON_AUTO_POSITIONS ) );
    }

    /**
     * Find a rule by its post ID (for block rule-bound mode).
     *
     * @param int $rule_id
     * @return Rule|null
     */
    public static function find( int $rule_id ): ?Rule {
        if ( $rule_id <= 0 ) {
            return null;
        }
        $post = get_post( $rule_id );
        if ( ! $post || 'wpadc' !== $post->post_type || 'publish' !== $post->post_status ) {
            return null;
        }

        if ( class_exists( 'WPADC_Disclosure_Statement_Model' ) ) {
            $model = new \WPADC_Disclosure_Statement_Model( array() );
            $rules = $model->get_disclosure_rules( $rule_id );
            if ( ! empty( $rules ) ) {
                return Rule::from_array( reset( $rules ) );
            }
        }

        return Rule::from_post( $post );
    }

    /**
     * Whether a rule array matches a post. Same checks, same comparisons as
     * WPADC_Disclosure_Statement::render() on a singular view of $post.
     *
     * @param array    $rule
     * @param \WP_Post $post
     * @return bool
     */
    private static function rule_matches( array $rule, \WP_Post $post ): bool {
        if ( empty( $rule['disclosure_statement'] ) ) {
            return false;
        }

        // Post type: v1.4 needs a non-empty list; an empty list matches nothing.
        $post_types = ! empty( $rule['post_type'] ) ? explode( ',', (string) $rule['post_type'] ) : array();
        $type_match = false;
        foreach ( $post_types as $post_type ) {
            if ( '' !== $post_type && $post_type === $post->post_type ) {
                $type_match = true;
                break;
            }
        }
        if ( ! $type_match ) {
            return false;
        }

        $condition = (string) ( $rule['condition'] ?? '' );
        if ( 'ids' === $condition ) {
            if ( empty( $rule['ids'] ) ) {
                return false;
            }
            // phpcs:ignore WordPress.PHP.StrictInArray.MissingTrueStrict -- loose on purpose, as in v1.4.
            if ( ! in_array( $post->ID, explode( ',', (string) $rule['ids'] ) ) ) {
                return false;
            }
        } elseif ( 'taxonomy' === $condition ) {
            if ( ! self::post_has_term_slug( $post, explode( ',', (string) ( $rule['taxonomies'] ?? '' ) ) ) ) {
                return false;
            }
        }

        return ! self::is_excluded( $rule, $post );
    }

    /**
     * Premium exclusions (`exclude_ids`, `exclude_taxonomy`). Read from the same
     * Freemius global as v1.4, so one stub drives both paths in tests.
     *
     * @param array    $rule
     * @param \WP_Post $post
     * @return bool
     */
    private static function is_excluded( array $rule, \WP_Post $post ): bool {
        global $wp_affiliate_disclosure_fs;
        if ( ! is_object( $wp_affiliate_disclosure_fs )
            || ! $wp_affiliate_disclosure_fs->is__premium_only()
            || ! $wp_affiliate_disclosure_fs->can_use_premium_code() ) {
            return false;
        }

        $filter = (string) ( $rule['advanced_filter'] ?? '' );
        if ( 'exclude_ids' === $filter ) {
            if ( empty( $rule['excludes_ids'] ) ) {
                return false;
            }
            // phpcs:ignore WordPress.PHP.StrictInArray.MissingTrueStrict -- loose on purpose, as in v1.4.
            return in_array( $post->ID, explode( ',', (string) $rule['excludes_ids'] ) );
        }
        if ( 'exclude_taxonomy' === $filter ) {
            return self::post_has_term_slug( $post, explode( ',', (string) ( $rule['exclude_taxonomies'] ?? '' ) ) );
        }
        return false;
    }

    /**
     * Whether the post has a term (any taxonomy of its type) whose slug is listed.
     *
     * @param \WP_Post $post
     * @param string[] $slugs
     * @return bool
     */
    private static function post_has_term_slug( \WP_Post $post, array $slugs ): bool {
        foreach ( get_object_taxonomies( $post->post_type ) as $taxonomy ) {
            $terms = wp_get_post_terms( $post->ID, $taxonomy );
            if ( ! is_array( $terms ) ) {
                continue;
            }
            foreach ( $terms as $term ) {
                // phpcs:ignore WordPress.PHP.StrictInArray.MissingTrueStrict -- loose on purpose, as in v1.4.
                if ( $term->slug && in_array( $term->slug, $slugs ) ) {
                    return true;
                }
            }
        }
        return false;
    }
}
