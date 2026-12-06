<?php
/**
 * REST API diagnostics controller.
 *
 * @package WP_Affiliate_Disclosure
 */

declare(strict_types=1);

namespace WPADC\API;

defined( 'ABSPATH' ) || exit;

use stdClass;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WPADC\Compat\Tier;
use WPADC\Compat\Upgrade;
use WPADC\Compat\VersionGate;

/**
 * Handles /wpadc/v1/info.
 */
final class InfoController extends WP_REST_Controller {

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
	protected $rest_base = 'info';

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
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);
	}

	/**
	 * Check endpoint permissions.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool
	 */
	public function permissions_check( $request ): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Return diagnostic info.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function get_item( $request ): WP_REST_Response {
		global $wp_version;

		$info = array(
			'plugin_version'    => defined( 'WPADC_VERSION' ) ? WPADC_VERSION : '',
			'wp_version'        => (string) $wp_version,
			'php_version'       => PHP_VERSION,
			'active_rules_count'=> $this->get_active_rules_count(),
			'freemius_plan'     => $this->get_freemius_plan(),
			'namespace_loaded'  => defined( 'WPADC_AUTOLOADER_LOADED' ) && WPADC_AUTOLOADER_LOADED,
			'rest_namespace'    => $this->namespace,
		);

		// Below the floor the response has the 1.5 shape: these seven fields (FLR-9).
		if ( ! VersionGate::is_supported() ) {
			return new WP_REST_Response( $info, 200 );
		}

		$post_types = $this->post_types();

		return new WP_REST_Response(
			array_merge(
				$info,
				array(
					'limits'           => $this->limits(),
					'published_counts' => $this->published_counts( $post_types ),
					'post_types'       => $post_types,
					'upgrade_url'      => $this->upgrade_url(),
					'wp_supported'     => VersionGate::is_supported(),
					'install_type'     => Upgrade::UPGRADE === get_option( Upgrade::OPT_INSTALL_TYPE, Upgrade::FRESH ) ? Upgrade::UPGRADE : Upgrade::FRESH,
					'example_post'     => $this->example_post(),
				)
			),
			200
		);
	}

	/**
	 * What this tier may do (API-12). The UI is one data-driven bundle that
	 * reads this block; nothing here changes what renders.
	 *
	 * @return array
	 */
	public function limits(): array {
		$premium = Tier::is_premium();
		$used    = count( RulesController::order_map() );
		$limit   = $premium ? null : Tier::FREE_RULE_LIMIT;

		// Widget is not a placement a new rule can pick (ENG-5), so it is not offered as locked.
		$locked = array_values( array_diff( Tier::PREMIUM_PLACEMENTS, array( 'widget' ) ) );

		return array(
			'premium'             => $premium,
			'rule_limit'          => $limit,
			'rules_used'          => $used,
			'can_add_rule'        => $premium || $used < Tier::FREE_RULE_LIMIT,
			'priority_visible'    => $premium,
			'reorder'             => $premium,
			'multiple_post_types' => $premium,
			'excludes'            => $premium,
			'locked_placements'   => $premium ? array() : $locked,
		);
	}

	/**
	 * Post types a rule can target: public with an admin UI, no attachments,
	 * Posts and Pages first.
	 *
	 * @return array[] `slug`, `label_plural`.
	 */
	private function post_types(): array {
		$objects = get_post_types(
			array(
				'public'  => true,
				'show_ui' => true,
			),
			'objects'
		);
		unset( $objects['attachment'] );

		$ordered = array();
		foreach ( array( 'post', 'page' ) as $slug ) {
			if ( isset( $objects[ $slug ] ) ) {
				$ordered[ $slug ] = $objects[ $slug ];
				unset( $objects[ $slug ] );
			}
		}
		$ordered = array_merge( $ordered, $objects );

		$out = array();
		foreach ( $ordered as $slug => $object ) {
			$label = isset( $object->labels->name ) && '' !== (string) $object->labels->name ? (string) $object->labels->name : (string) $object->label;
			$out[] = array(
				'slug'         => (string) $slug,
				'label_plural' => '' !== $label ? $label : (string) $slug,
			);
		}
		return $out;
	}

	/**
	 * Published posts per listed post type.
	 *
	 * @param array[] $post_types Rows from post_types().
	 * @return array<string,int>
	 */
	private function published_counts( array $post_types ): array {
		$counts = array();
		foreach ( $post_types as $row ) {
			$count                   = wp_count_posts( $row['slug'] );
			$counts[ $row['slug'] ] = isset( $count->publish ) ? (int) $count->publish : 0;
		}
		return $counts;
	}

	/**
	 * The pricing page URL from the Freemius SDK ('' when it is not available).
	 * Reads the global lazily: the SDK is not touched before it is initialised.
	 *
	 * @return string
	 */
	public function upgrade_url(): string {
		global $wp_affiliate_disclosure_fs;
		if ( ! is_object( $wp_affiliate_disclosure_fs ) || ! method_exists( $wp_affiliate_disclosure_fs, 'pricing_url' ) ) {
			return '';
		}
		try {
			$url = $wp_affiliate_disclosure_fs->pricing_url();
		} catch ( \Throwable $e ) {
			return '';
		}
		return is_string( $url ) ? $url : '';
	}

	/**
	 * The newest published post, for the empty-state scene (APP-31).
	 *
	 * @return array|null `id`, `title`, `url`.
	 */
	private function example_post() {
		$posts = get_posts(
			array(
				'post_type'        => 'post',
				'post_status'      => 'publish',
				'posts_per_page'   => 1,
				'orderby'          => 'date',
				'order'            => 'DESC',
				'suppress_filters' => true,
				'no_found_rows'    => true,
			)
		);
		if ( empty( $posts ) || ! $posts[0] instanceof \WP_Post ) {
			return null;
		}
		$post  = $posts[0];
		$title = html_entity_decode( wp_strip_all_tags( $post->post_title ), ENT_QUOTES, 'UTF-8' );
		if ( '' === $title ) {
			/* translators: %d: post ID. */
			$title = sprintf( __( 'Untitled (%d)', 'wp-affiliate-disclosure' ), $post->ID );
		}
		return array(
			'id'    => (int) $post->ID,
			'title' => $title,
			'url'   => (string) get_permalink( $post ),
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
			'title'      => 'wpadc_info',
			'type'       => 'object',
			'properties' => array(
				'plugin_version' => array(
					'type' => 'string',
				),
				'wp_version' => array(
					'type' => 'string',
				),
				'php_version' => array(
					'type' => 'string',
				),
				'active_rules_count' => array(
					'type' => 'integer',
				),
				'freemius_plan' => array(
					'type' => 'string',
				),
				'namespace_loaded' => array(
					'type' => 'boolean',
				),
				'rest_namespace' => array(
					'type' => 'string',
				),
				'limits' => array(
					'type' => 'object',
				),
				'published_counts' => array(
					'type' => 'object',
				),
				'post_types' => array(
					'type' => 'array',
				),
				'upgrade_url' => array(
					'type' => 'string',
				),
				'wp_supported' => array(
					'type' => 'boolean',
				),
				'install_type' => array(
					'type' => 'string',
				),
				'example_post' => array(
					'type' => array( 'object', 'null' ),
				),
			),
		);
	}

	/**
	 * Count published disclosure rules.
	 *
	 * @return int
	 */
	private function get_active_rules_count(): int {
		$count = wp_count_posts( 'wpadc' );

		if ( ! $count instanceof stdClass || ! isset( $count->publish ) ) {
			return 0;
		}

		return (int) $count->publish;
	}

	/**
	 * Determine Freemius plan.
	 *
	 * @return string
	 */
	private function get_freemius_plan(): string {
		if ( function_exists( 'wp_affiliate_disclosure_fs' ) && wp_affiliate_disclosure_fs()->can_use_premium_code() ) {
			return 'premium';
		}

		return 'free';
	}
}
