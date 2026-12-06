<?php
/**
 * Server validation and free-tier field limits for rule writes (ENG-5, ENG-6).
 *
 * @package WP_Affiliate_Disclosure
 */

declare(strict_types=1);

namespace WPADC\Disclosure;

defined( 'ABSPATH' ) || exit;

use WPADC\Compat\Tier;
use WPADC\Styling\ColorSanitizer;
use WPADC\Styling\StyleResolver;

/**
 * Validates a REST rule body against the stored rule.
 *
 * Both checks return a field-keyed map (API-14). Field names: `title`,
 * `statement`, `placement`, `post_types`, `condition_targets`,
 * `advanced_filter_targets`, `style`; plus `condition`, `advanced_filter`,
 * `priority`, `status`, `label`, `template_id`, `template_variant` for values
 * outside their enums.
 */
final class RuleValidator {

	/** Own-style presets a rule may choose (stored slugs, ENG-13). */
	const PRESETS = array( 'minimal', 'boxed', 'banner', 'inline', 'match' );

	/** Zero-width characters ignored by the blank-text check. */
	const BLANK_PATTERN = '/[\s\x{00A0}\x{200B}\x{200C}\x{200D}\x{FEFF}]+/u';

	/**
	 * ENG-5 validation.
	 *
	 * A create (`$stored` null) or a write that results in `publish` checks the
	 * whole merged rule (stored values, or the defaults for a new rule, plus
	 * the body). Any other update checks only the fields the body sends,
	 * evaluated against the merged rule. `style` is checked only when the body
	 * sends it.
	 *
	 * @param array      $body         Request body.
	 * @param array|null $stored       RuleStore::values() of the rule, null for a new rule.
	 * @param bool       $will_publish Whether the rule is Live after the write.
	 * @return array Field => message.
	 */
	public static function validate( array $body, ?array $stored, bool $will_publish ): array {
		$full   = $will_publish || null === $stored;
		$rule   = self::merge( $body, $stored );
		$errors = array();

		$check = static function ( array $keys ) use ( $full, $body ): bool {
			if ( $full ) {
				return true;
			}
			foreach ( $keys as $key ) {
				if ( array_key_exists( $key, $body ) ) {
					return true;
				}
			}
			return false;
		};

		if ( $check( array( 'title' ) ) ) {
			$title = $rule['title'];
			if ( ! is_string( $title ) || '' === trim( sanitize_text_field( $title ) ) ) {
				$errors['title'] = __( 'Enter a rule name.', 'wp-affiliate-disclosure' );
			}
		}

		if ( $check( array( 'statement' ) ) ) {
			if ( ! is_string( $rule['statement'] ) || self::is_blank_text( $rule['statement'] ) ) {
				$errors['statement'] = __( 'Enter the disclosure text readers will see.', 'wp-affiliate-disclosure' );
			}
		}

		if ( $check( array( 'placement' ) ) ) {
			$message = self::placement_error( $rule['placement'], $stored );
			if ( '' !== $message ) {
				$errors['placement'] = $message;
			}
		}

		if ( $check( array( 'post_types' ) ) ) {
			$types = $rule['post_types'];
			$valid = is_array( $types ) && ! empty( $types );
			if ( $valid ) {
				foreach ( $types as $type ) {
					if ( ! is_string( $type ) || '' === sanitize_key( $type ) ) {
						$valid = false;
						break;
					}
				}
			}
			if ( ! $valid ) {
				$errors['post_types'] = __( 'Pick a post type.', 'wp-affiliate-disclosure' );
			}
		}

		if ( array_key_exists( 'condition', $body ) && ! in_array( $body['condition'], array( 'none', 'ids', 'taxonomy' ), true ) ) {
			$errors['condition'] = __( 'condition must be one of: none, ids, taxonomy.', 'wp-affiliate-disclosure' );
		} elseif ( $check( array( 'condition', 'condition_targets' ) ) ) {
			if ( 'ids' === $rule['condition'] && ! self::has_targets( $rule['condition_targets'] ) ) {
				$errors['condition_targets'] = __( 'Pick at least one post, or choose All posts.', 'wp-affiliate-disclosure' );
			} elseif ( 'taxonomy' === $rule['condition'] && ! self::has_targets( $rule['condition_targets'] ) ) {
				$errors['condition_targets'] = __( 'Pick at least one category or tag, or choose All posts.', 'wp-affiliate-disclosure' );
			}
		}

		if ( array_key_exists( 'advanced_filter', $body ) && ! in_array( $body['advanced_filter'], array( 'none', 'exclude_ids', 'exclude_taxonomy' ), true ) ) {
			$errors['advanced_filter'] = __( 'advanced_filter must be one of: none, exclude_ids, exclude_taxonomy.', 'wp-affiliate-disclosure' );
		} elseif ( $check( array( 'advanced_filter', 'advanced_filter_targets' ) ) ) {
			if ( 'exclude_ids' === $rule['advanced_filter'] && ! self::has_targets( $rule['advanced_filter_targets'] ) ) {
				$errors['advanced_filter_targets'] = __( 'Pick the posts to skip, or remove the exception.', 'wp-affiliate-disclosure' );
			} elseif ( 'exclude_taxonomy' === $rule['advanced_filter'] && ! self::has_targets( $rule['advanced_filter_targets'] ) ) {
				$errors['advanced_filter_targets'] = __( 'Pick the categories or tags to skip, or remove the exception.', 'wp-affiliate-disclosure' );
			}
		}

		if ( array_key_exists( 'style', $body ) ) {
			$message = self::style_error( $body['style'], $stored );
			if ( '' !== $message ) {
				$errors['style'] = $message;
			}
		}

		return array_merge( $errors, self::other_errors( $body ) );
	}

