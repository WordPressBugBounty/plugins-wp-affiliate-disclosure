<?php
/**
 * Generates per-preset baseline CSS + per-rule custom CSS.
 *
 * @package WP_Affiliate_Disclosure
 */

declare(strict_types=1);

namespace WPADC\Styling;

use WP_Query;
use WP_Post;

/**
 * Outputs <style id="wpadc-custom-styles"> on wp_head.
 */
final class CssGenerator {

	/**
	 * Cache key for 1.5+ (an array `{v, css}`). Not `wpadc_custom_css`: 1.4.x
	 * echoes whatever that key holds, so sharing it printed "Array" and lost
	 * the preset styles after a rollback (fix 8.7 rehearsal).
	 */
	const TRANSIENT_KEY = 'wpadc_custom_css_v2';

	/** The 1.4.x cache key (a plain CSS string). Cleared, never read. */
	const LEGACY_TRANSIENT_KEY = 'wpadc_custom_css';

	/**
	 * Hook output to wp_head + cache invalidation hooks.
	 */
	public function register(): void {
		add_action( 'wp_head', array( $this, 'output' ), 50 );
		add_action( 'save_post_wpadc', array( $this, 'invalidate' ) );
		add_action( 'before_delete_post', array( $this, 'invalidate' ) );
	}

	/**
	 * Invalidate cached CSS.
	 */
	public function invalidate( $post_id = 0 ): void {
		self::flush();
	}

	/**
	 * Delete the cached CSS, the 1.4.x key included, so a rollback to 1.4.x
	 * also rebuilds its CSS from the current rules.
	 */
	public static function flush(): void {
		delete_transient( self::TRANSIENT_KEY );
		delete_transient( self::LEGACY_TRANSIENT_KEY );
	}

	/**
	 * The complete preset + per-rule CSS, from the transient cache (built and
	 * cached on a miss). wp_head and the block editor share this one string
	 * (fix 04.6).
	 *
	 * @return string
	 */
	public function get_css(): string {
		$stamp  = self::cache_stamp();
		$cached = get_transient( self::TRANSIENT_KEY );
		// Entries from another plugin version or CSS format are rebuilt.
		if ( is_array( $cached ) && isset( $cached['v'], $cached['css'] ) && $stamp === $cached['v'] && is_string( $cached['css'] ) ) {
			return $cached['css'];
		}
		$css = $this->build_css();
		set_transient( self::TRANSIENT_KEY, array( 'v' => $stamp, 'css' => $css ), HOUR_IN_SECONDS * 12 );
		// A 1.4.x entry left from before the upgrade would be stale after a
		// rollback; drop it so 1.4.x rebuilds.
		delete_transient( self::LEGACY_TRANSIENT_KEY );
		return $css;
	}

	/**
	 * Cache stamp: plugin version plus CSS format revision (2 = margin in its
	 * own `:not(.alignwide):not(.alignfull)` rule, fix 04.4).
	 *
	 * @return string
	 */
	private static function cache_stamp(): string {
		return ( defined( 'WPADC_VERSION' ) ? (string) WPADC_VERSION : '' ) . ':2';
	}

	/**
	 * Output the <style> block.
	 */
	public function output(): void {
		$css = $this->get_css();

		if ( '' === $css ) {
			return;
		}

		echo '<style id="wpadc-custom-styles">' . $css . '</style>' . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped — CSS only, values sanitized.
	}

	/**
	 * Build the complete CSS string (baselines + per-rule + combo selectors).
	 *
	 * @return string
	 */
	public function build_css(): string {
		$out = '';

		// 1) Per-preset baselines (always emitted).
		foreach ( Presets::get_all() as $slug => $p ) {
			$out .= $this->preset_block( '.wpadc-disclosure.wpadc-preset-' . $slug, $p );
		}

		// Inline preset's wpautop margin reset.
		$out .= '.wpadc-disclosure.wpadc-preset-inline > p{margin:0;}';

		// 2) Per-rule custom styles (only for rules where appearance customization is enabled).
		$rules = $this->get_rules_with_style();
		foreach ( $rules as $rule ) {
			if ( 'on' !== get_post_meta( (int) $rule->ID, '_wpadc_customize_appearance', true ) ) {
				continue;
			}
			$style = self::extract_style_from_meta( (int) $rule->ID );
			if ( empty( $style ) ) {
				continue;
			}

			$preset = isset( $style['preset'] ) ? $style['preset'] : '';

			// If preset is 'custom' (or empty but other keys set), emit per-rule selector.
			if ( self::rule_has_own_style( $style ) ) {
				$out .= $this->preset_block( '.wpadc-disclosure.wpadc-rule-' . (int) $rule->ID, $style );
			}

			// Combo selector: rule + preset, so shortcode style="X" wins.
			if ( in_array( $preset, Presets::SLUGS, true ) ) {
				$preset_def = Presets::get( $preset );
				if ( $preset_def ) {
					$out .= $this->preset_block( '.wpadc-disclosure.wpadc-rule-' . (int) $rule->ID . '.wpadc-preset-' . $preset, $preset_def );
				}
			}
		}

		return $out;
	}

