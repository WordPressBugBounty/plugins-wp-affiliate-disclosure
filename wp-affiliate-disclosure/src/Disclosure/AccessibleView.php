<?php
/**
 * The 2.0 accessible disclosure markup (FE-2 to FE-5, FE-8).
 *
 * @package WP_Affiliate_Disclosure
 */

declare(strict_types=1);

namespace WPADC\Disclosure;

defined( 'ABSPATH' ) || exit;

use WPADC\Styling\StyleResolver;

/**
 * Builds the accessible markup for the three output paths. Picked by
 * Markup::is_accessible(); with the option off nothing here runs and the
 * 1.5 markup prints unchanged (FE-6).
 *
 * Every path prints one `div` with `role="note"`, an `aria-label` equal to
 * the visible label (FE-8) and the text through `wpautop` with
 * `<strong class="wpadc-label">Label:</strong> ` leading the first
 * paragraph. No heading, no live region, no landmark.
 *
 * Core code: runs below the 6.6 floor too (FLR-4).
 */
final class AccessibleView {

	/** `data-wpadc-source` values. */
	const SOURCE_RULE      = 'rule';
	const SOURCE_OVERRIDE  = 'override';
	const SOURCE_SHORTCODE = 'shortcode';
	const SOURCE_BLOCK     = 'block';

	/**
	 * Marker class of a disclosure whose style is the site style
	 * (StyleResolver source `site`): the site colours (FE-10) apply to
	 * `.wpadc-disclosure.wpadc-style-site` only, so they never reach a rule
	 * with its own style or a per-post preset (WE-10). Accessible markup only.
	 */
	const SITE_STYLE_CLASS = 'wpadc-style-site';

	/** The content wrapper that needs no `data-parent-selector` (FE-3). */
	const DEFAULT_WRAPPER = '.entry-content';

	/** After paragraph placements and their paragraph index. */
	const PARAGRAPH_INDEX = array(
		'after_p1' => 1,
		'after_p2' => 2,
		'after_p3' => 3,
	);

	/**
	 * Legacy preset classes that have another name in the accessible markup
	 * (03 preset table): Soft was Boxed, Outline was Minimal.
	 */
	const RENAMED_PRESETS = array(
		'wpadc-preset-boxed'   => 'wpadc-preset-soft',
		'wpadc-preset-minimal' => 'wpadc-preset-outline',
	);

	/**
	 * Automatic disclosure (FE-2, FE-3).
	 *
	 * Takes the rule array the legacy view takes (`id`,
	 * `disclosure_statement`, `selected`, `style_class`,
	 * `customize_appearance`, `style_preset`, `content_parent_selector`)
	 * plus `source` (`rule` or `override`) and `style_source` (the
	 * StyleResolver source; `site` adds the SITE_STYLE_CLASS marker last).
	 * An optional `label` (non-empty string) replaces the rule's stored
	 * label: the editor preview passes the draft's (API-7); the front end
	 * never sets it, so there the label is StyleResolver::label().
	 *
	 * @param array $args Rule array.
	 * @return string
	 */
	public static function automatic( array $args ): string {
		$args     = self::defaults( $args );
		$selected = (string) $args['selected'];
		$rule_id  = absint( $args['id'] );

		$classes = array( 'wpadc-disclosure', 'wpadc-wrapper-class' );
		if ( '' !== $selected ) {
			$classes[] = 'wpadc-selected-' . sanitize_html_class( $selected );
		}
		if ( $rule_id > 0 ) {
			$classes[] = 'wpadc-rule-' . $rule_id;
		}
		$preset = self::preset_class( self::legacy_preset_class( $args ) );
		if ( '' !== $preset ) {
			$classes[] = $preset;
		}
		if ( self::follows_site_style( $args ) ) {
			$classes[] = self::SITE_STYLE_CLASS;
		}

		$source = self::SOURCE_OVERRIDE === $args['source'] ? self::SOURCE_OVERRIDE : self::SOURCE_RULE;
		$label  = self::label( $args, $rule_id );

		$attrs = array(
			'class'             => implode( ' ', $classes ),
			'role'              => 'note',
			'aria-label'        => $label,
			'data-wpadc-source' => $source,
		);

		if ( isset( self::PARAGRAPH_INDEX[ $selected ] ) ) {
			$attrs['data-paragraph-index'] = (string) self::PARAGRAPH_INDEX[ $selected ];
			$wrapper                       = trim( (string) $args['content_parent_selector'] );
			if ( '' !== $wrapper && self::DEFAULT_WRAPPER !== $wrapper ) {
				$attrs['data-parent-selector'] = $wrapper;
			}
		}

		return self::element( $attrs, wpautop( wp_kses_post( (string) $args['disclosure_statement'] ) ), $label );
	}

