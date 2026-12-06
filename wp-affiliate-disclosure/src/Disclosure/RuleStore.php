<?php
/**
 * Rule storage for the REST rule routes (FLR-20).
 *
 * @package WP_Affiliate_Disclosure
 */

declare(strict_types=1);

namespace WPADC\Disclosure;

defined( 'ABSPATH' ) || exit;

use WP_Error;

/**
 * Writes and reads a rule's post and `_wpadc_*` meta.
 *
 * Moved from `WPADC_Builder_Settings_Model` (`create_new()`, `update_settings()`,
 * `get_values()`, `kses_statement()`), the legacy settings-page model removed
 * in 2.0 (FLR-20). It writes the same meta keys (every key
 * of wpadcb_default_meta()) through the same sanitizers
 * (wpadcb_sanitize_meta_values(), wp_kses_post() for the rule text, integer
 * priority, empty post type stored as `post`, checkbox keys as `on` / 0, the
 * name through esc_attr()).
 *
 * Differences from the legacy model, all deliberate:
 * - values are unslashed (REST data); the store slashes them for the meta API,
 *   so backslashes in rule text survive;
 * - values() returns raw meta (the legacy model ran esc_attr() over the text,
 *   which a later save wrote back encoded);
 * - a new rule is inserted with its final status and meta in one
 *   wp_insert_post() call, so publish hooks fire once and see the meta;
 * - an empty priority never creates a `_wpadc_priority` row (a row makes the
 *   rule ranked, ENG-4).
 */
final class RuleStore {

	const POST_TYPE = 'wpadc';

	const PREFIX = '_wpadc_';

	/**
	 * Create a rule.
	 *
	 * @param array $values `title`, optional `status` (`publish` or `draft`, default
	 *                      `draft`) and meta values without the prefix. Missing meta
	 *                      keys get their wpadcb_default_meta() value.
	 * @return int|WP_Error Rule ID, or the insert error.
	 */
	public static function create( array $values ) {
		$status = ( isset( $values['status'] ) && 'publish' === $values['status'] ) ? 'publish' : 'draft';
		$title  = isset( $values['title'] ) && is_string( $values['title'] ) ? $values['title'] : '';

		$meta = array();
		foreach ( self::prepare( array_merge( self::defaults(), $values ) ) as $key => $value ) {
			$meta[ self::PREFIX . $key ] = $value;
		}

		$id = wp_insert_post(
			array(
				'post_type'   => self::POST_TYPE,
				'post_status' => $status,
				'post_title'  => wp_slash( esc_attr( $title ) ),
				'meta_input'  => wp_slash( $meta ),
			),
			true
		);

		if ( is_wp_error( $id ) ) {
			return $id;
		}
		if ( ! is_int( $id ) || $id <= 0 ) {
			return new WP_Error( 'wpadc_create_failed', __( 'Failed to create rule.', 'wp-affiliate-disclosure' ), array( 'status' => 500 ) );
		}
		return $id;
	}

	/**
	 * Save a rule's meta (every key of wpadcb_default_meta(); a missing key is
	 * stored as '') and, when `title` is given, its name. Pass the full merged
	 * set (values() plus the changes).
	 *
	 * @param int   $id     Rule ID.
	 * @param array $values Meta values without the prefix, optional `title`.
	 * @return bool False when $id is not a rule.
	 */
	public static function update( int $id, array $values ): bool {
		if ( self::POST_TYPE !== get_post_type( $id ) ) {
			return false;
		}

		foreach ( self::prepare( $values ) as $key => $value ) {
			update_post_meta( $id, self::PREFIX . $key, wp_slash( $value ) );
		}

		if ( isset( $values['title'] ) && is_string( $values['title'] ) ) {
			wp_update_post(
				array(
					'ID'         => $id,
					'post_title' => wp_slash( esc_attr( $values['title'] ) ),
				)
			);
		}

		return true;
	}

	/**
	 * A rule's stored values: every key of wpadcb_default_meta() as stored (raw;
	 * '' when missing; `post_type`, `condition` and `advanced_filter` fall back
	 * to their default when empty, as the legacy model read them), plus
	 * `title` (raw), `status` and `style_mode` (raw `_wpadc_style_mode`).
	 *
	 * @param int $id Rule ID.
	 * @return array
	 */
	public static function values( int $id ): array {
		$selectables = function_exists( 'wpadcb_selectable_meta' ) ? (array) wpadcb_selectable_meta() : array();
		$values      = array();

		foreach ( self::defaults() as $key => $default ) {
			$value = get_post_meta( $id, self::PREFIX . $key, true );
			if ( in_array( $key, $selectables, true ) && empty( $value ) ) {
				$value = $default;
			}
			$values[ $key ] = $value;
		}

		$values['title']      = (string) get_post_field( 'post_title', $id, 'raw' );
		$values['status']     = (string) get_post_status( $id );
		$values['style_mode'] = (string) get_post_meta( $id, self::PREFIX . 'style_mode', true );

		return $values;
	}

	/**
	 * Rule text through wp_kses_post(), as every rule write path stores it.
	 * Takes and returns unslashed text.
	 *
	 * @param string $value Rule text.
	 * @return string
	 */
	public static function kses_statement( string $value ): string {
		return wp_kses_post( $value );
	}

	/**
	 * Default rule meta (wpadcb_default_meta()).
	 *
	 * @return array
	 */
	public static function defaults(): array {
		return function_exists( 'wpadcb_default_meta' ) ? (array) wpadcb_default_meta() : array();
	}

	/**
	 * Sanitize values and expand them to every default meta key, the way the
	 * legacy update_settings() did. An empty priority is left out.
	 *
	 * @param array $values Values without the prefix.
	 * @return array Key (without prefix) => value to store.
	 */
	private static function prepare( array $values ): array {
		if ( function_exists( 'wpadcb_sanitize_meta_values' ) ) {
			$values = wpadcb_sanitize_meta_values( $values );
		}

		if ( isset( $values['disclosure_statement'] ) ) {
			$values['disclosure_statement'] = is_string( $values['disclosure_statement'] ) ? self::kses_statement( $values['disclosure_statement'] ) : '';
		}

		if ( isset( $values['priority'] ) && '' !== $values['priority'] ) {
			$values['priority'] = intval( $values['priority'] );
		}

		// A rule with no post type renders nothing; store the default the editor shows.
		if ( isset( $values['post_type'] ) && '' === trim( (string) $values['post_type'] ) ) {
			$values['post_type'] = 'post';
		}

		$checkboxes = function_exists( 'wpadcb_checkbox_meta' ) ? (array) wpadcb_checkbox_meta() : array();
		$out        = array();

		foreach ( self::defaults() as $key => $default ) {
			if ( in_array( $key, $checkboxes, true ) ) {
				$out[ $key ] = ( ! empty( $values[ $key ] ) && 'on' === $values[ $key ] ) ? 'on' : 0;
			} elseif ( 'priority' === $key && ( ! isset( $values[ $key ] ) || '' === $values[ $key ] ) ) {
				continue;
			} else {
				$out[ $key ] = isset( $values[ $key ] ) ? $values[ $key ] : '';
			}
		}

		return $out;
	}
}