	/**
	 * Build the CSS for one selector from a style array.
	 *
	 * The margin goes into its own rule, scoped to elements without an
	 * alignment class, so a theme's `.alignwide` / `.alignfull` margins win on
	 * aligned blocks (fix 04.4). Legacy wrappers never carry those classes, so
	 * their computed styles are unchanged.
	 *
	 * @param string $selector CSS selector (one compound selector).
	 * @param array  $s        Style values.
	 * @return string
	 */
	private function preset_block( string $selector, array $s ): string {
		$out   = '';
		$rules = self::declarations( $s, false );
		if ( ! empty( $rules ) ) {
			$out .= $selector . '{' . implode( ';', $rules ) . ';}';
		}
		$margin = self::margin_declaration( $s );
		if ( '' !== $margin ) {
			$out .= $selector . ':not(.alignwide):not(.alignfull){' . $margin . ';}';
		}
		return $out;
	}

	/**
	 * CSS declarations (`property:value`, no trailing semicolons) for a style
	 * array: background, colour, border (`border:none` for style none or
	 * width 0), border radius, padding, optionally margin, then `extra_css`.
	 * Shared by the head CSS and the block's inline style.
	 *
	 * @param array $s           Style values (Presets::get() shape or rule style meta).
	 * @param bool  $with_margin Include the margin declaration.
	 * @return string[]
	 */
	public static function declarations( array $s, bool $with_margin = true ): array {
		$rules = array();

		if ( ! empty( $s['bg_color'] ) ) {
			$rules[] = 'background-color:' . $s['bg_color'];
		}
		if ( ! empty( $s['text_color'] ) ) {
			$rules[] = 'color:' . $s['text_color'];
		}

		$bs = isset( $s['border_style'] ) ? (string) $s['border_style'] : '';
		$bw = isset( $s['border_width'] ) ? (int) $s['border_width'] : 0;
		$bc = isset( $s['border_color'] ) ? (string) $s['border_color'] : '';

		if ( 'none' === $bs || 0 === $bw ) {
			$rules[] = 'border:none';
		} elseif ( $bs && $bw > 0 && $bc ) {
			$rules[] = 'border:' . $bw . 'px ' . $bs . ' ' . $bc;
		}

		if ( isset( $s['border_radius'] ) ) {
			$rules[] = 'border-radius:' . (int) $s['border_radius'] . 'px';
		}

		$py = isset( $s['padding_y'] ) ? (int) $s['padding_y'] : null;
		$px = isset( $s['padding_x'] ) ? (int) $s['padding_x'] : null;
		if ( null !== $py || null !== $px ) {
			$rules[] = 'padding:' . ( $py ?? 0 ) . 'px ' . ( $px ?? 0 ) . 'px';
		}

		if ( $with_margin ) {
			$margin = self::margin_declaration( $s );
			if ( '' !== $margin ) {
				$rules[] = $margin;
			}
		}

		if ( ! empty( $s['extra_css'] ) ) {
			$rules[] = rtrim( trim( (string) $s['extra_css'] ), ';' );
		}

		return $rules;
	}

	/**
	 * The `margin:Ypx Xpx` declaration, or '' when the style sets no margin.
	 *
	 * @param array $s Style values.
	 * @return string
	 */
	private static function margin_declaration( array $s ): string {
		$my = isset( $s['margin_y'] ) ? (int) $s['margin_y'] : null;
		$mx = isset( $s['margin_x'] ) ? (int) $s['margin_x'] : null;
		if ( null === $my && null === $mx ) {
			return '';
		}
		return 'margin:' . ( $my ?? 0 ) . 'px ' . ( $mx ?? 0 ) . 'px';
	}

