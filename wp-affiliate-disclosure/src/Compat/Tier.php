<?php
declare(strict_types=1);
namespace WPADC\Compat;

defined( 'ABSPATH' ) || exit;

/**
 * Free vs premium tier (1.5.0 free-tier gating, TC-D06 / TC-D13 / TC-D14).
 *
 * One premium test for the v1.5 write paths (REST rules, import, override
 * meta). It is the same Freemius test the v1.4 code uses
 * (`is__premium_only() && can_use_premium_code()` on the global SDK object),
 * read at call time so tests can swap the global.
 *
 * Free-tier limits are enforced when a value is written, never at render:
 * values stored while premium was active keep rendering as in 1.4.1.
 */
final class Tier {

    /** Rule placements the free tier cannot use (matches the locked options in the rule editor). */
    const PREMIUM_PLACEMENTS = [ 'after_p1', 'after_p2', 'after_p3', 'shortcode', 'widget' ];

    /** Most rules a free site may hold. */
    const FREE_RULE_LIMIT = 1;

    /**
     * Whether this installation may use premium code.
     */
    public static function is_premium(): bool {
        global $wp_affiliate_disclosure_fs;
        if ( ! is_object( $wp_affiliate_disclosure_fs )
            || ! method_exists( $wp_affiliate_disclosure_fs, 'is__premium_only' )
            || ! method_exists( $wp_affiliate_disclosure_fs, 'can_use_premium_code' ) ) {
            return false;
        }
        return (bool) $wp_affiliate_disclosure_fs->is__premium_only()
            && (bool) $wp_affiliate_disclosure_fs->can_use_premium_code();
    }

    /**
     * Whether a placement slug is premium-only.
     *
     * @param mixed $placement Placement slug.
     */
    public static function is_premium_placement( $placement ): bool {
        return is_string( $placement ) && in_array( $placement, self::PREMIUM_PLACEMENTS, true );
    }

    /**
     * The 403 message for a premium-only placement.
     */
    public static function placement_message(): string {
        return __( 'After-paragraph, Shortcode and Widget placements require the premium version.', 'wp-affiliate-disclosure' );
    }
}
