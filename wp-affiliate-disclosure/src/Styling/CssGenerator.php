<?php
/**
 * Generates per-preset baseline CSS + per-rule custom CSS.
 *
 * @package WP_Affiliate_Disclosure
 */

declare(strict_types=1);

namespace WPADC\Styling;

defined( 'ABSPATH' ) || exit;

use WP_Query;
use WP_Post;
use WPADC\Disclosure\AccessibleView;
use WPADC\Disclosure\Markup;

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

	/** Border styles CSS may print (as wpadcb_sanitize_meta_values() stores them). */
	const BORDER_STYLES = array( 'solid', 'dashed', 'dotted', 'none' );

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
		$inline = $this->get_inline_css();
		if ( Markup::is_accessible() ) {
			// Admin previews and the editor have no front-end stylesheet: with
			// the accessible markup they also need the shared preset CSS the
			// front end loads as a file (FE-9, FE-19).
			// Anything still drawn with the 1.5 classes (no data-wpadc-source)
			// keeps its look, out of the way of the accessible markup whose
			// classes (`banner`, `inline`) are the same. The block canvas
			// carries data-wpadc-source and the accessible class names.
			$legacy = str_replace( '.wpadc-disclosure.wpadc-', '.wpadc-disclosure:not([data-wpadc-source]).wpadc-', $this->build_legacy_css() );
			return self::shared_css() . $inline . $legacy;
		}
		return $inline;
	}

	/**
	 * CSS for the admin app's previews, which load no front-end stylesheet:
	 * get_css() plus, in the 1.5 markup, that stylesheet too, so the one rule
	 * it adds to the 1.5 markup (FE-13, Match theme) reaches the specimens.
	 * (get_css() itself must stay equal to the head CSS for the editor.)
	 *
	 * @return string
	 */
	public function preview_css(): string {
		$css = $this->get_css();
		return Markup::is_accessible() ? $css : self::shared_css() . $css;
	}

	/**
	 * The plugin's own inline CSS block, from the transient cache: what wp_head
	 * prints. In the accessible markup this is the custom-property block only
	 * (FE-10); the preset rules are the front-end stylesheet.
	 *
	 * @return string
	 */
	public function get_inline_css(): string {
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
	 * own `:not(.alignwide):not(.alignfull)` rule, fix 04.4; 3 = site colours
	 * scoped to `.wpadc-disclosure.wpadc-style-site`). With the
	 * accessible markup on, the CSS is the custom-property block (FE-10): the
	 * stamp adds `a` and a hash of the site colours, so turning the markup on
	 * or off, or changing a site colour, rebuilds it.
	 *
	 * @return string
	 */
	private static function cache_stamp(): string {
		$stamp = ( defined( 'WPADC_VERSION' ) ? (string) WPADC_VERSION : '' ) . ':3';
		if ( Markup::is_accessible() ) {
			$stamp .= ':a:' . md5( (string) wp_json_encode( SiteStyle::get()['colors'] ) );
		}
		return $stamp;
	}

	/**
	 * The front-end stylesheet (built from assets/sass/core.scss, else the
	 * checked-in fallback), for previews that do not enqueue it.
	 *
	 * @return string
	 */
	private static function shared_css(): string {
		foreach ( array( 'build/frontend/style.css', 'assets/css/core.css' ) as $file ) {
			$path = WPADC_PATH . $file;
			if ( is_readable( $path ) ) {
				$css = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local plugin file.
				if ( is_string( $css ) && '' !== $css ) {
					return $css;
				}
			}
		}
		return '';
	}

	/**
	 * Output the <style> block.
	 */
	public function output(): void {
		$css = $this->get_inline_css();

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
		if ( Markup::is_accessible() ) {
			return $this->build_accessible_css();
		}
		return $this->build_legacy_css();
	}

	/**
	 * The 1.5 CSS: per-preset baselines, per-rule styles and combo selectors.
	 *
	 * @return string
	 */
	private function build_legacy_css(): string {
		$out = '';

		// 1) Per-preset baselines (always emitted).
		foreach ( Presets::get_all() as $slug => $p ) {
			$out .= self::preset_block( '.wpadc-disclosure.wpadc-preset-' . $slug, $p );
		}

		// Inline preset's wpautop margin reset.
		$out .= '.wpadc-disclosure.wpadc-preset-inline > p{margin:0;}';

		// 2) Per-rule custom styles (only for rules where appearance customization is enabled).
		$rules = $this->get_rules_with_style();
		foreach ( $rules as $rule ) {
			if ( 'on' !== get_post_meta( (int) $rule->ID, '_wpadc_customize_appearance', true ) ) {
				continue;
			}
			$out .= self::legacy_rule_css( self::extract_style_from_meta( (int) $rule->ID ), 'wpadc-rule-' . (int) $rule->ID );
		}

		return $out;
	}

	/**
	 * The 1.5 CSS of one rule whose appearance customization is on: its own
	 * block when it has an own style (preset `custom`, or no preset and a
	 * style value), then the rule + preset combo selector for a built-in
	 * preset, so a shortcode style="X" wins.
	 *
	 * @param array  $style      Rule style (extract_style_from_meta() shape).
	 * @param string $rule_class The rule's class, without the dot (`wpadc-rule-12`).
	 * @return string
	 */
	private static function legacy_rule_css( array $style, string $rule_class ): string {
		$out    = '';
		$preset = isset( $style['preset'] ) ? $style['preset'] : '';

		// If preset is 'custom' (or empty but other keys set), emit per-rule selector.
		if ( self::rule_has_own_style( $style ) ) {
			$out .= self::preset_block( '.wpadc-disclosure.' . $rule_class, $style );
		}

		// Combo selector: rule + preset, so shortcode style="X" wins.
		if ( in_array( $preset, Presets::SLUGS, true ) ) {
			$preset_def = Presets::get( $preset );
			if ( $preset_def ) {
				$out .= self::preset_block( '.wpadc-disclosure.' . $rule_class . '.wpadc-preset-' . $preset, $preset_def );
			}
		}

		return $out;
	}

	/**
	 * The CSS the front end prints for one rule with this style, in the
	 * markup the site uses (API-7 `preview_css`): with the accessible markup
	 * the rule's own colours as custom properties on the rule class, else the
	 * 1.5 per-rule block and combo selector. '' in site mode or with
	 * appearance customization off. The same code as the head CSS, so the
	 * rule editor preview shows what the front end will.
	 *
	 * @param array  $style      Rule style: extract_style_from_meta() keys plus
	 *                           `mode` (`site`|`own`) and `customize_appearance`
	 *                           (`on` or anything else). Values are used as given:
	 *                           sanitize them first.
	 * @param string $rule_class Class the rendered disclosure carries, without the dot.
	 * @return string
	 */
	public static function rule_css( array $style, string $rule_class ): string {
		$rule_class = sanitize_html_class( $rule_class );
		if ( '' === $rule_class
			|| ( isset( $style['mode'] ) && StyleResolver::MODE_SITE === $style['mode'] )
			|| ! isset( $style['customize_appearance'] ) || 'on' !== $style['customize_appearance'] ) {
			return '';
		}
		$style = array_merge( self::empty_style(), $style );
		unset( $style['mode'], $style['customize_appearance'], $style['extra_css'] );
		if ( Markup::is_accessible() ) {
			$own = self::own_colors_for_style( $style );
			return '' === $own ? '' : '.' . $rule_class . '{' . $own . '}';
		}
		return self::legacy_rule_css( $style, $rule_class );
	}

	/**
	 * The CSS block for the accessible markup (FE-10): custom properties
	 * only. The preset look itself is the shared static CSS (assets/sass/
	 * core.scss, FE-9) reading these properties, so none of the 1.5 preset
	 * rules print here: `wpadc-preset-banner` and `-inline` are class names
	 * the 1.5 rules also match and would out-rank it.
	 *
	 * Site colours (`wpadc_site_style.colors`) go on
	 * `.wpadc-disclosure.wpadc-style-site`, the disclosures that follow the
	 * site style (AccessibleView::SITE_STYLE_CLASS), so they never recolour a
	 * rule with its own style or a per-post preset (WE-10); the preset tokens
	 * are `:where()` rules, so these still win over them. A rule's own colours
	 * go on `.wpadc-rule-<id>`. Never an element `style` attribute.
	 *
	 * @return string
	 */
	private function build_accessible_css(): string {
		$out = '';

		$site = self::custom_properties( SiteStyle::get()['colors'] );
		if ( '' !== $site ) {
			$out .= '.wpadc-disclosure.' . AccessibleView::SITE_STYLE_CLASS . '{' . $site . '}';
		}

		foreach ( $this->get_rules_with_style() as $rule ) {
			$own = self::own_colors( (int) $rule->ID );
			if ( '' !== $own ) {
				$out .= '.wpadc-rule-' . (int) $rule->ID . '{' . $own . '}';
			}
		}

		return $out;
	}

	/**
	 * `--wpadc-<token>:<colour>;` pairs for the non-empty colours, in the
	 * order bg, ink, line, link. Each value goes through ColorSanitizer.
	 *
	 * @param array<string,string> $colors Token => colour.
	 * @return string
	 */
	private static function custom_properties( array $colors ): string {
		$out = '';
		foreach ( array( 'bg', 'ink', 'line', 'link' ) as $token ) {
			$value = isset( $colors[ $token ] ) ? ColorSanitizer::sanitize( $colors[ $token ] ) : '';
			if ( '' !== $value ) {
				$out .= '--wpadc-' . $token . ':' . $value . ';';
			}
		}
		return $out;
	}

	/**
	 * A rule's own colours as custom properties, or '' when it has none: the
	 * rule has appearance customization on, is not in site mode, and a colour
	 * is set that the author chose. With a built-in preset the stored colours
	 * can be a copy of that preset's 1.5 values, so a colour equal to the 1.5
	 * preset colour is not an own colour.
	 *
	 * @param int $rule_id Rule post ID.
	 * @return string
	 */
	private static function own_colors( int $rule_id ): string {
		if ( 'on' !== get_post_meta( $rule_id, '_wpadc_customize_appearance', true ) || StyleResolver::MODE_SITE === StyleResolver::mode( $rule_id ) ) {
			return '';
		}
		return self::own_colors_for_style( self::extract_style_from_meta( $rule_id ) );
	}

	/**
	 * The own colours of a style array as custom properties (see
	 * own_colors(); the caller has checked customization and mode).
	 *
	 * @param array $style Rule style (extract_style_from_meta() shape).
	 * @return string
	 */
	private static function own_colors_for_style( array $style ): string {
		$preset = Presets::get( (string) $style['preset'] );

		$colors = array();
		foreach ( array(
			'bg'   => 'bg_color',
			'ink'  => 'text_color',
			'line' => 'border_color',
		) as $token => $key ) {
			$value = ColorSanitizer::sanitize( $style[ $key ] );
			if ( '' === $value ) {
				continue;
			}
			if ( $preset && isset( $preset[ $key ] ) && 0 === strcasecmp( (string) $preset[ $key ], $value ) ) {
				continue;
			}
			$colors[ $token ] = $value;
		}
		return self::custom_properties( $colors );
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
	private static function preset_block( string $selector, array $s ): string {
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

		// Colours and the border style are checked again here, whatever the
		// source, so a stored value can never end the <style> block or add a
		// declaration. Clean values pass unchanged.
		$bg = isset( $s['bg_color'] ) ? ColorSanitizer::sanitize( $s['bg_color'] ) : '';
		$fg = isset( $s['text_color'] ) ? ColorSanitizer::sanitize( $s['text_color'] ) : '';
		if ( '' !== $bg ) {
			$rules[] = 'background-color:' . $bg;
		}
		if ( '' !== $fg ) {
			$rules[] = 'color:' . $fg;
		}

		$bs = isset( $s['border_style'] ) ? self::border_style( $s['border_style'] ) : '';
		$bw = isset( $s['border_width'] ) ? (int) $s['border_width'] : 0;
		$bc = isset( $s['border_color'] ) ? ColorSanitizer::sanitize( $s['border_color'] ) : '';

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
	 * A border style from the allowed list (`solid`, `dashed`, `dotted`,
	 * `none`), or '' for anything else.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	private static function border_style( $value ): string {
		return is_string( $value ) && in_array( $value, self::BORDER_STYLES, true ) ? $value : '';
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
	 * A rule's stored style in the shape rule_css() takes: its style meta
	 * plus `mode` (StyleResolver::mode()) and `customize_appearance`.
	 *
	 * @param int $rule_id Rule post ID.
	 * @return array
	 */
	public static function rule_style( int $rule_id ): array {
		$style                         = self::extract_style_from_meta( $rule_id );
		$style['mode']                 = StyleResolver::mode( $rule_id );
		$style['customize_appearance'] = (string) get_post_meta( $rule_id, '_wpadc_customize_appearance', true );
		return $style;
	}

	/**
	 * The style array of a rule with no style meta (extract_style_from_meta() keys).
	 *
	 * @return array
	 */
	private static function empty_style(): array {
		return array(
			'preset'        => '',
			'bg_color'      => '',
			'text_color'    => '',
			'border_color'  => '',
			'border_style'  => '',
			'border_width'  => 0,
			'border_radius' => 0,
			'padding_y'     => 0,
			'padding_x'     => 0,
			'margin_y'      => 0,
			'margin_x'      => 0,
		);
	}

	/**
	 * Extract the style array for a rule from post meta.
	 *
	 * @param int $rule_id Rule post id.
	 * @return array
	 */
	private static function extract_style_from_meta( int $rule_id ): array {
		// Colours and border style re-validated at read: meta written outside
		// the plugin's writers (WXR import) is not trusted (security review S1).
		return array(
			'preset'        => (string) get_post_meta( $rule_id, '_wpadc_style_preset', true ),
			'bg_color'      => ColorSanitizer::sanitize( get_post_meta( $rule_id, '_wpadc_style_bg_color', true ) ),
			'text_color'    => ColorSanitizer::sanitize( get_post_meta( $rule_id, '_wpadc_style_text_color', true ) ),
			'border_color'  => ColorSanitizer::sanitize( get_post_meta( $rule_id, '_wpadc_style_border_color', true ) ),
			'border_style'  => self::border_style( get_post_meta( $rule_id, '_wpadc_style_border_style', true ) ),
			'border_width'  => (int) get_post_meta( $rule_id, '_wpadc_style_border_width', true ),
			'border_radius' => (int) get_post_meta( $rule_id, '_wpadc_style_border_radius', true ),
			'padding_y'     => (int) get_post_meta( $rule_id, '_wpadc_style_padding_y', true ),
			'padding_x'     => (int) get_post_meta( $rule_id, '_wpadc_style_padding_x', true ),
			'margin_y'      => (int) get_post_meta( $rule_id, '_wpadc_style_margin_y', true ),
			'margin_x'      => (int) get_post_meta( $rule_id, '_wpadc_style_margin_x', true ),
		);
	}
}