	/**
	 * Whether any style key has a meaningful value.
	 *
	 * @param array $s Style array.
	 * @return bool
	 */
	private static function has_any_value( array $s ): bool {
		foreach ( array( 'bg_color', 'text_color', 'border_color', 'border_style', 'border_width', 'border_radius', 'padding_y', 'padding_x', 'margin_y', 'margin_x' ) as $k ) {
			if ( isset( $s[ $k ] ) && '' !== $s[ $k ] && 0 !== $s[ $k ] && '0' !== $s[ $k ] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a rule's style meta gets its own `.wpadc-rule-N` CSS: preset
	 * `custom`, or no preset but at least one style value.
	 *
	 * @param array $style Rule style (extract_style_from_meta()).
	 * @return bool
	 */
	private static function rule_has_own_style( array $style ): bool {
		$preset = isset( $style['preset'] ) ? (string) $style['preset'] : '';
		return Presets::CUSTOM === $preset || ( '' === $preset && self::has_any_value( $style ) );
	}

	/**
	 * Get all published wpadc rules.
	 *
	 * @return WP_Post[]
	 */
	private function get_rules_with_style(): array {
		$query = new WP_Query(
			array(
				'post_type'      => 'wpadc',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'no_found_rows'  => true,
			)
		);
		return is_array( $query->posts ) ? $query->posts : array();
	}

	/**
	 * Inline style for a built-in preset (used by the block render).
	 *
	 * @param string $slug Preset slug.
	 * @param array  $args { @type bool $margin Include the margin. Default true. }
	 * @return string `prop:value;` pairs ending in a semicolon, or ''.
	 */
	public static function inline_style_for_preset( string $slug, array $args = array() ): string {
		$preset = Presets::get( $slug );
		if ( ! $preset ) {
			return '';
		}
		return self::join( self::declarations( $preset, ! isset( $args['margin'] ) || (bool) $args['margin'] ) );
	}

	/**
	 * Inline style for a rule's own custom appearance: the same declarations
	 * the head CSS emits for `.wpadc-rule-N`, or '' when the rule has
	 * appearance customization off or no own style (fix 04.4).
	 *
	 * @param int   $rule_id Rule post ID.
	 * @param array $args    { @type bool $margin Include the margin. Default true. }
	 * @return string
	 */
	public static function inline_style_for_rule( int $rule_id, array $args = array() ): string {
		if ( $rule_id <= 0 || 'on' !== get_post_meta( $rule_id, '_wpadc_customize_appearance', true ) ) {
			return '';
		}
		$style = self::extract_style_from_meta( $rule_id );
		if ( ! self::rule_has_own_style( $style ) ) {
			return '';
		}
		return self::join( self::declarations( $style, ! isset( $args['margin'] ) || (bool) $args['margin'] ) );
	}

	/**
	 * @param string[] $declarations
	 * @return string
	 */
	private static function join( array $declarations ): string {
		return empty( $declarations ) ? '' : implode( ';', $declarations ) . ';';
	}

	/**
	 * Extract the style array for a rule from post meta.
	 *
	 * @param int $rule_id Rule post id.
	 * @return array
	 */
	private static function extract_style_from_meta( int $rule_id ): array {
		return array(
			'preset'        => (string) get_post_meta( $rule_id, '_wpadc_style_preset', true ),
			'bg_color'      => (string) get_post_meta( $rule_id, '_wpadc_style_bg_color', true ),
			'text_color'    => (string) get_post_meta( $rule_id, '_wpadc_style_text_color', true ),
			'border_color'  => (string) get_post_meta( $rule_id, '_wpadc_style_border_color', true ),
			'border_style'  => (string) get_post_meta( $rule_id, '_wpadc_style_border_style', true ),
			'border_width'  => (int) get_post_meta( $rule_id, '_wpadc_style_border_width', true ),
			'border_radius' => (int) get_post_meta( $rule_id, '_wpadc_style_border_radius', true ),
			'padding_y'     => (int) get_post_meta( $rule_id, '_wpadc_style_padding_y', true ),
			'padding_x'     => (int) get_post_meta( $rule_id, '_wpadc_style_padding_x', true ),
			'margin_y'      => (int) get_post_meta( $rule_id, '_wpadc_style_margin_y', true ),
			'margin_x'      => (int) get_post_meta( $rule_id, '_wpadc_style_margin_x', true ),
		);
	}
}