	/**
	 * ENG-6 free-tier field limits on the merged rule (stored values plus the
	 * body), so a premium value already stored blocks the save too (APP-58,
	 * APP-64). The caller applies them only when Tier::is_premium() is false.
	 *
	 * @param array      $body   Request body.
	 * @param array|null $stored RuleStore::values(), null for a new rule.
	 * @return array Field => message.
	 */
	public static function premium_violations( array $body, ?array $stored ): array {
		$rule       = self::merge( $body, $stored );
		$violations = array();

		if ( is_array( $rule['placement'] ) ) {
			$locked = array();
			foreach ( $rule['placement'] as $placement ) {
				if ( Tier::is_premium_placement( $placement ) && ! in_array( $placement, $locked, true ) ) {
					$locked[] = $placement;
				}
			}
			if ( $locked ) {
				$violations['placement'] = sprintf(
					/* translators: %s: a placement name, for example "After paragraph 2". */
					_n(
						'%s is a Premium placement. Choose Before or After the content to save on the free plan.',
						'%s are Premium placements. Choose Before or After the content to save on the free plan.',
						count( $locked ),
						'wp-affiliate-disclosure'
					),
					self::join( array_map( array( self::class, 'placement_label' ), $locked ) )
				);
			}
		}

		if ( is_array( $rule['post_types'] ) && count( array_unique( $rule['post_types'], SORT_REGULAR ) ) > 1 ) {
			$violations['post_types'] = __( 'Free plan: one post type per rule.', 'wp-affiliate-disclosure' );
		}

		if ( ! in_array( $rule['advanced_filter'], array( '', 'none', null ), true ) ) {
			$violations['advanced_filter_targets'] = __( 'Exceptions: skipping posts, categories or tags is a Premium setting. Remove the exception to save on the free plan.', 'wp-affiliate-disclosure' );
		}

		return $violations;
	}

