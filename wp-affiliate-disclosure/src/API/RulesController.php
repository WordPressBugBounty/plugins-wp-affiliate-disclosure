<?php
/**
 * REST API controller for disclosure rules.
 *
 * @package WP_Affiliate_Disclosure
 */

declare(strict_types=1);

namespace WPADC\API;

defined( 'ABSPATH' ) || exit;

use WP_Error;
use WP_Post;
use WP_Query;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WPADC\Compat\VersionGate;
use WPADC\Disclosure\CountCache;
use WPADC\Disclosure\MatchCounter;
use WPADC\Disclosure\RuleRepository;
use WPADC\Disclosure\RuleStore;
use WPADC\Disclosure\RuleSummary;
use WPADC\Disclosure\RuleValidator;
use WPADC\Styling\ColorSanitizer;
use WPADC\Styling\StyleResolver;

/**
 * Handles full CRUD on /wpadc/v1/rules.
 */
final class RulesController extends WP_REST_Controller {

	/** Request defaults and limits of 2.0. */
	const BEHAVIOUR_20 = '2.0';

	/** Request defaults and limits of 1.5 (below the floor, FLR-9). */
	const BEHAVIOUR_15 = '1.5';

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
	protected $rest_base = 'rules';

	/**
	 * Allowed placement values (owned by Rule::PLACEMENTS, fix 04.2).
	 *
	 * @var string[]
	 */
	private $valid_placements = \WPADC\Disclosure\Rule::PLACEMENTS;

	/**
	 * Premium-only placement values (after-paragraph, shortcode, widget; owned by Tier).
	 *
	 * @var string[]
	 */
	private $premium_placements = \WPADC\Compat\Tier::PREMIUM_PLACEMENTS;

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
					'args'                => $this->get_collection_params(),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_rule' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/reorder',
			array(
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'reorder_rules' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => array(
						'id' => array(
							'description'       => __( 'Disclosure rule ID.', 'wp-affiliate-disclosure' ),
							'type'              => 'integer',
							'sanitize_callback' => 'absint',
							'validate_callback' => 'rest_validate_request_arg',
							'required'          => true,
						),
					),
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'update_rule' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_rule' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);

		// API-8 is a 2.0 route: not registered below the floor (FLR-9).
		if ( VersionGate::is_supported() ) {
			register_rest_route(
				$this->namespace,
				'/' . $this->rest_base . '/(?P<id>[\d]+)/duplicate',
				array(
					array(
						'methods'             => WP_REST_Server::CREATABLE,
						'callback'            => array( $this, 'duplicate_rule' ),
						'permission_callback' => array( $this, 'permissions_check' ),
					),
				)
			);
		}
	}