	/**
	 * Shortcode disclosure (FE-5): the FE-2 markup with source `shortcode`
	 * and no placement class (the SITE_STYLE_CLASS marker as in automatic()).
	 * No `id` attribute: `[wpadc id="x"]` keeps its
	 * `wp-affiliate-disclosure-x` wrapper id in the 1.5 markup only (FE-2).
	 *
	 * @param array $args Rule array as for automatic() (`label` included).
	 * @return string
	 */
	public static function shortcode( array $args ): string {
		$args    = self::defaults( $args );
		$rule_id = absint( $args['id'] );

		$classes = array( 'wpadc-disclosure', 'wpadc-wrapper-class' );
		if ( $rule_id > 0 ) {
			$classes[] = 'wpadc-rule-' . $rule_id;
		}
		$preset = self::preset_class( self::legacy_preset_class( $args ) );
		if ( '' !== $preset ) {
			$classes[] = $preset;
		}
		if ( self::follows_site_style( $args ) ) {
			$classes[] = self::SITE_STYLE_CLASS;
		}

		$label = self::label( $args, $rule_id );
		$attrs = array(
			'class'             => implode( ' ', $classes ),
			'role'              => 'note',
			'aria-label'        => $label,
			'data-wpadc-source' => self::SOURCE_SHORTCODE,
		);

		return self::element( $attrs, wpautop( wp_kses_post( (string) $args['disclosure_statement'] ) ), $label );
	}

	/**
	 * Block disclosure (FE-4). The wrapper attributes come from the caller
	 * (NoticeRenderer, through core's block supports); see
	 * block_attributes() for the plugin's part of them.
	 *
	 * @param array $args `attributes` (escaped attribute string), `text` (HTML), `label`.
	 * @return string
	 */
	public static function block( array $args ): string {
		$label = isset( $args['label'] ) ? (string) $args['label'] : StyleResolver::default_label();
		$text  = isset( $args['text'] ) ? (string) $args['text'] : '';
		$attrs = isset( $args['attributes'] ) ? (string) $args['attributes'] : '';

		return '<div ' . $attrs . '>' . self::body( wpautop( wp_kses_post( $text ) ), $label ) . '</div>';
	}

	/**
	 * The plugin's wrapper attributes for a block (FE-4), in print order.
	 * Core adds `wp-block-affiliate-disclosure-notice`, the author's class,
	 * anchor and margin. No `style`: preset colours come from the CSS.
	 *
	 * @param string $slug    Stored preset slug, or ''.
	 * @param int    $rule_id Linked rule, or 0.
	 * @param string $label   Label.
	 * @param bool   $site    The block follows the site style (adds the SITE_STYLE_CLASS marker last).
	 * @return array<string,string>
	 */
	public static function block_attributes( string $slug, int $rule_id, string $label, bool $site = false ): array {
		$classes = array( 'wpadc-disclosure' );
		$preset  = self::preset_class_for_slug( $slug );
		if ( '' !== $preset ) {
			$classes[] = $preset;
		}
		if ( $rule_id > 0 ) {
			$classes[] = 'wpadc-rule-' . $rule_id;
		}
		if ( $site ) {
			$classes[] = self::SITE_STYLE_CLASS;
		}
		return array(
			'class'             => implode( ' ', $classes ),
			'role'              => 'note',
			'aria-label'        => $label,
			'data-wpadc-source' => self::SOURCE_BLOCK,
		);
	}