	/**
	 * Whether rule text is blank once tags, entities, whitespace (including
	 * `&nbsp;`) and zero-width characters are removed.
	 *
	 * @param string $text Rule text.
	 * @return bool
	 */
	public static function is_blank_text( string $text ): bool {
		$plain = wp_strip_all_tags( RuleStore::kses_statement( $text ) );
		$plain = html_entity_decode( $plain, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$plain = (string) preg_replace( self::BLANK_PATTERN, '', $plain );
		return '' === $plain;
	}

	/**
	 * The rule as the write would leave it, in REST field names.
	 *
	 * @param array      $body   Request body.
	 * @param array|null $stored RuleStore::values(), null for a new rule (defaults).
	 * @return array
	 */
	public static function merge( array $body, ?array $stored ): array {
		$base = null === $stored ? array_merge( RuleStore::defaults(), array( 'title' => '' ) ) : $stored;

		$condition = array_key_exists( 'condition', $body ) ? $body['condition'] : (string) ( $base['condition'] ?? 'none' );
		$filter    = array_key_exists( 'advanced_filter', $body ) ? $body['advanced_filter'] : (string) ( $base['advanced_filter'] ?? 'none' );

		if ( array_key_exists( 'condition_targets', $body ) ) {
			$targets = $body['condition_targets'];
		} elseif ( 'ids' === $condition ) {
			$targets = self::csv( $base['ids'] ?? '' );
		} elseif ( 'taxonomy' === $condition ) {
			$targets = self::csv( $base['taxonomies'] ?? '' );
		} else {
			$targets = array();
		}

		if ( array_key_exists( 'advanced_filter_targets', $body ) ) {
			$excludes = $body['advanced_filter_targets'];
		} elseif ( 'exclude_ids' === $filter ) {
			$excludes = self::csv( $base['excludes_ids'] ?? '' );
		} elseif ( 'exclude_taxonomy' === $filter ) {
			$excludes = self::csv( $base['exclude_taxonomies'] ?? '' );
		} else {
			$excludes = array();
		}

		return array(
			'title'                   => array_key_exists( 'title', $body ) ? $body['title'] : (string) ( $base['title'] ?? '' ),
			'statement'               => array_key_exists( 'statement', $body ) ? $body['statement'] : (string) ( $base['disclosure_statement'] ?? '' ),
			'placement'               => array_key_exists( 'placement', $body ) ? $body['placement'] : self::csv( $base['statement_position'] ?? '' ),
			'post_types'              => array_key_exists( 'post_types', $body ) ? $body['post_types'] : self::csv( $base['post_type'] ?? '' ),
			'condition'               => $condition,
			'condition_targets'       => $targets,
			'advanced_filter'         => $filter,
			'advanced_filter_targets' => $excludes,
		);
	}

	/**
	 * Placement error message, or ''.
	 *
	 * @param mixed      $placements Merged placement value.
	 * @param array|null $stored     Stored values.
	 * @return string
	 */
	private static function placement_error( $placements, ?array $stored ): string {
		if ( ! is_array( $placements ) || empty( $placements ) ) {
			return __( 'Pick at least one placement. A rule with no placement can\'t be saved.', 'wp-affiliate-disclosure' );
		}

		$stored_widget = null !== $stored && in_array( 'widget', self::csv( $stored['statement_position'] ?? '' ), true );

		foreach ( $placements as $placement ) {
			if ( ! is_string( $placement ) || ! in_array( $placement, Rule::PLACEMENTS, true ) ) {
				return __( 'Pick placements from the list.', 'wp-affiliate-disclosure' );
			}
			if ( 'widget' === $placement && ! $stored_widget ) {
				return __( 'Widget is no longer a placement. Add the disclosure block to a widget area instead.', 'wp-affiliate-disclosure' );
			}
		}
		return '';
	}

	/**
	 * Style error message, or ''.
	 *
	 * Mode `own` needs a known preset: one of PRESETS, `''` (No style) on an
	 * upgraded site, `custom` only when the rule already stores it. The preset
	 * is checked when the body sets the mode or the preset; a body with
	 * colours only is not asked for one.
	 *
	 * @param mixed      $style  Body `style`.
	 * @param array|null $stored Stored values.
	 * @return string
	 */
	private static function style_error( $style, ?array $stored ): string {
		$pick = __( 'Pick a style, or use the site style.', 'wp-affiliate-disclosure' );

		if ( ! is_array( $style ) ) {
			return $pick;
		}

		$stored_mode = null === $stored ? '' : (string) ( $stored['style_mode'] ?? '' );
		if ( array_key_exists( 'mode', $style ) ) {
			if ( ! in_array( $style['mode'], array( StyleResolver::MODE_SITE, StyleResolver::MODE_OWN ), true ) ) {
				return $pick;
			}
			$mode = $style['mode'];
		} else {
			$mode = StyleResolver::MODE_SITE === $stored_mode ? StyleResolver::MODE_SITE : StyleResolver::MODE_OWN;
		}

		if ( StyleResolver::MODE_OWN === $mode && ( array_key_exists( 'mode', $style ) || array_key_exists( 'preset', $style ) ) ) {
			$stored_preset = null === $stored ? '' : (string) ( $stored['style_preset'] ?? '' );
			$preset        = array_key_exists( 'preset', $style ) ? $style['preset'] : $stored_preset;

			$allowed = self::PRESETS;
			if ( 'upgrade' === get_option( 'wpadc_install_type', 'fresh' ) ) {
				$allowed[] = '';
			}
			if ( 'custom' === $stored_preset ) {
				$allowed[] = 'custom';
			}
			if ( ! in_array( $preset, $allowed, true ) ) {
				return $pick;
			}
		}

		if ( isset( $style['bg_color'] ) && '' !== $style['bg_color'] && '' === ColorSanitizer::sanitize( $style['bg_color'] ) ) {
			return __( "Invalid color. Expected hex color (e.g., #ff0000) or the literal token 'transparent'.", 'wp-affiliate-disclosure' );
		}
		foreach ( array( 'text_color', 'border_color' ) as $key ) {
			if ( isset( $style[ $key ] ) && '' !== $style[ $key ] && ! is_string( sanitize_hex_color( (string) $style[ $key ] ) ) ) {
				return __( 'Invalid hex color.', 'wp-affiliate-disclosure' );
			}
		}
		if ( isset( $style['border_style'] ) && '' !== $style['border_style'] && ! in_array( $style['border_style'], array( 'solid', 'dashed', 'dotted', 'none' ), true ) ) {
			return __( 'Invalid border style.', 'wp-affiliate-disclosure' );
		}

		return '';
	}

	/**
	 * Enum checks for the fields outside the API-14 list (as in 1.5).
	 *
	 * @param array $body Request body.
	 * @return array Field => message.
	 */
	private static function other_errors( array $body ): array {
		$errors = array();

		if ( isset( $body['priority'] ) && ( ! is_numeric( $body['priority'] ) || (int) $body['priority'] < 1 ) ) {
			$errors['priority'] = __( 'priority must be a positive integer.', 'wp-affiliate-disclosure' );
		}
		if ( isset( $body['status'] ) && ! in_array( $body['status'], array( 'publish', 'draft' ), true ) ) {
			$errors['status'] = __( 'status must be "publish" or "draft".', 'wp-affiliate-disclosure' );
		}
		if ( isset( $body['template_id'] ) && '' !== $body['template_id'] && ! in_array( $body['template_id'], array( 'amazon', 'ftc' ), true ) ) {
			$errors['template_id'] = __( 'template_id must be one of: amazon, ftc.', 'wp-affiliate-disclosure' );
		}
		if ( isset( $body['template_variant'] ) && '' !== $body['template_variant'] && ! in_array( $body['template_variant'], array( 'short', 'long' ), true ) ) {
			$errors['template_variant'] = __( 'template_variant must be one of: short, long.', 'wp-affiliate-disclosure' );
		}
		if ( isset( $body['label'] ) && ! is_string( $body['label'] ) ) {
			$errors['label'] = __( 'label must be a string.', 'wp-affiliate-disclosure' );
		}
		if ( isset( $body['content_parent_selector'] ) && ( ! is_string( $body['content_parent_selector'] ) || strlen( $body['content_parent_selector'] ) > 200 ) ) {
			$errors['content_parent_selector'] = __( 'content_parent_selector must be a string of at most 200 characters.', 'wp-affiliate-disclosure' );
		}

		return $errors;
	}

	/**
	 * Whether a target list holds at least one usable ID or term.
	 *
	 * @param mixed $targets Targets.
	 * @return bool
	 */
	private static function has_targets( $targets ): bool {
		if ( ! is_array( $targets ) ) {
			return false;
		}
		foreach ( $targets as $target ) {
			if ( ( is_int( $target ) && $target > 0 ) || ( is_string( $target ) && '' !== trim( $target ) && '0' !== trim( $target ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Split a stored CSV value into trimmed, non-empty parts.
	 *
	 * @param mixed $value CSV.
	 * @return string[]
	 */
	private static function csv( $value ): array {
		return Rule::parse_positions( is_scalar( $value ) ? (string) $value : '' );
	}

	/**
	 * Placement name as the rule editor shows it (APP-56, APP-59).
	 *
	 * @param string $placement Placement slug.
	 * @return string
	 */
	public static function placement_label( string $placement ): string {
		$labels = array(
			'before-content' => __( 'Before the content', 'wp-affiliate-disclosure' ),
			'after-content'  => __( 'After the content', 'wp-affiliate-disclosure' ),
			'after_p1'       => __( 'After paragraph 1', 'wp-affiliate-disclosure' ),
			'after_p2'       => __( 'After paragraph 2', 'wp-affiliate-disclosure' ),
			'after_p3'       => __( 'After paragraph 3', 'wp-affiliate-disclosure' ),
			'shortcode'      => __( 'Shortcode only', 'wp-affiliate-disclosure' ),
			'widget'         => __( 'Widget', 'wp-affiliate-disclosure' ),
		);
		return $labels[ $placement ] ?? $placement;
	}

	/**
	 * Join names "a, b and c" (DS-71).
	 *
	 * @param string[] $items Names.
	 * @return string
	 */
	private static function join( array $items ): string {
		$items = array_values( $items );
		if ( count( $items ) < 2 ) {
			return (string) ( $items[0] ?? '' );
		}
		$last = array_pop( $items );
		/* translators: 1: comma-separated items, 2: the last item. */
		return sprintf( __( '%1$s and %2$s', 'wp-affiliate-disclosure' ), implode( ', ', $items ), $last );
	}
}
