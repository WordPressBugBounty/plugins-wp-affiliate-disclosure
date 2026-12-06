<?php
/**
 * One-time 2.0 upgrade step (ENG-26, RP-12).
 *
 * @package WP_Affiliate_Disclosure
 */

declare(strict_types=1);

namespace WPADC\Compat;

defined( 'ABSPATH' ) || exit;

use WPADC\Styling\SiteStyle;

/**
 * Runs once on the first 2.0 load, on every WordPress version (below the
 * 6.6 floor too). Hooked on `init` priority 1 from `Plugin::init()`, never
 * from `register_v15_services()`.
 *
 * Writes, in this order:
 *  1. On an upgrade, the order freeze (RP-12): the 1.5 premium-branch query
 *     and sort frozen into `_wpadc_priority` 1..n; published rules the query
 *     did not return (no priority meta) become Draft with the next priorities
 *     by ID and their count goes to `wpadc_upgrade_unranked`; existing Drafts
 *     get the priorities after those, by ID.
 *  2. `wpadc_install_type`, `wpadc_site_style`, `wpadc_accessible_markup`
 *     through add_option(), so an existing value is never overwritten.
 *  3. `wpadc_db_version` last, so a request that dies part-way runs the
 *     step again. The step is idempotent.
 *
 * Concurrent first requests are serialized by `wpadc_upgrade_lock` (an
 * INSERT IGNORE on the unique option name, see acquire_lock()): only the request that
 * holds the lock runs the step, the others skip it for that request. A lock
 * older than LOCK_TTL seconds (a request that died) is taken over. The lock
 * row holds "<time>:<random>" and a request deletes only the row it wrote
 * (release_lock()), so a request that outlived the TTL cannot delete the
 * lock of the request that took it over (security review R2-F4, as S10 in
 * the importer).
 */
final class Upgrade {

	/** Schema version written by this step. */
	const DB_VERSION = '2.0.0';

	/** Option names. */
	const OPT_DB_VERSION        = 'wpadc_db_version';
	const OPT_INSTALL_TYPE      = 'wpadc_install_type';
	const OPT_ACCESSIBLE_MARKUP = 'wpadc_accessible_markup';
	const OPT_UNRANKED          = 'wpadc_upgrade_unranked';
	const OPT_LOCK              = 'wpadc_upgrade_lock';

	/** Seconds after which a lock left by a dead request is taken over. */
	const LOCK_TTL = 300;

	/**
	 * The lock row value this request wrote ("<time>:<random>"), or null
	 * while it holds no lock.
	 *
	 * @var string|null
	 */
	private static $lock_value = null;

	/** Install types. */
	const FRESH   = 'fresh';
	const UPGRADE = 'upgrade';

	/** Rule post type and priority meta key. */
	const RULE_POST_TYPE = 'wpadc';
	const PRIORITY_KEY   = '_wpadc_priority';

	/**
	 * Run the one-time step unless `wpadc_db_version` is already 2.0.0 or later.
	 *
	 * @return void
	 */
	public static function maybe_run(): void {
		if ( self::is_done() ) {
			return;
		}

		if ( ! self::acquire_lock() ) {
			return;
		}

		try {
			// Another request may have finished the step after this one read the version.
			if ( self::is_done() ) {
				return;
			}

			// A request that died part-way may already have written the type.
			$type = get_option( self::OPT_INSTALL_TYPE, '' );
			if ( self::FRESH !== $type && self::UPGRADE !== $type ) {
				$type = self::detect_install_type();
			}

			if ( self::UPGRADE === $type ) {
				self::freeze_order();
			}

			add_option( self::OPT_INSTALL_TYPE, $type, '', 'no' );
			add_option( SiteStyle::OPTION, SiteStyle::defaults(), '', 'yes' );
			add_option( self::OPT_ACCESSIBLE_MARKUP, self::FRESH === $type ? '1' : '0', '', 'yes' );

			// Last: marks the step done.
			if ( ! add_option( self::OPT_DB_VERSION, self::DB_VERSION, '', 'yes' ) ) {
				update_option( self::OPT_DB_VERSION, self::DB_VERSION );
			}
		} finally {
			self::release_lock();
		}
	}

