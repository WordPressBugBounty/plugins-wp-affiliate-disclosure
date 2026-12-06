<?php
/**
 * Built-in style presets for v1.4.
 *
 * @package WP_Affiliate_Disclosure
 */

declare(strict_types=1);

namespace WPADC\Styling;

defined( 'ABSPATH' ) || exit;

/**
 * Returns shipped style preset definitions.
 */
final class Presets {

	/**
	 * Built-in preset slugs, in display order. Single source of truth for the
	 * slug list (fix 04.2): get_all() is keyed by exactly these, and PostMeta,
	 * Schema and the editor data read them.
	 */
	const SLUGS = array( 'minimal', 'boxed', 'banner', 'inline' );

	/** Pseudo-preset: "use the rule's own custom style" (not a built-in). */
	const CUSTOM = 'custom';

	/**
	 * Match theme (ENG-13): stored slug of the preset that prints its class
	 * and leaves every visual to the theme. Not in SLUGS: SLUGS feeds the
	 * PostMeta enum, Schema and the editor data (the enum change is ED-34).
	 */
	const MATCH = 'match';

	/**
	 * UI names (the `wpadc_site_style` option, ENG-14) to the stored slugs
	 * (rule meta, ENG-13): Soft -> boxed, Outline -> minimal, Banner,
	 * Inline, Match theme -> match.
	 */
	const UI_TO_SLUG = array(
		'soft'    => 'boxed',
		'outline' => 'minimal',
		'banner'  => 'banner',
		'inline'  => 'inline',
		'match'   => 'match',
	);

	/**
	 * All shipped presets keyed by slug.
	 *
	 * Values mirror spec 01 § Presets exactly.
	 *
	 * @return array
	 */
	public static function get_all(): array {
		return array(
			'minimal' => array(
				'label'         => __( 'Minimal', 'wp-affiliate-disclosure' ),
				'bg_color'      => '#f9f9f9',
				'text_color'    => '#555555',
				'border_color'  => '#e0e0e0',
				'border_style'  => 'solid',
				'border_width'  => 1,
				'border_radius' => 4,
				'padding_y'     => 12,
				'padding_x'     => 12,
				'margin_y'      => 16,
				'margin_x'      => 0,
			),
			'boxed' => array(
				'label'         => __( 'Boxed', 'wp-affiliate-disclosure' ),
				'bg_color'      => '#ffffff',
				'text_color'    => '#333333',
				'border_color'  => '#cccccc',
				'border_style'  => 'solid',
				'border_width'  => 2,
				'border_radius' => 8,
				'padding_y'     => 20,
				'padding_x'     => 20,
				'margin_y'      => 24,
				'margin_x'      => 0,
			),
			'banner' => array(
				'label'         => __( 'Banner', 'wp-affiliate-disclosure' ),
				'bg_color'      => '#1a73e8',
				'text_color'    => '#ffffff',
				'border_color'  => '',
				'border_style'  => 'none',
				'border_width'  => 0,
				'border_radius' => 6,
				'padding_y'     => 16,
				'padding_x'     => 20,
				'margin_y'      => 24,
				'margin_x'      => 0,
			),
			'inline' => array(
				'label'         => __( 'Inline', 'wp-affiliate-disclosure' ),
				'bg_color'      => 'transparent',
				'text_color'    => '#666666',
				'border_color'  => '',
				'border_style'  => 'none',
				'border_width'  => 0,
				'border_radius' => 0,
				'padding_y'     => 0,
				'padding_x'     => 0,
				'margin_y'      => 12,
				'margin_x'      => 0,
				'extra_css'     => 'font-style: italic; font-size: 0.9em;',
			),
		);
	}

	/**
	 * The look of each preset in the accessible markup (03 preset table),
	 * keyed by the accessible class slug (`wpadc-preset-<key>`): `soft`,
	 * `outline`, `banner`, `inline`, `match`. The shared CSS in
	 * assets/sass/core.scss prints these as `--wpadc-*` custom properties;
	 * PresetContrastTest keeps the two in step and gates the ratios (FE-12).
	 *
	 * `boundary` says what draws the 1.4.11 boundary: `line` (the border),
	 * `fill` (the fill, Banner), `mix` (the ink mixed into the page,
	 * `mix` percent, Match theme) or `none` (Inline, OPEN-5). `inherit` and
	 * `transparent` are values, not colours: the CSS leaves `inherit` unset.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function accessible_tokens(): array {
		return array(
			'soft'    => array(
				'bg'       => '#eef3fc',
				'ink'      => '#17213a',
				'line'     => '#7b8fbf',
				'link'     => 'inherit',
				'boundary' => 'line',
			),
			'outline' => array(
				'bg'       => 'transparent',
				'ink'      => 'inherit',
				'line'     => '#858e9e',
				'link'     => 'inherit',
				'boundary' => 'line',
			),
			'banner'  => array(
				'bg'       => '#2c5fd6',
				'ink'      => '#ffffff',
				'line'     => 'transparent',
				'link'     => 'inherit',
				'boundary' => 'fill',
			),
			'inline'  => array(
				'bg'       => 'transparent',
				'ink'      => 'inherit',
				'line'     => 'none',
				'link'     => 'inherit',
				'boundary' => 'none',
			),
			'match'   => array(
				'bg'       => 'color-mix(in srgb, currentColor 6%, transparent)',
				'ink'      => 'inherit',
				'line'     => 'color-mix(in srgb, currentColor 50%, transparent)',
				'link'     => 'inherit',
				'boundary' => 'mix',
				'mix'      => 50,
			),
		);
	}

	/**
	 * Get a preset by slug.
	 *
	 * @param string $slug Preset slug.
	 * @return array|null
	 */
	public static function get( string $slug ): ?array {
		$all = self::get_all();
		return $all[ $slug ] ?? null;
	}

	/**
	 * The stored slug for a UI name, or null for an unknown name.
	 *
	 * @param string $ui UI name (`soft`, `outline`, `banner`, `inline`, `match`).
	 * @return string|null
	 */
	public static function slug_for_ui( string $ui ): ?string {
		return self::UI_TO_SLUG[ $ui ] ?? null;
	}

	/**
	 * The legacy-markup wrapper class for a stored slug (ENG-15):
	 * `wpadc-preset-<slug>` for the four built-ins and `match`; '' for No
	 * style, `custom` (rendered from the rule's own CSS) and unknown values.
	 *
	 * @param string $slug Stored slug.
	 * @return string
	 */
	public static function legacy_class( string $slug ): string {
		if ( in_array( $slug, self::SLUGS, true ) || self::MATCH === $slug ) {
			return 'wpadc-preset-' . $slug;
		}
		return '';
	}
}
