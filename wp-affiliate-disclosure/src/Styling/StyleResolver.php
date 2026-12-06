<?php
/**
 * Style resolution for an automatic disclosure (ENG-12).
 *
 * @package WP_Affiliate_Disclosure
 */

declare(strict_types=1);

namespace WPADC\Styling;

defined( 'ABSPATH' ) || exit;

use WPADC\Compat\VersionGate;
use WPADC\Disclosure\PostOverrides;

/**
 * Resolves which style a rule prints: the per-post preset override, then the
 * rule's own style when its mode is `own`, then the site default.
 *
 * A rule with no `_wpadc_style_mode` meta (created before 2.0) is `own`, and
 * its own style is what 1.5 prints: `_wpadc_customize_appearance` on with
 * `_wpadc_style_preset`, or no style when customize is off.
 */
final class StyleResolver {

	/** Rule mode: the rule has its own style. Also what a rule without the meta is. */
	const MODE_OWN = 'own';

	/** Rule mode: the rule follows the site default style. */
	const MODE_SITE = 'site';

	/** Rule meta keys. */
	const META_MODE  = '_wpadc_style_mode';
	const META_LABEL = '_wpadc_label';

	/** Longest stored label, in characters (ENG-11). */
	const LABEL_MAX = 60;

	/**
	 * The rule's style mode: `site` only when stored as such, else `own`.
	 *
	 * @param int $rule_id Rule ID.
	 * @return string
	 */
	public static function mode( int $rule_id ): string {
		if ( $rule_id <= 0 ) {
			return self::MODE_OWN;
		}
		return self::MODE_SITE === get_post_meta( $rule_id, self::META_MODE, true ) ? self::MODE_SITE : self::MODE_OWN;
	}

	/**
	 * Resolve the style for a rule on a post.
	 *
	 * `slug` is the stored slug (`boxed`, `minimal`, `banner`, `inline`,
	 * `match`, `custom`) or '' for No style. `legacy_class` is the legacy
	 * markup wrapper class ('' when none, ENG-15). Site colours never print
	 * in legacy markup, so they are not part of the result.
	 *
	 * @param array $rule    Rule array (`id`, `customize_appearance`, `style_preset`, `style_mode`); keys missing from it are read from the rule's meta.
	 * @param int   $post_id Post being rendered; 0 skips the per-post override.
	 * @return array{slug:string,legacy_class:string,source:string} `source` is `post`, `rule` or `site`.
	 */
	public static function for_rule( array $rule, int $post_id ): array {
		// 1. Per-post override: a v1.5 service, so only at or above the floor.
		if ( $post_id > 0 && VersionGate::is_supported() ) {
			$override = PostOverrides::get( $post_id )['preset'];
			if ( '' !== $override ) {
				return self::result( $override, 'post' );
			}
		}

		$rule_id = isset( $rule['id'] ) ? (int) $rule['id'] : 0;
		$mode    = isset( $rule['style_mode'] ) ? (string) $rule['style_mode'] : self::mode( $rule_id );

		// 2. The rule's own style.
		if ( self::MODE_SITE !== $mode ) {
			$customize = self::value( $rule, $rule_id, 'customize_appearance' );
			if ( 'on' !== $customize ) {
				return self::result( '', 'rule' );
			}
			return self::result( sanitize_key( (string) self::value( $rule, $rule_id, 'style_preset' ) ), 'rule' );
		}

		// 3. The site default.
		$ui = (string) SiteStyle::get()['preset'];
		return self::result( (string) ( Presets::slug_for_ui( $ui ) ?? '' ), 'site' );
	}

	/**
	 * A rule's label (ENG-11): the stored plain text, or "Affiliate
	 * disclosure" when absent or blank.
	 *
	 * @param int $rule_id Rule ID.
	 * @return string
	 */
	public static function label( int $rule_id ): string {
		$stored = $rule_id > 0 ? get_post_meta( $rule_id, self::META_LABEL, true ) : '';
		$stored = is_string( $stored ) ? trim( $stored ) : '';
		return '' !== $stored ? $stored : self::default_label();
	}

	/**
	 * The default label, translated.
	 *
	 * @return string
	 */
	public static function default_label(): string {
		return __( 'Affiliate disclosure', 'wp-affiliate-disclosure' );
	}

	/**
	 * Plain-text label for storage: tags stripped, text-field rules, cut to
	 * 60 characters.
	 *
	 * @param mixed $value Raw label.
	 * @return string
	 */
	public static function sanitize_label( $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$clean = sanitize_text_field( wp_strip_all_tags( $value ) );
		return function_exists( 'mb_substr' )
			? mb_substr( $clean, 0, self::LABEL_MAX )
			: substr( $clean, 0, self::LABEL_MAX );
	}

	/**
	 * Build a result array.
	 *
	 * @param string $slug   Stored slug or ''.
	 * @param string $source `post`, `rule` or `site`.
	 * @return array
	 */
	private static function result( string $slug, string $source ): array {
		return array(
			'slug'         => $slug,
			'legacy_class' => Presets::legacy_class( $slug ),
			'source'       => $source,
		);
	}

	/**
	 * A rule value from the array when present, else from its meta.
	 *
	 * @param array  $rule    Rule array.
	 * @param int    $rule_id Rule ID.
	 * @param string $key     Key without the `_wpadc_` prefix.
	 * @return mixed
	 */
	private static function value( array $rule, int $rule_id, string $key ) {
		if ( array_key_exists( $key, $rule ) ) {
			return $rule[ $key ];
		}
		return $rule_id > 0 ? get_post_meta( $rule_id, '_wpadc_' . $key, true ) : '';
	}
}
