<?php
/**
 * Site default style (ENG-14): option `wpadc_site_style`.
 *
 * @package WP_Affiliate_Disclosure
 */

declare(strict_types=1);

namespace WPADC\Styling;

defined( 'ABSPATH' ) || exit;

/**
 * Reads, validates and stores the site default style. Written once with the
 * defaults by the 2.0 upgrade step (ENG-26).
 *
 * Shape: `array( 'preset' => 'soft'|'outline'|'banner'|'inline'|'match'|'',
 * 'colors' => array( 'bg' => '', 'ink' => '', 'line' => '', 'link' => '' ) )`.
 */
final class SiteStyle {

	/** Option name (autoload yes). */
	const OPTION = 'wpadc_site_style';

	/**
	 * Default site style: preset Soft, four empty colours.
	 *
	 * @return array
	 */
	public static function defaults(): array {
		return array(
			'preset' => 'soft',
			'colors' => array(
				'bg'   => '',
				'ink'  => '',
				'line' => '',
				'link' => '',
			),
		);
	}

	/**
	 * The stored site style merged over the defaults, so every key is present.
	 *
	 * @return array
	 */
	public static function get(): array {
		$defaults = self::defaults();
		$stored   = get_option( self::OPTION, null );
		if ( ! is_array( $stored ) ) {
			return $defaults;
		}

		$out = $defaults;
		if ( isset( $stored['preset'] ) && is_string( $stored['preset'] ) ) {
			$out['preset'] = $stored['preset'];
		}
		if ( isset( $stored['colors'] ) && is_array( $stored['colors'] ) ) {
			foreach ( array_keys( $defaults['colors'] ) as $key ) {
				if ( isset( $stored['colors'][ $key ] ) && is_string( $stored['colors'][ $key ] ) ) {
					$out['colors'][ $key ] = $stored['colors'][ $key ];
				}
			}
		}
		return $out;
	}

	/**
	 * Validate and normalise a site style written through the REST API.
	 *
	 * A partial value is merged over the stored one: `preset` or any of the
	 * four colours may be sent alone. The preset must be one of the UI names
	 * (`soft`, `outline`, `banner`, `inline`, `match`); '' (No style) only on
	 * an upgraded site (ENG-14). Colours are `#rrggbb` or empty
	 * (ColorSanitizer). All field errors come back together.
	 *
	 * @param mixed $value      Raw `site_style` value.
	 * @param bool  $is_upgrade Whether `wpadc_install_type` is `upgrade`.
	 * @return array|\WP_Error The complete normalised value, or a 400
	 *                         `rest_invalid_param` error whose `data.params`
	 *                         maps `site_style.preset` and
	 *                         `site_style.colors.<bg|ink|line|link>` to a message.
	 */
	public static function sanitize( $value, bool $is_upgrade ) {
		$out    = self::get();
		$errors = array();

		if ( ! is_array( $value ) ) {
			$errors['site_style.preset'] = __( 'Pick one of the styles.', 'wp-affiliate-disclosure' );
			return self::invalid( $errors );
		}

		if ( array_key_exists( 'preset', $value ) ) {
			$preset = $value['preset'];
			if ( is_string( $preset ) && ( isset( Presets::UI_TO_SLUG[ $preset ] ) || ( '' === $preset && $is_upgrade ) ) ) {
				$out['preset'] = $preset;
			} else {
				$errors['site_style.preset'] = __( 'Pick one of the styles.', 'wp-affiliate-disclosure' );
			}
		}

		if ( array_key_exists( 'colors', $value ) ) {
			if ( ! is_array( $value['colors'] ) ) {
				$errors['site_style.colors'] = __( 'Use a colour like #1f4fb8.', 'wp-affiliate-disclosure' );
			} else {
				foreach ( array_keys( $out['colors'] ) as $key ) {
					if ( ! array_key_exists( $key, $value['colors'] ) ) {
						continue;
					}
					$color = $value['colors'][ $key ];
					if ( is_string( $color ) && '' === trim( $color ) ) {
						$out['colors'][ $key ] = '';
					} elseif ( is_string( $color ) && 1 === preg_match( '/^#[0-9a-fA-F]{6}$/', trim( $color ) ) && '' !== ColorSanitizer::sanitize( $color ) ) {
						$out['colors'][ $key ] = ColorSanitizer::sanitize( $color );
					} else {
						$errors[ 'site_style.colors.' . $key ] = __( 'Use a colour like #1f4fb8.', 'wp-affiliate-disclosure' );
					}
				}
			}
		}

		return empty( $errors ) ? $out : self::invalid( $errors );
	}

	/**
	 * Store the site style (autoload yes). Callers pass a value that went
	 * through sanitize(); anything missing is filled from the defaults.
	 *
	 * @param array $value Site style.
	 * @return void
	 */
	public static function save( array $value ): void {
		$defaults = self::defaults();
		$clean    = $defaults;
		if ( isset( $value['preset'] ) && is_string( $value['preset'] ) ) {
			$clean['preset'] = $value['preset'];
		}
		if ( isset( $value['colors'] ) && is_array( $value['colors'] ) ) {
			foreach ( array_keys( $defaults['colors'] ) as $key ) {
				if ( isset( $value['colors'][ $key ] ) && is_string( $value['colors'][ $key ] ) ) {
					$clean['colors'][ $key ] = ColorSanitizer::sanitize( $value['colors'][ $key ] );
				}
			}
		}

		if ( false === get_option( self::OPTION, false ) ) {
			add_option( self::OPTION, $clean, '', 'yes' );
			return;
		}
		update_option( self::OPTION, $clean );
	}

	/**
	 * The API-14 validation error.
	 *
	 * @param array $errors Field => message.
	 * @return \WP_Error
	 */
	private static function invalid( array $errors ): \WP_Error {
		return new \WP_Error(
			'rest_invalid_param',
			/* translators: %s: comma-separated list of parameter names. */
			sprintf( __( 'Invalid parameter(s): %s', 'wp-affiliate-disclosure' ), implode( ', ', array_keys( $errors ) ) ),
			array(
				'status' => 400,
				'params' => $errors,
			)
		);
	}
}