	/**
	 * Whether `wpadc_db_version` is already 2.0.0 or later.
	 *
	 * @return bool
	 */
	private static function is_done(): bool {
		$current = get_option( self::OPT_DB_VERSION, '' );
		return is_string( $current ) && '' !== $current && version_compare( $current, self::DB_VERSION, '>=' );
	}

	/**
	 * Take `wpadc_upgrade_lock`. The row is inserted with INSERT IGNORE, which
	 * succeeds for one request only (add_option() is not enough: it upserts,
	 * so two requests racing past its existence check would both "win"). A
	 * lock older than LOCK_TTL is replaced through a compare-and-swap UPDATE
	 * on the old value, so only one request takes over a stale lock too.
	 *
	 * The row holds "<time>:<random>": the stale check reads the leading time
	 * (`(int)` stops at the colon), and release_lock() deletes the row only
	 * while it still holds this request's value. A re-entrant call while the
	 * lock is held finds a fresh lock and returns false, leaving the outer
	 * call's value in place.
	 *
	 * @return bool True when this request holds the lock.
	 */
	private static function acquire_lock(): bool {
		global $wpdb;

		$now   = time();
		$value = $now . ':' . wp_generate_password( 12, false, false );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::OPT_LOCK, $value ) );
		self::forget_cached_options();
		if ( 1 === (int) $inserted ) {
			self::$lock_value = $value;
			return true;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$held = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPT_LOCK ) );
		if ( null === $held || $now - (int) $held < self::LOCK_TTL ) {
			// Held by a live request, or released a moment ago (that request finished the step).
			return false;
		}

		// Stale: take it over only if nobody else did first.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$taken = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $value, self::OPT_LOCK, (string) $held ) );
		self::forget_cached_options();
		if ( 1 !== (int) $taken ) {
			return false;
		}
		self::$lock_value = $value;
		return true;
	}

	/**
	 * Release the lock this request holds: delete the row only while it
	 * still holds this request's value. A lock another request took over
	 * after this one went stale is left alone.
	 *
	 * @return void
	 */
	private static function release_lock(): void {
		global $wpdb;

		if ( null === self::$lock_value ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- only the row this request wrote.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::OPT_LOCK, self::$lock_value ) );
		self::$lock_value = null;
		self::forget_cached_options();
	}

	/**
	 * Drop the cached option rows this step reads, so it sees what another
	 * request wrote after this request loaded its options.
	 *
	 * @return void
	 */
	private static function forget_cached_options(): void {
		foreach ( array( self::OPT_LOCK, self::OPT_DB_VERSION, self::OPT_INSTALL_TYPE, 'alloptions', 'notoptions' ) as $key ) {
			wp_cache_delete( $key, 'options' );
		}
	}

	/**
	 * `upgrade` when any `wpadc` post exists in any status (trash and
	 * auto-draft included) or the option `wpadc_settings` or
	 * `wpadc_start_wizard` exists; else `fresh`.
	 *
	 * @return string
	 */
	public static function detect_install_type(): string {
		global $wpdb;

		// Direct count: WP_Query with post_status "any" skips trash and auto-draft.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s", self::RULE_POST_TYPE ) );
		if ( $count > 0 ) {
			return self::UPGRADE;
		}

		$missing = new \stdClass();
		foreach ( array( 'wpadc_settings', 'wpadc_start_wizard' ) as $option ) {
			if ( get_option( $option, $missing ) !== $missing ) {
				return self::UPGRADE;
			}
		}

		return self::FRESH;
	}

	/**
	 * Freeze 1.5's rule order into `_wpadc_priority` 1..n (RP-12).
	 *
	 * @return int Number of published rules set to Draft because 1.5 never
	 *             rendered them (no priority meta).
	 */
	public static function freeze_order(): int {
		global $wpdb;

		// The 1.5 premium-branch query, arguments verbatim
		// (includes/disclosure_statement/model.php, 1.5.x), whatever the tier.
		$query = new \WP_Query(
			array(
				'post_type'      => self::RULE_POST_TYPE,
				'post_status'    => 'publish',
				'paged'          => 1,
				'posts_per_page' => 9999,
				'meta_key'       => self::PRIORITY_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_query_meta_key
				'orderby'        => self::PRIORITY_KEY,
				'order'          => 'ASC',
			)
		);

		$ranked = array();
		foreach ( $query->posts as $post ) {
			$id       = (int) ( is_object( $post ) ? $post->ID : $post );
			$ranked[] = array(
				'id'       => $id,
				'priority' => intval( self::read_priority( $id ) ),
			);
		}

		if ( ! empty( $ranked ) ) {
			usort( $ranked, array( self::class, 'compare_15' ) );
		}

		$ranked_ids = array_map(
			static function ( $rule ) {
				return $rule['id'];
			},
			$ranked
		);

		// Published rules the query did not return, and existing Drafts, by ID.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$published = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish' ORDER BY ID ASC", self::RULE_POST_TYPE ) ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$drafts = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'draft' ORDER BY ID ASC", self::RULE_POST_TYPE ) ) );

		$unranked = array_values( array_diff( $published, $ranked_ids ) );

		// Store the notice count first, so a request that dies after the status
		// changes below still leaves it for the rerun (which finds 0).
		if ( count( $unranked ) > 0 ) {
			add_option( self::OPT_UNRANKED, count( $unranked ), '', 'no' );
		}

		$priority = 0;
		foreach ( $ranked_ids as $id ) {
			++$priority;
			update_post_meta( $id, self::PRIORITY_KEY, $priority );
		}

		foreach ( $unranked as $id ) {
			++$priority;
			update_post_meta( $id, self::PRIORITY_KEY, $priority );
			self::set_draft( $id );
		}

		foreach ( $drafts as $id ) {
			++$priority;
			update_post_meta( $id, self::PRIORITY_KEY, $priority );
		}

		return count( $unranked );
	}

	/**
	 * Private copy of 1.5's `sort_by_priority()`: ties return 0. The live
	 * comparator gains an ID tie-break in 2.0, so the freeze must not call it.
	 *
	 * @param array $a Rule with a `priority` key.
	 * @param array $b Rule with a `priority` key.
	 * @return int
	 */
	public static function compare_15( $a, $b ): int {
		// phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- copied verbatim from 1.5.
		if ( $a['priority'] == $b['priority'] ) {
			return 0;
		}
		return ( $a['priority'] < $b['priority'] ) ? -1 : 1;
	}

	/**
	 * The priority meta as 1.5 read it (`wpadcb_get_meta()`, including its filter).
	 *
	 * @param int $id Rule ID.
	 * @return mixed
	 */
	private static function read_priority( int $id ) {
		if ( function_exists( 'wpadcb_get_meta' ) ) {
			return wpadcb_get_meta(
				array(
					'id'      => $id,
					'key'     => 'priority',
					'default' => 1,
					'prefix'  => '_wpadc_',
				)
			);
		}
		return get_post_meta( $id, self::PRIORITY_KEY, true );
	}

	/**
	 * Set a rule to Draft without rewriting any other post field: on a
	 * logged-out request wp_update_post() runs title, content, guid and the
	 * rest through the save filters, kses included, which can change them.
	 *
	 * @param int $id Rule ID.
	 * @return void
	 */
	private static function set_draft( int $id ): void {
		$original = get_post( $id );
		if ( ! $original instanceof \WP_Post ) {
			return;
		}

		$keep = static function ( $data ) use ( $original ) {
			foreach ( array_keys( $data ) as $field ) {
				if ( in_array( $field, array( 'post_status', 'post_modified', 'post_modified_gmt' ), true ) ) {
					continue;
				}
				if ( property_exists( $original, $field ) ) {
					$data[ $field ] = wp_slash( $original->$field );
				}
			}
			return $data;
		};

		add_filter( 'wp_insert_post_data', $keep, PHP_INT_MAX );
		wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'draft',
			)
		);
		remove_filter( 'wp_insert_post_data', $keep, PHP_INT_MAX );
	}
}
