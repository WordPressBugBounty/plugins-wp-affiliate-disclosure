<?php
/**
 * REST: the deferred Freemius opt-in (API-13, ENG-24).
 *
 * @package WP_Affiliate_Disclosure
 */

declare(strict_types=1);

namespace WPADC\API;

defined( 'ABSPATH' ) || exit;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * `POST /optin { answer: "allow" | "dismiss" }`.
 *
 * "Allow" runs the Freemius opt-in; "allowed" is Freemius's own state, so
 * nothing is stored here. "Dismiss" stores `wpadc_optin_prompt` = `dismissed`.
 */
final class OptinController {

	/** Option holding the dismissed state (autoload off). */
	const OPTION = 'wpadc_optin_prompt';

	/**
	 * REST namespace.
	 *
	 * @var string
	 */
	private $namespace = 'wpadc/v1';

	/**
	 * Register routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/optin',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
			)
		);
	}

	/**
	 * Whether the opt-in prompt is still due (APP-36): the owner has not
	 * dismissed it and the site is not registered with Freemius. The other
	 * condition, a Live rule, is the rules screen's. Reads the SDK lazily from
	 * the global the Freemius bootstrap sets; false when it is not there.
	 *
	 * @return bool
	 */
	public function is_due(): bool {
		if ( 'dismissed' === get_option( self::OPTION, '' ) ) {
			return false;
		}

		global $wp_affiliate_disclosure_fs;
		if ( ! is_object( $wp_affiliate_disclosure_fs ) || ! method_exists( $wp_affiliate_disclosure_fs, 'is_registered' ) ) {
			return false;
		}

		try {
			return ! $wp_affiliate_disclosure_fs->is_registered();
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Capability check.
	 *
	 * @return bool
	 */
	public function permissions_check(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Answer the opt-in prompt.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_item( $request ) {
		$answer = $request->get_param( 'answer' );

		if ( 'dismiss' === $answer ) {
			if ( false === get_option( self::OPTION, false ) ) {
				add_option( self::OPTION, 'dismissed', '', 'no' );
			} else {
				update_option( self::OPTION, 'dismissed', false );
			}
			return new WP_REST_Response( array( 'optin' => 'dismissed' ), 200 );
		}

		if ( 'allow' !== $answer ) {
			return new WP_Error(
				'rest_invalid_param',
				__( 'Invalid parameter(s): answer', 'wp-affiliate-disclosure' ),
				array(
					'status' => 400,
					'params' => array( 'answer' => __( 'answer must be one of: allow, dismiss.', 'wp-affiliate-disclosure' ) ),
				)
			);
		}

		if ( ! $this->opt_in() ) {
			return new WP_Error(
				'wpadc_optin_failed',
				__( 'The usage data connection could not be set up. Try again later.', 'wp-affiliate-disclosure' ),
				array( 'status' => 500 )
			);
		}

		return new WP_REST_Response( array( 'optin' => 'allowed' ), 200 );
	}

	/**
	 * Run the Freemius opt-in (SDK 2.13.5 `opt_in()`: current user's email,
	 * no redirect). Read lazily from the global the plugin's Freemius
	 * bootstrap sets, so nothing here touches the SDK before it is initialised.
	 * An exception, a false or empty result and an error object (the SDK
	 * returns the API result when the call fails) all count as a failure.
	 *
	 * @return bool
	 */
	private function opt_in(): bool {
		global $wp_affiliate_disclosure_fs;
		if ( ! is_object( $wp_affiliate_disclosure_fs ) || ! method_exists( $wp_affiliate_disclosure_fs, 'opt_in' ) ) {
			return false;
		}

		try {
			$result = $wp_affiliate_disclosure_fs->opt_in( false, false, false, false, false, false, false, null, array(), false );
		} catch ( \Throwable $e ) {
			return false;
		}

		if ( empty( $result ) || is_wp_error( $result ) ) {
			return false;
		}
		if ( is_object( $result ) && isset( $result->error ) ) {
			return false;
		}
		return true;
	}
}
