<?php
/**
 * Markup selection (FE-1, FE-6, WE-16).
 *
 * @package WP_Affiliate_Disclosure
 */

declare(strict_types=1);

namespace WPADC\Disclosure;

defined( 'ABSPATH' ) || exit;

use WPADC\Compat\Upgrade;
use WPADC\Compat\VersionGate;

/**
 * Which markup every disclosure path prints: the 2.0 accessible markup
 * (FE-2 to FE-5, AccessibleView) or the 1.5 markup, byte for byte (FE-6).
 *
 * Core code: it runs below the 6.6 floor too (FLR-4), so it depends on no
 * v1.5 service and on no premium-only code.
 */
final class Markup {

	/** Object cache group and key of the detected install type (per request, never persistent). */
	const CACHE_GROUP = 'wpadc_markup';
	const CACHE_KEY   = 'detected_install_type';

	/**
	 * Whether the accessible markup is on.
	 *
	 * Reads `wpadc_accessible_markup` (`1` or `0`, written once by ENG-26).
	 * When the option is absent (the 2.0 step has not run yet) the answer is
	 * what that step will write: on for a fresh install, off for an upgrade.
	 *
	 * @return bool
	 */
	public static function is_accessible(): bool {
		$stored = get_option( Upgrade::OPT_ACCESSIBLE_MARKUP, false );
		if ( false !== $stored ) {
			return is_scalar( $stored ) && '1' === (string) $stored;
		}

		$type = get_option( Upgrade::OPT_INSTALL_TYPE, '' );
		if ( Upgrade::FRESH !== $type && Upgrade::UPGRADE !== $type ) {
			$type = self::detected_install_type();
		}
		return Upgrade::FRESH === $type;
	}

	/**
	 * Upgrade::detect_install_type(), once per request until something it
	 * reads changes (a page of rows must not run one query per row).
	 *
	 * @return string
	 */
	private static function detected_install_type(): string {
		wp_cache_add_non_persistent_groups( self::CACHE_GROUP );
		$type = wp_cache_get( self::CACHE_KEY, self::CACHE_GROUP );
		if ( Upgrade::FRESH === $type || Upgrade::UPGRADE === $type ) {
			return $type;
		}
		$type = Upgrade::detect_install_type();
		wp_cache_set( self::CACHE_KEY, $type, self::CACHE_GROUP );
		foreach ( array( 'save_post_' . Upgrade::RULE_POST_TYPE, 'deleted_post', 'added_option', 'deleted_option' ) as $hook ) {
			if ( false === has_action( $hook, array( self::class, 'forget' ) ) ) {
				add_action( $hook, array( self::class, 'forget' ) );
			}
		}
		return $type;
	}

	/**
	 * Forget the detected install type.
	 *
	 * @return void
	 */
	public static function forget(): void {
		wp_cache_delete( self::CACHE_KEY, self::CACHE_GROUP );
	}

	/**
	 * A disclosure statement in the markup the site uses (FE-1): the 1.5
	 * view, byte for byte, when the accessible markup is off (FE-6); else
	 * AccessibleView (FE-2 automatic, FE-5 shortcode). The one entry point
	 * for the front end and the server-made previews (FE-19).
	 *
	 * @param array  $rule   Rule array as WPADC_Disclosure_Statement_View::render_statement() takes it.
	 * @param string $source `rule`, `override` or `shortcode`.
	 * @return string
	 */
	public static function render_statement( array $rule, string $source = AccessibleView::SOURCE_RULE ): string {
		if ( ! self::is_accessible() ) {
			return (string) ( new \WPADC_Disclosure_Statement_View() )->render_statement( $rule );
		}
		if ( AccessibleView::SOURCE_SHORTCODE === $source ) {
			return AccessibleView::shortcode( $rule );
		}
		$rule['source'] = $source;
		return AccessibleView::automatic( $rule );
	}

	/**
	 * `override` when the post has a per-post text, placement or style
	 * override that applies to this placement (a v1.5 service: at or above
	 * the floor only, never the widget), else `rule` (FE-2
	 * `data-wpadc-source`).
	 *
	 * @param int    $post_id  Post ID.
	 * @param string $selected Placement being rendered.
	 * @return string
	 */
	public static function source_for_post( int $post_id, string $selected ): string {
		// VersionGate first: below the floor no PostOverrides constant or method may autoload (FLR-4).
		if ( ! self::is_accessible()
			|| ! VersionGate::is_supported()
			|| ! in_array( $selected, PostOverrides::AUTO_POSITIONS, true )
			|| ! PostOverrides::is_registered() ) {
			return AccessibleView::SOURCE_RULE;
		}
		$overrides = PostOverrides::get( $post_id );
		if ( '' !== $overrides['text'] || '' !== $overrides['placement'] || '' !== $overrides['preset'] ) {
			return AccessibleView::SOURCE_OVERRIDE;
		}
		return AccessibleView::SOURCE_RULE;
	}
}
