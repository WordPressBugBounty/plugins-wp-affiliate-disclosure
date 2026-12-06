<?php
/**
 * REST: per-user notice dismissals (API-16, ENG-25, APP-35).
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
use WPADC\Compat\Tier;
use WPADC\Disclosure\RuleStore;
use WPADC\Disclosure\RuleValidator;

/**
 * `POST /notices/dismiss { id }`, and the housekeeping that lets a dismissed
 * notice come back when its condition clears and returns (APP-35).
 */
final class NoticesController {

	/** User meta holding the dismissed notice IDs. */
	const META_KEY = 'wpadc_dismissed_notices';

	/** Option the upgrade step writes with the number of rules set to Draft (APP-79). */
	const OPT_UNRANKED = 'wpadc_upgrade_unranked';

	/** IDs that are accepted: fixed ones, and `empty-target-<rule id>` (`D`: no trailing newline). */
	const ID_PATTERN = '/^(?:premium-ended|setup-live|upgrade-unranked|empty-target-[0-9]+)$/D';

	/** Most dismissed IDs kept per user; the oldest go first (security review S6). */
	const MAX_DISMISSED = 100;

	/**
	 * REST namespace.
	 *
	 * @var string
	 */
	private $namespace = 'wpadc/v1';

	/**
	 * Whether a prune is already queued for this request.
	 *
	 * @var bool
	 */
	private static $prune_queued = false;

	/**
	 * Queue a prune of stale dismissals when a rule changes (or is removed), so a
	 * condition that clears and comes back shows its notice again for every
	 * user, even when nobody loads the rules screen in between. One run per
	 * request, at shutdown, after the whole save has been written.
	 */
	public static function register_hooks(): void {
		add_action( 'added_post_meta', array( self::class, 'on_rule_meta' ), 10, 2 );
		add_action( 'updated_post_meta', array( self::class, 'on_rule_meta' ), 10, 2 );
		add_action( 'deleted_post_meta', array( self::class, 'on_rule_meta' ), 10, 2 );
		add_action( 'trashed_post', array( self::class, 'on_rule_post' ) );
		add_action( 'untrashed_post', array( self::class, 'on_rule_post' ) );
		add_action( 'deleted_post', array( self::class, 'on_rule_post' ) );
	}

	/**
	 * `added_post_meta`, `updated_post_meta`, `deleted_post_meta`.
	 *
	 * @param mixed $meta_id Meta ID (or IDs).
	 * @param int   $post_id Post ID.
	 */
	public static function on_rule_meta( $meta_id, $post_id ): void {
		self::on_rule_post( $post_id );
	}

	/**
	 * Queue the prune when the post is a rule.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function on_rule_post( $post_id ): void {
		if ( self::$prune_queued || RuleStore::POST_TYPE !== get_post_type( (int) $post_id ) ) {
			return;
		}
		self::$prune_queued = true;
		add_action( 'shutdown', array( self::class, 'prune_dismissals' ) );
	}

	/**
	 * The conditions behind the two notices that come and go, read from the
	 * stored rules of every status but trash.
	 *
	 * - `empty`: rules with condition `ids` and no IDs, or `taxonomy` and no terms (APP-33).
	 * - `premium`: on a site that is not premium, rules that store a Premium-only value (APP-34).
	 *
	 * @param int[] $rule_ids Rule IDs.
	 * @return array{empty:int[],premium:int[]}
	 */
	public static function conditions( array $rule_ids ): array {
		$premium = Tier::is_premium();
		$empty   = array();
		$locked  = array();
		foreach ( $rule_ids as $id ) {
			$id        = (int) $id;
			$values    = RuleStore::values( $id );
			$condition = (string) $values['condition'];
			if ( ( 'ids' === $condition && '' === trim( (string) $values['ids'] ) )
				|| ( 'taxonomy' === $condition && '' === trim( (string) $values['taxonomies'] ) ) ) {
				$empty[] = $id;
			}
			if ( ! $premium && ! empty( RuleValidator::premium_violations( array(), $values ) ) ) {
				$locked[] = $id;
			}
		}
		return array(
			'empty'   => $empty,
			'premium' => $locked,
		);
	}

