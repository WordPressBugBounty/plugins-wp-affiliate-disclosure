<?php
/**
 * REST API controller for plugin settings.
 *
 * @package WP_Affiliate_Disclosure
 */

declare(strict_types=1);

namespace WPADC\API;

defined( 'ABSPATH' ) || exit;

use WP_Error;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WPADC\Compat\Upgrade;
use WPADC\Compat\VersionGate;
use WPADC\Disclosure\CountCache;
use WPADC\Disclosure\Markup;
use WPADC\Disclosure\MatchCounter;
use WPADC\Styling\SiteStyle;
use WPADC\Styling\StyleResolver;

/**
 * Handles /wpadc/v1/settings.
 */
final class SettingsController extends WP_REST_Controller {

	private const OPTION_KEY = 'wpadc_settings';

	/**
	 * REST namespace.
	 *
	 * @var string
	 */
	protected $namespace = 'wpadc/v1';

	/**
	 * REST base.
	 *
	 * @var string
	 */
	protected $rest_base = 'settings';

	/**
	 * Register routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_items' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => $this->get_update_args(),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);

		// What a pending site style or markup change would reach (API-11, CF-4, CF-5). Read-only.
		// A 2.0 route: not registered below the floor (FLR-9).
		if ( ! VersionGate::is_supported() ) {
			return;
		}
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/impact',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_impact' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => array(
						'preset'            => array(
							'type' => 'string',
						),
						'colors'            => array(
							'type' => 'object',
						),
						'accessible_markup' => array(
							'type' => 'boolean',
						),
					),
				),
			)
		);
	}

	/**
	 * Check settings permissions.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool
	 */
	public function permissions_check( $request ): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Get plugin settings.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function get_items( $request ): WP_REST_Response {
		return new WP_REST_Response( $this->prepare_settings( $this->get_stored_settings() ), 200 );
	}

	/**
	 * Update plugin settings.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_items( $request ) {
		$stored        = $this->get_stored_settings();
		$current       = wp_parse_args( $stored, $this->get_defaults() );
		$before_update = $current;
		$writable_keys = array( 'default_position', 'enable_shortcode', 'css_class_prefix' );
		$updated       = false;

		// Below the floor the 2.0 fields are not settings: they are ignored, as in 1.5 (FLR-9).
		$v20 = VersionGate::is_supported();

		// Site default style (ENG-14, API-10): validated before anything is written.
		$site_style = null;
		if ( $v20 && $request->has_param( 'site_style' ) ) {
			$site_style = SiteStyle::sanitize(
				$request->get_param( 'site_style' ),
				'upgrade' === get_option( 'wpadc_install_type', 'fresh' )
			);
			if ( is_wp_error( $site_style ) ) {
				return $site_style;
			}
			$updated = true;
		}

		foreach ( $writable_keys as $key ) {
			if ( $request->has_param( $key ) ) {
				$current[ $key ] = $request->get_param( $key );
				$updated         = true;
			}
		}

		// Accessible markup flag (API-10): stored now, read by the renderer in M3.
		$markup = null;
		if ( $v20 && $request->has_param( 'accessible_markup' ) ) {
			$markup  = (bool) rest_sanitize_boolean( $request->get_param( 'accessible_markup' ) );
			$updated = true;
		}

		// Setup state (ENG-23): `wizard_status` inside the existing `wpadc_start_wizard` option.
		$setup_state = null;
		if ( $v20 && $request->has_param( 'setup_state' ) ) {
			$setup_state = (string) $request->get_param( 'setup_state' );
			$updated     = true;
		}

		if ( ! $updated ) {
			$params = $request->get_json_params();

			if ( empty( $params ) ) {
				return new WP_Error(
					'wpadc_invalid_settings',
					__( 'No valid settings fields provided.', 'wp-affiliate-disclosure' ),
					array( 'status' => 400 )
				);
			}

			return new WP_REST_Response( $this->prepare_settings( $stored ), 200 );
		}

		if ( null !== $site_style && $site_style !== SiteStyle::get() ) {
			SiteStyle::save( $site_style );
		}

		if ( null !== $markup && $markup !== $this->accessible_markup() ) {
			if ( false === get_option( Upgrade::OPT_ACCESSIBLE_MARKUP, false ) ) {
				add_option( Upgrade::OPT_ACCESSIBLE_MARKUP, $markup ? '1' : '0', '', 'yes' );
			} else {
				update_option( Upgrade::OPT_ACCESSIBLE_MARKUP, $markup ? '1' : '0' );
			}
		}

		if ( null !== $setup_state && $setup_state !== $this->setup_state() ) {
			$wizard = $this->wizard_data();
			$wizard['wizard_status'] = $setup_state;
			update_option( 'wpadc_start_wizard', $wizard );
		}

		if ( $current !== $before_update && false === update_option( self::OPTION_KEY, $current ) ) {
			return new WP_Error(
				'wpadc_settings_save_failed',
				__( 'Settings could not be saved.', 'wp-affiliate-disclosure' ),
				array( 'status' => 500 )
			);
		}

		return new WP_REST_Response( $this->prepare_settings( $current ), 200 );
	}

	/**
	 * Get update argument schema.
	 *
	 * @return array
	 */
	private function get_update_args(): array {
		$args = $this->update_args_20();
		if ( ! VersionGate::is_supported() ) {
			// 1.5: three writable settings (FLR-9).
			$args = array_intersect_key( $args, array_flip( array( 'default_position', 'enable_shortcode', 'css_class_prefix' ) ) );
		}
		return $args;
	}