	/**
	 * Capability check (also returns 401 vs 403 differentiated by WP core).
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|WP_Error
	 */
	public function permissions_check( $request ) {
		if ( ! is_user_logged_in() ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'You must be logged in to manage disclosure rules.', 'wp-affiliate-disclosure' ),
				array( 'status' => 401 )
			);
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'You do not have permission to manage disclosure rules.', 'wp-affiliate-disclosure' ),
				array( 'status' => 403 )
			);
		}
		return true;
	}

	/* ------------------------------------------------------------------ */
	/* Read endpoints                                                     */
	/* ------------------------------------------------------------------ */

	/**
	 * List rules.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function get_items( $request ): WP_REST_Response {
		$page     = max( 1, (int) $request->get_param( 'page' ) );
		$per_page = min( 100, max( 1, (int) $request->get_param( 'per_page' ) ) );
		$status   = (string) $request->get_param( 'status' );
		$status   = '' === $status ? $this->rules()['list_status'] : $status;

		// ENG-4 order over every non-trash rule; the page is a slice of it.
		$order = $this->order_map();
		$ids   = array_keys( $order );
		if ( 'any' !== $status ) {
			$ids = array_values(
				array_filter(
					$ids,
					static function ( $id ) use ( $status ) {
						return get_post_status( $id ) === $status;
					}
				)
			);
		}
		$total = count( $ids );
		$slice = array_slice( $ids, ( $page - 1 ) * $per_page, $per_page );

		$cache = CountCache::get();
		$stale = CountCache::is_stale();
		$rules = array();
		foreach ( $slice as $id ) {
			$post = get_post( $id );
			if ( $post instanceof WP_Post ) {
				$rules[] = $this->prepare_rule( $post, $order, $cache, $stale );
			}
		}

		$response = new WP_REST_Response( $rules, 200 );
		$response->header( 'X-WP-Total', $total );
		$response->header( 'X-WP-TotalPages', (int) ceil( $total / $per_page ) );

		return $response;
	}

	/**
	 * Get one rule.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_item( $request ) {
		$post = get_post( (int) $request->get_param( 'id' ) );

		if ( ! $post instanceof WP_Post || 'wpadc' !== $post->post_type || 'trash' === $post->post_status ) {
			return $this->not_found_error();
		}

		return new WP_REST_Response( $this->prepare_rule( $post ), 200 );
	}

	/* ------------------------------------------------------------------ */
	/* Behaviour (2.0 / 1.5)                                              */
	/* ------------------------------------------------------------------ */

	/**
	 * Which request defaults, limits and response shape the routes use: `2.0`,
	 * or `1.5` for API clients below the floor (FLR-9).
	 *
	 * @return string
	 */
	protected function behaviour(): string {
		return VersionGate::is_supported() ? self::BEHAVIOUR_20 : self::BEHAVIOUR_15;
	}

	/**
	 * The defaults and limits of the current behaviour, in one place.
	 *
	 * - `list_status`: status `GET /rules` lists when the request sends none.
	 * - `create_status`: status of a new rule when the body sends none.
	 * - `limit_status`: statuses the free one-rule limit counts (`any` = every
	 *   status except trash and auto-draft). Below the floor too since 2.0
	 *   (security review S5): 1.5 counted published rules only, and 2.0
	 *   renders every Live rule on every tier (ENG-8).
	 * - `eng5`: ENG-5 validation and the API-14 field maps (2.0), or the 1.5
	 *   checks (first error, 403 without a field map).
	 * - `draft_fast_path`: `{status:"draft"}` alone writes only the status (ENG-3).
	 * - `free_priority`: whether a free site may set `priority`.
	 * - `free_reorder`: whether a free site may reorder.
	 *
	 * @return array
	 */
	private function rules(): array {
		if ( self::BEHAVIOUR_15 === $this->behaviour() ) {
			return array(
				'list_status'     => 'publish',
				'create_status'   => 'publish',
				'limit_status'    => 'any',
				'eng5'            => false,
				'draft_fast_path' => false,
				'free_priority'   => true,
				'free_reorder'    => true,
			);
		}
		return array(
			'list_status'     => 'any',
			'create_status'   => 'draft',
			'limit_status'    => 'any',
			'eng5'            => true,
			'draft_fast_path' => true,
			'free_priority'   => false,
			'free_reorder'    => false,
		);
	}

	/* ------------------------------------------------------------------ */
	/* Create / Update / Delete / Reorder                                 */
	/* ------------------------------------------------------------------ */

	/**
	 * Create a rule.
	 */
	public function create_rule( $request ) {
		$rules   = $this->rules();
		$body    = $this->get_json_body( $request );
		$premium = $this->user_can_use_premium();

		if ( ! $premium && ! $rules['free_priority'] ) {
			unset( $body['priority'] ); // Ignored on free (ENG-6).
		}

		if ( $rules['eng5'] ) {
			// Free one-rule limit (ENG-6): a Draft counts.
			if ( ! $premium && $this->count_rules( $rules['limit_status'] ) >= \WPADC\Compat\Tier::FREE_RULE_LIMIT ) {
				return $this->rule_limit_error();
			}

			$status = isset( $body['status'] ) ? $body['status'] : $rules['create_status'];
			$errors = RuleValidator::validate( $body, null, 'publish' === $status );
			if ( ! empty( $errors ) ) {
				return $this->invalid_param_error( $errors );
			}
			if ( ! $premium ) {
				$violations = RuleValidator::premium_violations( $body, null );
				if ( ! empty( $violations ) ) {
					return $this->premium_required_error( $violations );
				}
			}
		} else {
			if ( empty( $body['title'] ) || ! is_string( $body['title'] ) ) {
				return $this->invalid_param_error( array( 'title' => __( 'Title is required.', 'wp-affiliate-disclosure' ) ) );
			}
			if ( ! isset( $body['statement'] ) ) {
				$body['statement'] = '';
			}
			$errors = $this->validate_payload_15( $body );
			if ( ! empty( $errors ) ) {
				return $this->invalid_param_error( $errors );
			}
			$tier_error = $this->free_tier_error_15( $body, true );
			if ( $tier_error ) {
				return $tier_error;
			}
			$status = isset( $body['status'] ) ? $body['status'] : $rules['create_status'];
		}

		// Body values over the defaults, so omitted fields keep their defaults.
		$values           = $this->payload_to_meta_values( $body, RuleStore::defaults() );
		$values['title']  = sanitize_text_field( (string) $body['title'] );
		$values['status'] = 'publish' === $status ? 'publish' : 'draft';
		if ( ! isset( $body['priority'] ) ) {
			// New rule order (ENG-4): after every non-trash rule.
			$values['priority'] = RuleRepository::next_priority();
		}

		$id = RuleStore::create( $values );
		if ( is_wp_error( $id ) ) {
			return new WP_Error( 'wpadc_create_failed', __( 'Failed to create rule.', 'wp-affiliate-disclosure' ), array( 'status' => 500 ) );
		}
		if ( ! $premium && $this->over_free_limit_after_create( (int) $id ) ) {
			wp_delete_post( (int) $id, true );
			return $this->rule_limit_error();
		}
		$this->write_label_and_mode( $id, $body );
		if ( $rules['eng5'] && ! ( isset( $body['style'] ) && is_array( $body['style'] ) && isset( $body['style']['mode'] ) ) ) {
			// A 2.0 create with no style mode (API-3): the site style, or own when the body carries own style values (the style meta as sent). Below the floor no mode is written (1.5).
			update_post_meta( $id, StyleResolver::META_MODE, self::default_style_mode( $body ) );
		}

		\WPADC\Styling\CssGenerator::flush();

		return new WP_REST_Response( $this->prepare_rule( get_post( $id ) ), 201 );
	}

	/**
	 * Update a rule.
	 */
	public function update_rule( $request ) {
		$id   = (int) $request->get_param( 'id' );
		$post = get_post( $id );
		if ( ! $post instanceof WP_Post || 'wpadc' !== $post->post_type ) {
			return $this->not_found_error();
		}

		$rules   = $this->rules();
		$body    = $this->get_json_body( $request );
		$premium = $this->user_can_use_premium();

		// Turn off (ENG-3): `{status:"draft"}` alone writes only the status,
		// with no validation and no limit.
		if ( $rules['draft_fast_path'] && array( 'status' => 'draft' ) === $body ) {
			if ( 'draft' !== $post->post_status ) {
				$result = wp_update_post( array( 'ID' => $id, 'post_status' => 'draft' ), true );
				if ( is_wp_error( $result ) ) {
					return new WP_Error( 'wpadc_update_failed', __( 'Failed to update rule.', 'wp-affiliate-disclosure' ), array( 'status' => 500 ) );
				}
			}
			return new WP_REST_Response( $this->prepare_rule( get_post( $id ) ), 200 );
		}

		if ( ! $premium && ! $rules['free_priority'] ) {
			unset( $body['priority'] ); // Ignored on free (ENG-6).
		}

		$stored = RuleStore::values( $id );

		if ( $rules['eng5'] ) {
			// Free: one Live rule (ENG-6). Turning on a Draft while another rule
			// is Live is refused, as below the floor (security review R2-F3).
			// Turn off and Delete stay open.
			if ( ! $premium && isset( $body['status'] ) && 'publish' === $body['status']
				&& 'publish' !== $post->post_status && $this->count_rules( 'publish' ) >= \WPADC\Compat\Tier::FREE_RULE_LIMIT ) {
				return $this->rule_limit_error();
			}

			$status = isset( $body['status'] ) ? $body['status'] : $post->post_status;
			$errors = RuleValidator::validate( $body, $stored, 'publish' === $status );
			if ( ! empty( $errors ) ) {
				return $this->invalid_param_error( $errors );
			}
			if ( ! $premium ) {
				$violations = RuleValidator::premium_violations( $body, $stored );
				if ( ! empty( $violations ) ) {
					return $this->premium_required_error( $violations );
				}
			}
		} else {
			$errors = $this->validate_payload_15( $body );
			if ( ! empty( $errors ) ) {
				return $this->invalid_param_error( $errors );
			}
			$tier_error = $this->free_tier_error_15( $body, false, $post );
			if ( $tier_error ) {
				return $tier_error;
			}
		}

		// Body values over the stored ones (style shallow-merged, arrays replaced).
		$merged = $this->payload_to_meta_values( $body, $stored );
		unset( $merged['title'], $merged['status'], $merged['style_mode'] );
		if ( isset( $body['title'] ) && is_string( $body['title'] ) ) {
			$merged['title'] = sanitize_text_field( $body['title'] );
		}

		RuleStore::update( $id, $merged );
		$this->write_label_and_mode( $id, $body );

		if ( isset( $body['status'] ) && in_array( $body['status'], array( 'publish', 'draft' ), true ) && get_post_status( $id ) !== $body['status'] ) {
			wp_update_post( array( 'ID' => $id, 'post_status' => $body['status'] ) );
		}

		\WPADC\Styling\CssGenerator::flush();

		return new WP_REST_Response( $this->prepare_rule( get_post( $id ) ), 200 );
	}

	/**
	 * Duplicate a rule (API-8): every `_wpadc_` meta copied, a new Draft named
	 * "<name> (copy)" ("(copy 2)", "(copy 3)" while the name is taken), at the
	 * end of the order.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function duplicate_rule( $request ) {
		$post = get_post( (int) $request->get_param( 'id' ) );
		if ( ! $post instanceof WP_Post || 'wpadc' !== $post->post_type || 'trash' === $post->post_status ) {
			return $this->not_found_error();
		}

		if ( ! $this->user_can_use_premium() && $this->count_rules( 'any' ) >= \WPADC\Compat\Tier::FREE_RULE_LIMIT ) {
			return $this->rule_limit_error();
		}

		$taken = array();
		foreach ( (array) get_posts(
			array(
				'post_type'        => 'wpadc',
				'post_status'      => 'any',
				'posts_per_page'   => -1,
				'no_found_rows'    => true,
				'suppress_filters' => true,
			)
		) as $other ) {
			$taken[] = $other->post_title;
		}
		$title = $post->post_title . ' ' . __( '(copy)', 'wp-affiliate-disclosure' );
		for ( $n = 2; in_array( $title, $taken, true ); $n++ ) {
			/* translators: %d: copy number, from 2. */
			$title = $post->post_title . ' ' . sprintf( __( '(copy %d)', 'wp-affiliate-disclosure' ), $n );
		}

		$meta = array();
		foreach ( (array) get_post_meta( $post->ID ) as $key => $values ) {
			if ( 0 === strpos( (string) $key, '_wpadc_' ) && is_array( $values ) && isset( $values[0] ) ) {
				$meta[ $key ] = maybe_unserialize( $values[0] );
			}
		}
		$meta[ RuleRepository::PRIORITY_KEY ] = RuleRepository::next_priority();

		$id = wp_insert_post(
			wp_slash(
				array(
					'post_type'   => 'wpadc',
					'post_status' => 'draft',
					'post_title'  => $title,
					'meta_input'  => $meta,
				)
			),
			true
		);
		if ( is_wp_error( $id ) || ! $id ) {
			return new WP_Error( 'wpadc_create_failed', __( 'Failed to create rule.', 'wp-affiliate-disclosure' ), array( 'status' => 500 ) );
		}

		\WPADC\Styling\CssGenerator::flush();

		return new WP_REST_Response( $this->prepare_rule( get_post( $id ) ), 201 );
	}

	/**
	 * Delete a rule (never blocked by a free-tier limit, ENG-6).
	 */
	public function delete_rule( $request ) {
		$id   = (int) $request->get_param( 'id' );
		$post = get_post( $id );
		if ( ! $post instanceof WP_Post || 'wpadc' !== $post->post_type ) {
			return $this->not_found_error();
		}

		$payload = $this->prepare_rule( $post );

		$result = wp_delete_post( $id, true );
		if ( ! $result ) {
			return new WP_Error( 'wpadc_delete_failed', __( 'Failed to delete rule.', 'wp-affiliate-disclosure' ), array( 'status' => 500 ) );
		}

		\WPADC\Styling\CssGenerator::flush();

		return new WP_REST_Response( $payload, 200 );
	}

	/**
	 * Reorder rules (premium only in 2.0, API-9).
	 */
	public function reorder_rules( $request ) {
		$rules = $this->rules();
		if ( ! $rules['free_reorder'] && ! $this->user_can_use_premium() ) {
			return new WP_Error(
				'wpadc_premium_required',
				__( 'Changing the rule order is a Premium feature.', 'wp-affiliate-disclosure' ),
				array( 'status' => 403 )
			);
		}

		$body = $this->get_json_body( $request );

		if ( empty( $body['order'] ) || ! is_array( $body['order'] ) ) {
			return $this->invalid_param_error( array( 'order' => __( 'Missing or invalid order array.', 'wp-affiliate-disclosure' ) ) );
		}

		// Two-pass validation: verify ALL ids are wpadc posts before any write.
		$validated = array();
		foreach ( $body['order'] as $idx => $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['id'], $entry['priority'] ) ) {
				return $this->invalid_param_error( array(
					/* translators: %d: zero-based index of the entry in the order array. */
					'order' => sprintf( __( 'Entry at index %d must include id and priority.', 'wp-affiliate-disclosure' ), $idx ),
				) );
			}
			$rid = (int) $entry['id'];
			$pri = (int) $entry['priority'];
			if ( $rid <= 0 ) {
				return $this->invalid_param_error( array( 'order' => __( 'Invalid id in order array.', 'wp-affiliate-disclosure' ) ) );
			}
			$post = get_post( $rid );
			if ( ! $post instanceof WP_Post || 'wpadc' !== $post->post_type ) {
				return $this->invalid_param_error( array(
					/* translators: %d: post ID. */
					'order' => sprintf( __( 'Post %d is not a disclosure rule.', 'wp-affiliate-disclosure' ), $rid ),
				) );
			}
			$validated[] = array( 'id' => $rid, 'priority' => $pri );
		}

		// Second pass — apply. The entries' order (by the given priority, then
		// by position in the array) is rewritten as priorities 1..n (ENG-4).
		foreach ( $validated as $idx => $entry ) {
			$validated[ $idx ]['index'] = $idx;
		}
		usort(
			$validated,
			static function ( $a, $b ) {
				if ( $a['priority'] !== $b['priority'] ) {
					return $a['priority'] < $b['priority'] ? -1 : 1;
				}
				return $a['index'] < $b['index'] ? -1 : 1;
			}
		);
		$ordered_ids = array_values( array_unique( array_column( $validated, 'id' ) ) );
		RuleRepository::write_order( $ordered_ids );

		$updated_rules = array();
		foreach ( $ordered_ids as $idx => $rid ) {
			$updated_rules[] = array( 'id' => $rid, 'priority' => $idx + 1 );
		}

		\WPADC\Styling\CssGenerator::flush();

		return new WP_REST_Response(
			array(
				'updated' => count( $updated_rules ),
				'rules'   => $updated_rules,
			),
			200
		);
	}

	/* ------------------------------------------------------------------ */
	/* Limits and errors                                                  */
	/* ------------------------------------------------------------------ */

	/**
	 * Number of rules in the given status (`any` = every status except trash
	 * and auto-draft).
	 *
	 * @param string $status Post status or `any`.
	 * @return int
	 */
	private function count_rules( string $status ): int {
		$ids = get_posts(
			array(
				'post_type'        => 'wpadc',
				'post_status'      => $status,
				'posts_per_page'   => -1,
				'fields'           => 'ids',
				'no_found_rows'    => true,
				'suppress_filters' => true,
			)
		);
		return count( (array) $ids );
	}

	/**
	 * Whether a rule just created on free takes the site over the one-rule
	 * limit: the count before the insert has no lock, so two concurrent
	 * creates can both pass it (security review S5). The rules created
	 * first (lower IDs) keep their place; a later one is over the limit
	 * and the caller deletes it. Every status but trash and auto-draft
	 * counts, as in the check before the insert.
	 *
	 * @param int $id The rule just created.
	 * @return bool
	 */
	private function over_free_limit_after_create( int $id ): bool {
		$ids     = get_posts(
			array(
				'post_type'        => 'wpadc',
				'post_status'      => 'any',
				'posts_per_page'   => -1,
				'fields'           => 'ids',
				'no_found_rows'    => true,
				'suppress_filters' => true,
			)
		);
		$earlier = 0;
		foreach ( (array) $ids as $other ) {
			if ( (int) $other < $id ) {
				++$earlier;
			}
		}
		return $earlier >= \WPADC\Compat\Tier::FREE_RULE_LIMIT;
	}

	/**
	 * 403 `wpadc_rule_limit` (free, second rule).
	 *
	 * @return WP_Error
	 */
	private function rule_limit_error(): WP_Error {
		return new WP_Error(
			'wpadc_rule_limit',
			__( 'Free version is limited to 1 disclosure rule. Upgrade to Pro for unlimited rules.', 'wp-affiliate-disclosure' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * 403 `wpadc_premium_required` with the API-14 field map.
	 *
	 * @param array $params Field => message.
	 * @return WP_Error
	 */
	private function premium_required_error( array $params ): WP_Error {
		return new WP_Error(
			'wpadc_premium_required',
			(string) reset( $params ),
			array(
				'status'  => 403,
				'params'  => $params,
				'premium' => array_fill_keys( array_keys( $params ), true ),
			)
		);
	}

	/**
	 * 1.5 payload checks (below the floor only, FLR-9). Returns {field => message}.
	 *
	 * @param array $body JSON payload.
	 * @return array
	 */
	private function validate_payload_15( $body ): array {
		$errors = array();

		// D-46 (security low 3): a non-string text would reach wp_kses_post() and fail on PHP 8.
		if ( isset( $body['statement'] ) && ! is_string( $body['statement'] ) ) {
			$errors['statement'] = __( 'statement must be a string.', 'wp-affiliate-disclosure' );
		}
		if ( isset( $body['title'] ) && ! is_string( $body['title'] ) ) {
			$errors['title'] = __( 'title must be a string.', 'wp-affiliate-disclosure' );
		}

		if ( isset( $body['placement'] ) ) {
			if ( ! is_array( $body['placement'] ) ) {
				$errors['placement'] = __( 'placement must be an array of strings.', 'wp-affiliate-disclosure' );
			} else {
				foreach ( $body['placement'] as $p ) {
					if ( ! in_array( $p, $this->valid_placements, true ) ) {
						$errors['placement'] = sprintf(
							/* translators: %s: comma-separated list of valid placements. */
							__( 'Invalid placement value. Must be one of: %s.', 'wp-affiliate-disclosure' ),
							implode( ', ', $this->valid_placements )
						);
						break;
					}
				}
			}
		}

		if ( isset( $body['post_types'] ) ) {
			if ( ! is_array( $body['post_types'] ) ) {
				$errors['post_types'] = __( 'post_types must be an array.', 'wp-affiliate-disclosure' );
			} elseif ( empty( $body['post_types'] ) ) {
				$errors['post_types'] = __( 'post_types must contain at least one post type.', 'wp-affiliate-disclosure' );
			} else {
				foreach ( $body['post_types'] as $pt ) {
					if ( ! is_string( $pt ) || '' === $pt ) {
						$errors['post_types'] = __( 'Invalid post type value.', 'wp-affiliate-disclosure' );
						break;
					}
				}
			}
		}

		if ( isset( $body['condition'] ) && ! in_array( $body['condition'], array( 'none', 'ids', 'taxonomy' ), true ) ) {
			$errors['condition'] = __( 'condition must be one of: none, ids, taxonomy.', 'wp-affiliate-disclosure' );
		}

		if ( isset( $body['advanced_filter'] ) && ! in_array( $body['advanced_filter'], array( 'none', 'exclude_ids', 'exclude_taxonomy' ), true ) ) {
			$errors['advanced_filter'] = __( 'advanced_filter must be one of: none, exclude_ids, exclude_taxonomy.', 'wp-affiliate-disclosure' );
		}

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

		if ( isset( $body['style'] ) ) {
			if ( ! is_array( $body['style'] ) ) {
				$errors['style'] = __( 'style must be an object.', 'wp-affiliate-disclosure' );
			} else {
				$style = $body['style'];
				if ( isset( $style['preset'] ) && '' !== $style['preset'] && ! in_array( $style['preset'], array( 'minimal', 'boxed', 'banner', 'inline', 'match', 'custom' ), true ) ) {
					$errors['style.preset'] = __( 'Invalid preset value.', 'wp-affiliate-disclosure' );
				}
				if ( isset( $style['mode'] ) && ! in_array( $style['mode'], array( StyleResolver::MODE_SITE, StyleResolver::MODE_OWN ), true ) ) {
					$errors['style.mode'] = __( 'style.mode must be one of: site, own.', 'wp-affiliate-disclosure' );
				}
				if ( isset( $style['bg_color'] ) && '' !== $style['bg_color'] && '' === ColorSanitizer::sanitize( $style['bg_color'] ) ) {
					$errors['style.bg_color'] = __( "Invalid color. Expected hex color (e.g., #ff0000) or the literal token 'transparent'.", 'wp-affiliate-disclosure' );
				}
				foreach ( array( 'text_color', 'border_color' ) as $ck ) {
					// A non-string reaches sanitize_hex_color()'s preg_match() and fails on PHP 8 (security review S4).
					if ( isset( $style[ $ck ] ) && '' !== $style[ $ck ] && ( ! is_string( $style[ $ck ] ) || ! is_string( sanitize_hex_color( $style[ $ck ] ) ) ) ) {
						$errors[ 'style.' . $ck ] = __( 'Invalid hex color.', 'wp-affiliate-disclosure' );
					}
				}
				if ( isset( $style['border_style'] ) && '' !== $style['border_style'] && ! in_array( $style['border_style'], array( 'solid', 'dashed', 'dotted', 'none' ), true ) ) {
					$errors['style.border_style'] = __( 'Invalid border style.', 'wp-affiliate-disclosure' );
				}
			}
		}

		return $errors;
	}

	/**
	 * 1.5 free-tier gating (below the floor only, FLR-9): the first limit hit,
	 * 403 without a field map. The rule limit counts every status on create
	 * (as at the floor), and an update that publishes a rule that is not Live
	 * is refused while another rule is Live (security review S5: 1.5 counted
	 * published rules on create only, so a Draft could be published beside
	 * a second Live rule).
	 *
	 * @param array        $body      Payload.
	 * @param bool         $is_create True if this is a create.
	 * @param WP_Post|null $post      The rule being updated (update only).
	 * @return WP_Error|null
	 */
	private function free_tier_error_15( $body, $is_create, $post = null ) {
		if ( $this->user_can_use_premium() ) {
			return null;
		}

		if ( $is_create && $this->count_rules( $this->rules()['limit_status'] ) >= \WPADC\Compat\Tier::FREE_RULE_LIMIT ) {
			return $this->rule_limit_error();
		}
		if ( ! $is_create && $post instanceof WP_Post && isset( $body['status'] ) && 'publish' === $body['status']
			&& 'publish' !== $post->post_status && $this->count_rules( 'publish' ) >= \WPADC\Compat\Tier::FREE_RULE_LIMIT ) {
			return $this->rule_limit_error();
		}

		if ( isset( $body['placement'] ) && is_array( $body['placement'] ) ) {
			foreach ( $body['placement'] as $p ) {
				if ( in_array( $p, $this->premium_placements, true ) ) {
					return new WP_Error( 'wpadc_premium_required', \WPADC\Compat\Tier::placement_message(), array( 'status' => 403 ) );
				}
			}
		}

		if ( isset( $body['post_types'] ) && is_array( $body['post_types'] ) && count( $body['post_types'] ) > 1 ) {
			return new WP_Error(
				'wpadc_premium_required',
				__( 'Targeting multiple post types requires the premium version.', 'wp-affiliate-disclosure' ),
				array( 'status' => 403 )
			);
		}

		if ( isset( $body['advanced_filter'] ) && 'none' !== $body['advanced_filter'] && '' !== $body['advanced_filter'] ) {
			return new WP_Error(
				'wpadc_premium_required',
				__( 'Advanced filtering requires the premium version.', 'wp-affiliate-disclosure' ),
				array( 'status' => 403 )
			);
		}

		return null;
	}


	/* ------------------------------------------------------------------ */
	/* Payload <-> Meta translation                                       */
	/* ------------------------------------------------------------------ */

	/**
	 * Convert REST payload into the values array consumed by update_settings().
	 * Performs shallow merge for style; replaces arrays wholesale.
	 *
	 * @param array $body            Payload from REST.
	 * @param array $current_values  Existing get_values() output (or empty for create).
	 * @return array
	 */
	private function payload_to_meta_values( $body, $current_values ): array {
		$values = is_array( $current_values ) ? $current_values : array();

		if ( isset( $body['statement'] ) ) {
			$values['disclosure_statement'] = wp_kses_post( $body['statement'] );
		}

		if ( isset( $body['placement'] ) && is_array( $body['placement'] ) ) {
			$values['statement_position'] = implode( ',', array_map( 'sanitize_key', $body['placement'] ) );
		}

		if ( isset( $body['post_types'] ) && is_array( $body['post_types'] ) ) {
			$values['post_type'] = implode( ',', array_map( 'sanitize_key', $body['post_types'] ) );
		}

		if ( isset( $body['condition'] ) ) {
			$values['condition'] = sanitize_key( $body['condition'] );
		}

		if ( isset( $body['condition_targets'] ) && is_array( $body['condition_targets'] ) ) {
			$cond = isset( $values['condition'] ) ? $values['condition'] : ( $body['condition'] ?? 'none' );
			$csv  = implode( ',', array_map( function ( $v ) { return is_int( $v ) || ctype_digit( (string) $v ) ? (string) (int) $v : sanitize_text_field( (string) $v ); }, $body['condition_targets'] ) );
			if ( 'ids' === $cond ) {
				$values['ids'] = $csv;
				$values['taxonomies'] = '';
			} elseif ( 'taxonomy' === $cond ) {
				$values['taxonomies'] = $csv;
				$values['ids'] = '';
			}
		}

		if ( isset( $body['advanced_filter'] ) ) {
			$values['advanced_filter'] = sanitize_key( $body['advanced_filter'] );
		}

		if ( isset( $body['advanced_filter_targets'] ) && is_array( $body['advanced_filter_targets'] ) ) {
			$af  = isset( $values['advanced_filter'] ) ? $values['advanced_filter'] : ( $body['advanced_filter'] ?? 'none' );
			$csv = implode( ',', array_map( function ( $v ) { return is_int( $v ) || ctype_digit( (string) $v ) ? (string) (int) $v : sanitize_text_field( (string) $v ); }, $body['advanced_filter_targets'] ) );
			if ( 'exclude_ids' === $af ) {
				$values['excludes_ids'] = $csv;
				$values['exclude_taxonomies'] = '';
			} elseif ( 'exclude_taxonomy' === $af ) {
				$values['exclude_taxonomies'] = $csv;
				$values['excludes_ids'] = '';
			}
		}

		// The theme content wrapper (APP-65); sanitized with the other meta in wpadcb_sanitize_meta_values().
		if ( isset( $body['content_parent_selector'] ) && is_string( $body['content_parent_selector'] ) ) {
			$values['content_parent_selector'] = $body['content_parent_selector'];
		}

		if ( isset( $body['priority'] ) ) {
			$values['priority'] = max( 1, (int) $body['priority'] );
		}

		if ( isset( $body['template_id'] ) ) {
			$values['template_id'] = sanitize_key( $body['template_id'] );
		}
		if ( isset( $body['template_variant'] ) ) {
			$values['template_variant'] = sanitize_key( $body['template_variant'] );
		}

		// style: shallow merge. `mode` is not a builder meta key; write_style_meta() stores it.
		if ( isset( $body['style'] ) && is_array( $body['style'] ) ) {
			$mode = isset( $body['style']['mode'] ) ? (string) $body['style']['mode'] : '';
			foreach ( $body['style'] as $k => $v ) {
				if ( 'mode' === $k ) {
					continue;
				}
				// Mode `site` leaves the stored style meta as it is (ENG-13).
				if ( StyleResolver::MODE_SITE === $mode ) {
					continue;
				}
				$values[ 'style_' . $k ] = $v;
			}
			if ( StyleResolver::MODE_OWN === $mode ) {
				// Own style (ENG-13): customize on, except No style (preset '') which turns it off.
				$preset = array_key_exists( 'preset', $body['style'] ) ? (string) $body['style']['preset'] : ( isset( $values['style_preset'] ) ? (string) $values['style_preset'] : '' );
				$values['customize_appearance'] = '' === $preset && array_key_exists( 'preset', $body['style'] ) ? 0 : 'on';
			}
		}

		return $values;
	}

	/**
	 * Style mode of a new rule whose body sends no `style.mode` (API-3):
	 * `own` when `style` carries own values (a preset, a colour, border or
	 * spacing: a 1.5-shaped client's `style:{preset:'boxed'}` keeps its
	 * preset), else `site`. Also the preview's default for a new draft (API-7).
	 *
	 * @param array $body Request body (REST field names).
	 * @return string StyleResolver::MODE_SITE or MODE_OWN.
	 */
	public static function default_style_mode( array $body ): string {
		$style = isset( $body['style'] ) && is_array( $body['style'] ) ? $body['style'] : array();
		foreach ( $style as $key => $value ) {
			if ( 'mode' !== $key && null !== $value && '' !== $value && false !== $value ) {
				return StyleResolver::MODE_OWN;
			}
		}
		return StyleResolver::MODE_SITE;
	}

	/**
	 * Write the 2.0 rule meta that is not a builder meta key (ENG-11, ENG-13):
	 * `_wpadc_label` (plain text, 60 characters) and `_wpadc_style_mode`.
	 * Mode `site` also clears `_wpadc_customize_appearance` to '' and leaves
	 * every other style meta as stored.
	 *
	 * @param int   $id   Rule ID.
	 * @param array $body Request body.
	 */
	private function write_label_and_mode( int $id, array $body ): void {
		if ( isset( $body['label'] ) && is_string( $body['label'] ) ) {
			update_post_meta( $id, StyleResolver::META_LABEL, wp_slash( StyleResolver::sanitize_label( $body['label'] ) ) );
		}

		if ( isset( $body['style'] ) && is_array( $body['style'] ) && isset( $body['style']['mode'] ) ) {
			$mode = StyleResolver::MODE_SITE === $body['style']['mode'] ? StyleResolver::MODE_SITE : StyleResolver::MODE_OWN;
			update_post_meta( $id, StyleResolver::META_MODE, $mode );
			if ( StyleResolver::MODE_SITE === $mode ) {
				update_post_meta( $id, $this->meta_key( 'customize_appearance' ), '' );
			}
		}
	}

	/* ------------------------------------------------------------------ */
	/* Response shaping                                                   */
	/* ------------------------------------------------------------------ */

	/**
	 * Prepare a rule response.
	 */
	private function prepare_rule( WP_Post $post, ?array $order = null, ?array $cache = null, ?bool $stale = null ): array {
		$priority = get_post_meta( $post->ID, $this->meta_key( 'priority' ), true );
		$condition = (string) get_post_meta( $post->ID, $this->meta_key( 'condition' ), true );
		$condition = '' === $condition ? 'none' : $condition;
		$adv_filter = (string) get_post_meta( $post->ID, $this->meta_key( 'advanced_filter' ), true );

		// condition_targets resolution.
		$condition_targets = array();
		if ( 'ids' === $condition ) {
			$condition_targets = $this->parse_csv_meta( $post->ID, 'ids', array() );
			$condition_targets = array_map( 'intval', $condition_targets );
		} elseif ( 'taxonomy' === $condition ) {
			$condition_targets = $this->parse_csv_meta( $post->ID, 'taxonomies', array() );
		}

		$adv_filter_targets = array();
		if ( 'exclude_ids' === $adv_filter ) {
			$adv_filter_targets = $this->parse_csv_meta( $post->ID, 'excludes_ids', array() );
			$adv_filter_targets = array_map( 'intval', $adv_filter_targets );
		} elseif ( 'exclude_taxonomy' === $adv_filter ) {
			$adv_filter_targets = $this->parse_csv_meta( $post->ID, 'exclude_taxonomies', array() );
		}

		$mode = (string) get_post_meta( $post->ID, StyleResolver::META_MODE, true );

		$rule = array(
			'id'                       => (int) $post->ID,
			'title'                    => $post->post_title,
			'label'                    => (string) get_post_meta( $post->ID, StyleResolver::META_LABEL, true ),
			'status'                   => $post->post_status,
			'statement'                => (string) get_post_meta( $post->ID, $this->meta_key( 'disclosure_statement' ), true ),
			'placement'                => $this->parse_csv_meta( $post->ID, 'statement_position', array( 'before-content' ) ),
			'position'                 => $this->parse_csv_meta( $post->ID, 'statement_position', array( 'before-content' ) ), // legacy alias
			'post_types'               => $this->parse_csv_meta( $post->ID, 'post_type', array( 'post' ) ),
			'condition'                => $condition,
			'condition_targets'        => $condition_targets,
			'advanced_filter'          => '' === $adv_filter ? 'none' : $adv_filter,
			'advanced_filter_targets'  => $adv_filter_targets,
			'content_parent_selector'  => (string) get_post_meta( $post->ID, $this->meta_key( 'content_parent_selector' ), true ),
			'style'                    => array(
				'mode'          => StyleResolver::MODE_SITE === $mode ? StyleResolver::MODE_SITE : StyleResolver::MODE_OWN,
				'preset'        => (string) get_post_meta( $post->ID, $this->meta_key( 'style_preset' ), true ),
				'bg_color'      => (string) get_post_meta( $post->ID, $this->meta_key( 'style_bg_color' ), true ),
				'text_color'    => (string) get_post_meta( $post->ID, $this->meta_key( 'style_text_color' ), true ),
				'border_color'  => (string) get_post_meta( $post->ID, $this->meta_key( 'style_border_color' ), true ),
				'border_style'  => (string) get_post_meta( $post->ID, $this->meta_key( 'style_border_style' ), true ),
				'border_width'  => (int) get_post_meta( $post->ID, $this->meta_key( 'style_border_width' ), true ),
				'border_radius' => (int) get_post_meta( $post->ID, $this->meta_key( 'style_border_radius' ), true ),
				'padding_y'     => (int) get_post_meta( $post->ID, $this->meta_key( 'style_padding_y' ), true ),
				'padding_x'     => (int) get_post_meta( $post->ID, $this->meta_key( 'style_padding_x' ), true ),
				'margin_y'      => (int) get_post_meta( $post->ID, $this->meta_key( 'style_margin_y' ), true ),
				'margin_x'      => (int) get_post_meta( $post->ID, $this->meta_key( 'style_margin_x' ), true ),
			),
			'template_id'              => (string) get_post_meta( $post->ID, $this->meta_key( 'template_id' ), true ),
			'template_variant'         => (string) get_post_meta( $post->ID, $this->meta_key( 'template_variant' ), true ),
			'priority'                 => '' === $priority ? 1 : (int) $priority,
			'date_created'             => mysql_to_rfc3339( $post->post_date ),
			'date_modified'            => mysql_to_rfc3339( $post->post_modified ),
		);

		// Below the floor the rule has the 1.5 shape: none of the 2.0 fields (FLR-9).
		if ( self::BEHAVIOUR_15 === $this->behaviour() ) {
			unset( $rule['label'], $rule['content_parent_selector'], $rule['style']['mode'] );
			return $rule;
		}

		// The name as typed: the title is stored through esc_attr() (1.5 did too), so "Brew & Bean" is stored as "Brew &amp; Bean". Storage stays; the 2.0 shape decodes it like the summary, picker and resolve routes (bug 4).
		$rule['title'] = wp_specialchars_decode( $post->post_title, ENT_QUOTES );

		$order = null === $order ? $this->order_map() : $order;
		$cache = null === $cache ? CountCache::get() : $cache;
		$stale = null === $stale ? CountCache::is_stale() : $stale;

		$rule['order']   = isset( $order[ $post->ID ] ) ? $order[ $post->ID ] : 0;
		$rule['summary'] = RuleSummary::sentence( $rule );
		$rule['counts']  = $this->counts_for( $rule, $cache, $stale );

		return $rule;
	}

	/**
	 * 1-based ENG-4 position of every non-trash rule: priority ascending, then
	 * ID ascending, rules without a priority after the ranked ones by ID.
	 *
	 * @return array<int,int> Rule ID => position, in order.
	 */
	public static function order_map(): array {
		$ids = get_posts(
			array(
				'post_type'        => 'wpadc',
				'post_status'      => 'any', // Every status except trash and auto-draft.
				'posts_per_page'   => -1,
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'fields'           => 'ids',
				'no_found_rows'    => true,
				'suppress_filters' => true,
			)
		);

		$ranked   = array();
		$unranked = array();
		foreach ( array_map( 'intval', (array) $ids ) as $id ) {
			if ( metadata_exists( 'post', $id, RuleRepository::PRIORITY_KEY ) ) {
				$ranked[] = array(
					'id'       => $id,
					'priority' => (int) get_post_meta( $id, RuleRepository::PRIORITY_KEY, true ),
				);
			} else {
				$unranked[] = array( 'id' => $id );
			}
		}
		usort( $ranked, array( RuleRepository::class, 'compare' ) );

		$map = array();
		foreach ( array_merge( $ranked, $unranked ) as $row ) {
			$map[ $row['id'] ] = count( $map ) + 1;
		}
		return $map;
	}

	/**
	 * The APP-17 "Used on" text: "1 post", "12 posts", "1,000+ posts"; the noun
	 * is "page(s)" when the rule's only post type is `page`.
	 *
	 * @param array $rule    Rule response fields.
	 * @param array $display MatchCounter::display() result.
	 * @return string
	 */
	public static function short_label( array $rule, array $display ): string {
		$number     = (int) $display['number'];
		$label      = (string) $display['label'];
		$post_types = isset( $rule['post_types'] ) ? (array) $rule['post_types'] : array();

		if ( array( 'page' ) === array_values( $post_types ) ) {
			/* translators: %s: number of pages, formatted. */
			return sprintf( _n( '%s page', '%s pages', $number, 'wp-affiliate-disclosure' ), $label );
		}
		/* translators: %s: number of posts, formatted. */
		return sprintf( _n( '%s post', '%s posts', $number, 'wp-affiliate-disclosure' ), $label );
	}

	/**
	 * The `counts` block of a rule (API-1): the last cache, never a computation.
	 * A Live rule shows `shows`, any other status shows `targets`.
	 *
	 * @param array $rule  Rule response fields.
	 * @param array $cache CountCache::get().
	 * @param bool  $stale Whether the cache is older than the data version (or missing).
	 * @return array
	 */
	private function counts_for( array $rule, array $cache, bool $stale ): array {
		$row = isset( $cache['by_rule'][ (string) $rule['id'] ] ) ? $cache['by_rule'][ (string) $rule['id'] ] : array();
		$row = array_merge(
			array(
				'shows'           => 0,
				'targets'         => 0,
				'per_placement'   => array(),
				'example_post_id' => 0,
			),
			$row
		);

		$count   = 'publish' === $rule['status'] ? (int) $row['shows'] : (int) $row['targets'];
		$display = MatchCounter::display( $count );
		$example = (int) $row['example_post_id'];
		$url     = $example > 0 ? get_permalink( $example ) : '';

		return array(
			'shows'           => (int) $row['shows'],
			'targets'         => (int) $row['targets'],
			'number'          => $display['number'],
			'label'           => $display['label'],
			'short'           => $this->short_label( $rule, $display ),
			'per_placement'   => (object) (array) $row['per_placement'],
			'example_post_id' => $example,
			'example_url'     => is_string( $url ) ? $url : '',
			'stale'           => $stale,
		);
	}

	/* ------------------------------------------------------------------ */
	/* Helpers                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Get JSON body (REST infra normally parses this; fallback for raw input).
	 */
	private function get_json_body( $request ): array {
		$body = $request->get_json_params();
		if ( ! is_array( $body ) ) {
			$body = $request->get_params();
		}
		return is_array( $body ) ? $body : array();
	}

	/**
	 * Build a 400 response with the spec's params shape.
	 *
	 * @param array $params Field => message map.
	 * @return WP_Error
	 */
	private function invalid_param_error( array $params ): WP_Error {
		return new WP_Error(
			'rest_invalid_param',
			/* translators: %s: comma-separated list of parameter names. */
			sprintf( __( 'Invalid parameter(s): %s', 'wp-affiliate-disclosure' ), implode( ', ', array_keys( $params ) ) ),
			array(
				'status' => 400,
				'params' => $params,
			)
		);
	}

	/**
	 * Build a 404 response.
	 */
	private function not_found_error(): WP_Error {
		return new WP_Error(
			'rest_not_found',
			__( 'No disclosure rule found with that ID.', 'wp-affiliate-disclosure' ),
			array( 'status' => 404 )
		);
	}


	/**
	 * Whether the current installation can use premium code.
	 */
	private function user_can_use_premium(): bool {
		return \WPADC\Compat\Tier::is_premium();
	}

	/**
	 * Get collection params.
	 */
	public function get_collection_params(): array {
		return array(
			'status' => array(
				'description'       => __( 'Rule post status. Defaults to any.', 'wp-affiliate-disclosure' ),
				'type'              => 'string',
				'enum'              => array( 'publish', 'draft', 'any' ),
				'sanitize_callback' => 'sanitize_key',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'per_page' => array(
				'description'       => __( 'Maximum number of rules to return.', 'wp-affiliate-disclosure' ),
				'type'              => 'integer',
				'default'           => 20,
				'minimum'           => 1,
				'maximum'           => 100,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'page' => array(
				'description'       => __( 'Current page of results.', 'wp-affiliate-disclosure' ),
				'type'              => 'integer',
				'default'           => 1,
				'minimum'           => 1,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
		);
	}

	/**
	 * Public schema.
	 */
	public function get_item_schema(): array {
		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'wpadc_rule',
			'type'       => 'object',
			'properties' => array(
				'id'                       => array( 'type' => 'integer' ),
				'title'                    => array( 'type' => 'string' ),
				'label'                    => array( 'type' => 'string' ),
				'content_parent_selector'  => array( 'type' => 'string', 'maxLength' => 200 ),
				'status'                   => array( 'type' => 'string' ),
				'statement'                => array( 'type' => 'string' ),
				'placement'                => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
				'post_types'               => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
				'condition'                => array( 'type' => 'string' ),
				'condition_targets'        => array( 'type' => 'array' ),
				'advanced_filter'          => array( 'type' => 'string' ),
				'advanced_filter_targets'  => array( 'type' => 'array' ),
				'style'                    => array( 'type' => 'object' ),
				'template_id'              => array( 'type' => 'string' ),
				'template_variant'         => array( 'type' => 'string' ),
				'priority'                 => array( 'type' => 'integer' ),
				'order'                    => array( 'type' => 'integer' ),
				'summary'                  => array( 'type' => 'string' ),
				'counts'                   => array( 'type' => 'object' ),
				'date_created'             => array( 'type' => 'string' ),
				'date_modified'            => array( 'type' => 'string' ),
			),
		);
	}

	/**
	 * Parse comma-separated rule meta.
	 */
	private function parse_csv_meta( int $post_id, string $key, array $default ): array {
		$value = (string) get_post_meta( $post_id, $this->meta_key( $key ), true );

		if ( '' === trim( $value ) ) {
			return $default;
		}

		$items = array_filter(
			array_map(
				'trim',
				explode( ',', $value )
			)
		);

		return array_values( $items );
	}

	/**
	 * Build a prefixed post meta key.
	 */
	private function meta_key( string $key ): string {
		return '_wpadc_' . $key;
	}
}
