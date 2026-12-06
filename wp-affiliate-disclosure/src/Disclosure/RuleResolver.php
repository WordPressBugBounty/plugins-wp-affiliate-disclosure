<?php
declare(strict_types=1);
namespace WPADC\Disclosure;

defined( 'ABSPATH' ) || exit;

/**
 * Adapter over the legacy wpadc CPT rule storage.
 *
 * The front end renders through the v1.4 path (WPADC_Disclosure_Statement::render()).
 * This class answers the same question for a post outside the global query, for
 * the editor sidebar (ResolveController) and for bound blocks (find()). Its
 * matching is \WPADC\Disclosure\Matcher, shared with includes/disclosure_statement/controller.php.
 */
final class RuleResolver {

    /** Positions that are not automatic inserts. */
    const NON_AUTO_POSITIONS = array( 'shortcode', 'widget' );

    /**
     * The first Live rule (ENG-4 order, every tier) that matches the post, regardless of its positions.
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
     * Whether a rule array matches a post: Matcher code `match` (ENG-7 (b)–(e)),
     * the same test WPADC_Disclosure_Statement::render() applies on a
     * singular view of $post.
     *
     * @param array    $rule
     * @param \WP_Post $post
     * @return bool
     */
    private static function rule_matches( array $rule, \WP_Post $post ): bool {
        return Matcher::MATCH === Matcher::evaluate( $rule, $post );
    }

    /**
     * The rule's own exception (`exclude_ids`, `exclude_taxonomy`), applied on
     * every tier (ENG-8, RP-9).
     *
     * @param array    $rule
     * @param \WP_Post $post
     * @return bool
     */
    private static function is_excluded( array $rule, \WP_Post $post ): bool {
        return Matcher::is_excluded( $rule, $post );
    }
}