	/**
	 * The accessible preset class for a stored slug: `boxed` prints
	 * `wpadc-preset-soft`, `minimal` `wpadc-preset-outline`; `banner`,
	 * `inline` and `match` keep their name; '' and `custom` print none.
	 *
	 * @param string $slug Stored slug.
	 * @return string
	 */
	public static function preset_class_for_slug( string $slug ): string {
		$slug = sanitize_html_class( $slug );
		if ( '' === $slug || 'custom' === $slug ) {
			return '';
		}
		return self::preset_class( 'wpadc-preset-' . $slug );
	}

	/**
	 * The accessible name of a legacy preset class.
	 *
	 * @param string $legacy_class Legacy class, or ''.
	 * @return string
	 */
	public static function preset_class( string $legacy_class ): string {
		return self::RENAMED_PRESETS[ $legacy_class ] ?? $legacy_class;
	}

	/**
	 * Labelled body (FE-2, FE-8): the label leads the first paragraph; when
	 * the text does not start with a paragraph the label gets its own.
	 *
	 * @param string $html  Text after wpautop.
	 * @param string $label Plain-text label.
	 * @return string
	 */
	public static function body( string $html, string $label ): string {
		$lead = '<strong class="wpadc-label">' . esc_html( $label ) . ':</strong> ';
		if ( preg_match( '/^\s*<p(?:\s[^>]*)?>/i', $html, $m ) ) {
			return substr_replace( $html, $m[0] . $lead, 0, strlen( $m[0] ) );
		}
		return '<p>' . $lead . '</p>' . $html;
	}

	/**
	 * The preset class the legacy view would print for a rule array: the
	 * resolved `style_class`, else the stored preset when appearance is
	 * customised (the same order as WPADC_Disclosure_Statement_View).
	 *
	 * @param array $args Rule array.
	 * @return string
	 */
	private static function legacy_preset_class( array $args ): string {
		if ( ! empty( $args['style_class'] ) ) {
			return sanitize_html_class( (string) $args['style_class'] );
		}
		if ( 'on' === $args['customize_appearance'] && ! empty( $args['style_preset'] ) ) {
			$preset = sanitize_key( (string) $args['style_preset'] );
			if ( in_array( $preset, array( 'minimal', 'boxed', 'banner', 'inline' ), true ) ) {
				return 'wpadc-preset-' . $preset;
			}
		}
		return '';
	}

	/**
	 * Whether a rule array's style is the site style: the caller passes the
	 * StyleResolver source as `style_source` when it resolved the style (no
	 * explicit `style_class`). Absent means not the site's.
	 *
	 * @param array $args Rule array (after defaults()).
	 * @return bool
	 */
	private static function follows_site_style( array $args ): bool {
		return 'site' === $args['style_source'];
	}

	/**
	 * The label of a rule array: its `label` when that is a non-empty string
	 * (the editor preview's draft label), else the rule's stored label or
	 * the default (StyleResolver::label()).
	 *
	 * @param array $args    Rule array.
	 * @param int   $rule_id Rule ID.
	 * @return string
	 */
	private static function label( array $args, int $rule_id ): string {
		if ( isset( $args['label'] ) && is_string( $args['label'] ) && '' !== trim( $args['label'] ) ) {
			return $args['label'];
		}
		return StyleResolver::label( $rule_id );
	}

	/**
	 * Rule array defaults.
	 *
	 * @param array $args Rule array.
	 * @return array
	 */
	private static function defaults( array $args ): array {
		return array_merge(
			array(
				'id'                      => 0,
				'disclosure_statement'    => '',
				'selected'                => '',
				'style_class'             => '',
				'wrapper_id'              => '',
				'customize_appearance'    => 0,
				'style_preset'            => '',
				'content_parent_selector' => self::DEFAULT_WRAPPER,
				'source'                  => self::SOURCE_RULE,
				'style_source'            => '',
			),
			$args
		);
	}

	/**
	 * One `div` with escaped attributes and the labelled body.
	 *
	 * @param array<string,string> $attrs Attributes in print order.
	 * @param string               $html  Text after wpautop.
	 * @param string               $label Label.
	 * @return string
	 */
	private static function element( array $attrs, string $html, string $label ): string {
		$out = '';
		foreach ( $attrs as $name => $value ) {
			$out .= ' ' . $name . '="' . esc_attr( $value ) . '"';
		}
		return '<div' . $out . '>' . self::body( $html, $label ) . "</div>\n";
	}
}