	/**
	 * Forget the dismissals whose condition has cleared, for every user:
	 * `empty-target-<id>` of a rule that is no longer an empty target (or is
	 * gone), and `premium-ended` while no rule stores a Premium-only value on a
	 * free site. The notice shows again if the condition returns.
	 *
	 * @param array|null $conditions Result of conditions(); read from the rules when null.
	 */
	public static function prune_dismissals( $conditions = null ): void {
		self::$prune_queued = false;
		remove_action( 'shutdown', array( self::class, 'prune_dismissals' ) );

		$user_ids = get_users(
			array(
				'meta_key' => self::META_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Only users who dismissed something.
				'fields'   => 'ID',
				'number'   => -1,
			)
		);
		if ( empty( $user_ids ) ) {
			return;
		}

		if ( ! is_array( $conditions ) ) {
			$conditions = self::conditions( array_keys( \WPADC\API\RulesController::order_map() ) );
		}

		foreach ( $user_ids as $user_id ) {
			$list = get_user_meta( (int) $user_id, self::META_KEY, true );
			if ( ! is_array( $list ) ) {
				continue;
			}
			$kept = array();
			foreach ( $list as $id ) {
				if ( is_string( $id ) && 1 === preg_match( '/^empty-target-([0-9]+)$/', $id, $match ) && ! in_array( (int) $match[1], $conditions['empty'], true ) ) {
					continue;
				}
				if ( 'premium-ended' === $id && empty( $conditions['premium'] ) ) {
					continue;
				}
				$kept[] = $id;
			}
			if ( count( $kept ) !== count( $list ) ) {
				update_user_meta( (int) $user_id, self::META_KEY, $kept );
			}
		}
	}

	/**
	 * Register routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/notices/dismiss',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'dismiss' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => array(
						'id' => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => array( $this, 'sanitize_id' ),
							'validate_callback' => array( $this, 'validate_id' ),
						),
					),
				),
			)
		);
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
	 * Only the known notice IDs are valid, and `empty-target-<n>` only for a
	 * rule that exists and is not trashed (security review S6).
	 *
	 * @param mixed $value Raw value.
	 * @return true|WP_Error
	 */
	public function validate_id( $value ) {
		if ( is_string( $value ) && 1 === preg_match( self::ID_PATTERN, $value ) ) {
			if ( 1 !== preg_match( '/^empty-target-([0-9]+)$/D', $value, $match ) ) {
				return true;
			}
			$rule = get_post( (int) $match[1] );
			if ( $rule instanceof \WP_Post && RuleStore::POST_TYPE === $rule->post_type && 'trash' !== $rule->post_status ) {
				return true;
			}
		}
		return new WP_Error(
			'rest_invalid_param',
			__( 'Unknown notice.', 'wp-affiliate-disclosure' ),
			array( 'status' => 400 )
		);
	}

	/**
	 * IDs keep only `a-z`, `0-9` and `-`.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public function sanitize_id( $value ): string {
		return is_string( $value ) ? (string) preg_replace( '/[^a-z0-9-]/', '', $value ) : '';
	}

	/**
	 * Add the ID to the user's list. Dismissing `upgrade-unranked` also
	 * deletes the option behind the notice.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function dismiss( $request ): WP_REST_Response {
		$id      = (string) $request->get_param( 'id' );
		$user_id = get_current_user_id();

		$list = get_user_meta( $user_id, self::META_KEY, true );
		$list = is_array( $list ) ? array_values( array_filter( $list, 'is_string' ) ) : array();
		if ( ! in_array( $id, $list, true ) ) {
			$list[] = $id;
			if ( count( $list ) > self::MAX_DISMISSED ) {
				$list = array_slice( $list, -self::MAX_DISMISSED );
			}
			update_user_meta( $user_id, self::META_KEY, $list );
		}

		if ( 'upgrade-unranked' === $id ) {
			delete_option( self::OPT_UNRANKED );
		}

		return new WP_REST_Response( array( 'dismissed' => $list ), 200 );
	}
}
