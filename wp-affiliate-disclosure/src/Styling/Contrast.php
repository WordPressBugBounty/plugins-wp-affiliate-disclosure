<?php
/**
 * WCAG contrast ratio (FE-12).
 *
 * @package WP_Affiliate_Disclosure
 */

declare(strict_types=1);

namespace WPADC\Styling;

defined( 'ABSPATH' ) || exit;

/**
 * Relative luminance and contrast ratio of `#rgb` / `#rrggbb` colours, by
 * the WCAG 2.x formulas. Used by the 1.4.11 / 1.4.3 build gate on
 * Presets::accessible_tokens() (PresetContrastTest).
 */
final class Contrast {

	/**
	 * Contrast ratio of two colours, 1.0 to 21.0 (not rounded).
	 *
	 * @param string $a First colour (`#rgb` or `#rrggbb`).
	 * @param string $b Second colour.
	 * @return float
	 * @throws \InvalidArgumentException For a value that is not a hex colour.
	 */
	public static function ratio( string $a, string $b ): float {
		$la = self::luminance( $a );
		$lb = self::luminance( $b );
		$hi = max( $la, $lb );
		$lo = min( $la, $lb );
		return ( $hi + 0.05 ) / ( $lo + 0.05 );
	}

	/**
	 * WCAG relative luminance, 0.0 (black) to 1.0 (white).
	 *
	 * @param string $color `#rgb` or `#rrggbb`.
	 * @return float
	 */
	public static function luminance( string $color ): float {
		$rgb = self::parse( $color );
		$lin = array();
		foreach ( $rgb as $channel ) {
			$c     = $channel / 255;
			$lin[] = $c <= 0.03928 ? $c / 12.92 : pow( ( $c + 0.055 ) / 1.055, 2.4 );
		}
		return 0.2126 * $lin[0] + 0.7152 * $lin[1] + 0.0722 * $lin[2];
	}

	/**
	 * `$fg` painted at `$alpha` percent over `$bg` (what
	 * `color-mix(in srgb, fg alpha%, transparent)` looks like on a page).
	 *
	 * @param string $fg    Foreground colour.
	 * @param string $bg    Background colour.
	 * @param float  $alpha Foreground share, 0 to 100.
	 * @return string `#rrggbb`.
	 */
	public static function mix( string $fg, string $bg, float $alpha ): string {
		$f   = self::parse( $fg );
		$b   = self::parse( $bg );
		$a   = max( 0.0, min( 100.0, $alpha ) ) / 100;
		$out = '#';
		for ( $i = 0; $i < 3; $i++ ) {
			$out .= str_pad( dechex( (int) round( $f[ $i ] * $a + $b[ $i ] * ( 1 - $a ) ) ), 2, '0', STR_PAD_LEFT );
		}
		return $out;
	}

	/**
	 * Channels 0 to 255 of a hex colour.
	 *
	 * @param string $color `#rgb` or `#rrggbb`.
	 * @return int[]
	 * @throws \InvalidArgumentException For anything else.
	 */
	private static function parse( string $color ): array {
		$hex = ltrim( trim( $color ), '#' );
		if ( 1 === preg_match( '/^[0-9a-fA-F]{3}$/', $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		if ( 1 !== preg_match( '/^[0-9a-fA-F]{6}$/', $hex ) ) {
			throw new \InvalidArgumentException( 'Not a hex colour: ' . $color );
		}
		return array(
			(int) hexdec( substr( $hex, 0, 2 ) ),
			(int) hexdec( substr( $hex, 2, 2 ) ),
			(int) hexdec( substr( $hex, 4, 2 ) ),
		);
	}
}