	/**
	 * Every update argument of 2.0.
	 *
	 * @return array
	 */
	private function update_args_20(): array {
		return array(
			'default_position' => array(
				'description'       => __( 'Default disclosure position for new rules.', 'wp-affiliate-disclosure' ),
				'type'              => 'string',
				'enum'              => array( 'before-content', 'after-content', 'both' ),
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => 'rest_validate_request_arg',
			),
			// Legacy: kept (stored, validated, exported) for 1.x compatibility
			// only. Nothing reads it at render: the shortcodes always run, since
			// a shortcode is an explicit placement (security review S12).
			'enable_shortcode' => array(
				'description'       => __( 'Whether the disclosure shortcode is enabled.', 'wp-affiliate-disclosure' ),
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'site_style'       => array(
				'description' => __( 'Site default style: a preset and four optional colours.', 'wp-affiliate-disclosure' ),
				'type'        => 'object',
			),
			'accessible_markup' => array(
				'description'       => __( 'Whether disclosures use the accessible markup.', 'wp-affiliate-disclosure' ),
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'setup_state'      => array(
				'description'       => __( 'First-run setup state.', 'wp-affiliate-disclosure' ),
				'type'              => 'string',
				'enum'              => array( 'skipped', 'completed' ),
				'validate_callback' => 'rest_validate_request_arg',
			),
			'css_class_prefix' => array(
				'description'       => __( 'CSS class prefix for disclosure wrappers.', 'wp-affiliate-disclosure' ),
				'type'              => 'string',
				'minLength'         => 1,
				'maxLength'         => 30,
				'pattern'           => '^[a-z][a-z0-9-]*$',
				'sanitize_callback' => array( $this, 'sanitize_css_class_prefix' ),
				'validate_callback' => 'rest_validate_request_arg',
			),
		);
	}

	/**
	 * Get public schema.
	 *
	 * @return array
	 */
	public function get_item_schema(): array {
		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'wpadc_settings',
			'type'       => 'object',
			'properties' => array(
				'version' => array(
					'type'     => 'string',
					'readonly' => true,
				),
				'default_position' => array(
					'type' => 'string',
					'enum' => array( 'before-content', 'after-content', 'both' ),
				),
				'enable_shortcode' => array(
					'type' => 'boolean',
				),
				'css_class_prefix' => array(
					'type'      => 'string',
					'minLength' => 1,
					'maxLength' => 30,
					'pattern'   => '^[a-z][a-z0-9-]*$',
				),
				'site_style'      => array(
					'type'       => 'object',
					'properties' => array(
						'preset' => array(
							'type' => 'string',
							'enum' => array( 'soft', 'outline', 'banner', 'inline', 'match', '' ),
						),
						'colors' => array(
							'type'       => 'object',
							'properties' => array(
								'bg'   => array( 'type' => 'string' ),
								'ink'  => array( 'type' => 'string' ),
								'line' => array( 'type' => 'string' ),
								'link' => array( 'type' => 'string' ),
							),
						),
					),
				),
				'accessible_markup' => array(
					'type' => 'boolean',
				),
				'setup_state'     => array(
					'type' => 'string',
					'enum' => array( 'skipped', 'completed' ),
				),
				'install_type'    => array(
					'type'     => 'string',
					'enum'     => array( 'fresh', 'upgrade' ),
					'readonly' => true,
				),
				'freemius_status' => array(
					'type'     => 'string',
					'enum'     => array( 'free', 'premium' ),
					'readonly' => true,
				),
			),
		);
	}

	/**
	 * Sanitize CSS class prefix.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public function sanitize_css_class_prefix( $value ): string {
		return sanitize_html_class( strtolower( (string) $value ) );
	}

	/**
	 * The impact of a pending site style or markup change (API-11). Nothing
	 * is written. Reach comes from the count cache when it is current, else
	 * it is computed fresh in this request so the confirm shows a true number.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_impact( $request ) {
		$install_type  = $this->install_type();
		$style_changed = false;

		$pending = array();
		if ( $request->has_param( 'preset' ) ) {
			$pending['preset'] = $request->get_param( 'preset' );
		}
		if ( $request->has_param( 'colors' ) ) {
			$pending['colors'] = $request->get_param( 'colors' );
		}
		if ( ! empty( $pending ) ) {
			$clean = SiteStyle::sanitize( $pending, 'upgrade' === $install_type );
			if ( is_wp_error( $clean ) ) {
				return $clean;
			}
			$style_changed = $clean !== SiteStyle::get();
		}

		$markup_changed = $request->has_param( 'accessible_markup' )
			&& (bool) rest_sanitize_boolean( $request->get_param( 'accessible_markup' ) ) !== $this->accessible_markup();

		$using = 0;
		$live  = 0;
		foreach ( array_keys( RulesController::order_map() ) as $rule_id ) {
			if ( StyleResolver::MODE_SITE !== StyleResolver::mode( (int) $rule_id ) ) {
				continue;
			}
			++$using;
			if ( 'publish' === get_post_status( $rule_id ) ) {
				++$live;
			}
		}

		if ( CountCache::exists() && ! CountCache::is_stale() ) {
			$reach = CountCache::get()['reach'];
		} else {
			$reach = MatchCounter::compute()['reach'];
		}

		return new WP_REST_Response(
			array(
				'style_changed'         => $style_changed,
				'markup_changed'        => $markup_changed,
				'rules_using_site'      => $using,
				'live_rules_using_site' => $live,
				'site_posts'            => (int) $reach['site_posts'],
				'posts'                 => (int) $reach['posts'],
				'install_type'          => $install_type,
			),
			200
		);
	}

	/**
	 * The accessible markup flag, read exactly as the render path reads it
	 * (Markup::is_accessible(): a missing option is what the 2.0 step writes).
	 *
	 * @return bool
	 */
	public function accessible_markup(): bool {
		return Markup::is_accessible();
	}

	/**
	 * The install type, `fresh` until the 2.0 step wrote it.
	 *
	 * @return string
	 */
	private function install_type(): string {
		return Upgrade::UPGRADE === get_option( Upgrade::OPT_INSTALL_TYPE, Upgrade::FRESH ) ? Upgrade::UPGRADE : Upgrade::FRESH;
	}

	/**
	 * The setup state (ENG-23): `wizard_status` of the `wpadc_start_wizard` option.
	 *
	 * @return string
	 */
	private function setup_state(): string {
		$wizard = $this->wizard_data();
		return (string) $wizard['wizard_status'];
	}

	/**
	 * The stored wizard option over the defaults of the setup wizard.
	 *
	 * @return array
	 */
	private function wizard_data(): array {
		$defaults = function_exists( 'wpadcb_start_wizard_default_data' ) ? wpadcb_start_wizard_default_data() : array( 'wizard_status' => 'start' );
		$stored   = get_option( 'wpadc_start_wizard', array() );
		$data     = wp_parse_args( is_array( $stored ) ? $stored : array(), is_array( $defaults ) ? $defaults : array() );
		if ( ! isset( $data['wizard_status'] ) || ! is_string( $data['wizard_status'] ) ) {
			$data['wizard_status'] = 'start';
		}
		return $data;
	}

	/**
	 * Get stored settings.
	 *
	 * @return array
	 */
	private function get_stored_settings(): array {
		$settings = get_option( self::OPTION_KEY, array() );

		return is_array( $settings ) ? $settings : array();
	}

	/**
	 * Get default writable settings.
	 *
	 * @return array
	 */
	private function get_defaults(): array {
		return array(
			'default_position' => 'before-content',
			// Legacy, for 1.x compatibility: stored but not read at render (S12).
			'enable_shortcode' => true,
			'css_class_prefix' => 'wpadc',
		);
	}

	/**
	 * Prepare response settings.
	 *
	 * @param array $settings Stored settings.
	 * @return array
	 */
	private function prepare_settings( array $settings ): array {
		$settings = wp_parse_args( $settings, $this->get_defaults() );

		$settings['version'] = defined( 'WPADC_VERSION' ) ? WPADC_VERSION : '';

		// Below the floor the response has the 1.5 shape: version and plan only (FLR-9).
		if ( ! VersionGate::is_supported() ) {
			$settings['freemius_status'] = $this->get_freemius_status();
			return $settings;
		}

		$settings['site_style']        = SiteStyle::get();
		$settings['accessible_markup'] = $this->accessible_markup();
		$settings['setup_state']       = $this->setup_state();
		$settings['install_type']      = $this->install_type();
		$settings['freemius_status']   = $this->get_freemius_status();

		return $settings;
	}

	/**
	 * Determine current Freemius plan state.
	 *
	 * @return string
	 */
	private function get_freemius_status(): string {
		if ( function_exists( 'wp_affiliate_disclosure_fs' ) && wp_affiliate_disclosure_fs()->can_use_premium_code() ) {
			return 'premium';
		}

		return 'free';
	}
}
