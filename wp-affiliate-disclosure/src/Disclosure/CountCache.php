<?php
/**
 * Count cache, invalidation and recompute (ENG-18, ENG-19, ENG-20).
 *
 * @package WP_Affiliate_Disclosure
 */

declare(strict_types=1);

namespace WPADC\Disclosure;

defined( 'ABSPATH' ) || exit;

use WPADC\Compat\VersionGate;

/**
 * Keeps MatchCounter's result in the option `wpadc_match_counts` next to the
 * integer `wpadc_data_version` (both autoload off). The cache is valid while
 * its `version` equals the data version.
 *
 * Everything that can change a count adds 1 to the data version (bump()) and
 * schedules one single `wpadc_recount` WP-Cron event (never two). Readers get
 * the last cache with a stale flag meanwhile; the admin fallback recomputes in
 * the request only when cron is off or the event is overdue
 * (should_recount_inline()).
 *
 * Changes made through the plugin's admin (rules, the site style, imports)
 * schedule the event CRON_DELAY seconds ahead. Changes to content (saving,
 * publishing or deleting a post, its terms or its override meta, which any
 * author can do) schedule it no earlier than RECOUNT_INTERVAL seconds after
 * the last recount finished (next_content_run()), so a stream of saves costs
 * at most one full recount per interval (security review R2-4).
 *
 * Counts are never computed while a front-end page renders: nothing here
 * runs there except the cheap hooks that bump the version when something is
 * saved.
 *
 * The hooks register on every WordPress version, so the data version keeps
 * moving below the floor (where counts are not shown).
 */
final class CountCache {

	/** Cache option. */
	const OPTION_COUNTS = 'wpadc_match_counts';

	/** Data version option. */
	const OPTION_VERSION = 'wpadc_data_version';

	/** Single cron event that recomputes. */
	const CRON_HOOK = 'wpadc_recount';

	/** Seconds the cron event is scheduled ahead, so a burst of saves is one recompute. */
	const CRON_DELAY = 15;

	/** A recompute finished within this many seconds blocks the admin fallback (ENG-20). */
	const FALLBACK_INTERVAL = 300;

	/** Minimum seconds from the end of a recount to the start of one caused by a content change (next_content_run()). */
	const RECOUNT_INTERVAL = 300;

	/** Transient set when the admin fallback starts a recompute, so a pass that dies (time limit) still throttles. */
	const INLINE_LOCK = 'wpadc_recount_inline_lock';

	/** Seconds of PHP execution time the admin fallback asks for before it counts in the page load. */
	const INLINE_TIME_LIMIT = 300;

	/** Rule meta keys and rule-less post meta keys start with this. */
	const META_PREFIX = '_wpadc_';

	/**
	 * The four per-post override meta keys (ENG-19).
	 *
	 * Literal strings, equal to the PostOverrides::META_* constants (a test
	 * asserts it): naming a PostOverrides constant here would autoload that v1.5
	 * class on the first post meta write below the WordPress floor, where it is
	 * never loaded (FLR-4).
	 */
	const OVERRIDE_KEYS = array(
		'_wpadc_disable_for_post',
		'_wpadc_override_text',
		'_wpadc_override_preset',
		'_wpadc_override_placement',
	);

	/**
	 * Whether a rule meta write already added to the data version since the
	 * last recompute, so the many meta writes of one rule save or reorder
	 * count once.
	 *
	 * @var bool
	 */
	private static $rule_meta_bumped = false;

	/**
	 * Attach the invalidation hooks, the cron callback and the admin fallback.
	 * Safe to call more than once.
	 *
	 * @return void
	 */
	public static function register(): void {
		if ( false !== has_action( 'save_post', array( self::class, 'on_save_post' ) ) ) {
			return;
		}

		// Rules and posts.
		add_action( 'save_post', array( self::class, 'on_save_post' ), 10, 2 );
		add_action( 'deleted_post', array( self::class, 'on_post_event' ), 10, 2 );
		add_action( 'trashed_post', array( self::class, 'on_post_event' ), 10, 1 );
		add_action( 'untrashed_post', array( self::class, 'on_post_event' ), 10, 1 );
		add_action( 'transition_post_status', array( self::class, 'on_transition_post_status' ), 10, 3 );
		add_action( 'set_object_terms', array( self::class, 'on_set_object_terms' ), 10, 1 );

		// Per-post override meta and rule meta (reorder writes priorities as meta).
		add_action( 'added_post_meta', array( self::class, 'on_post_meta' ), 10, 3 );
		add_action( 'updated_post_meta', array( self::class, 'on_post_meta' ), 10, 3 );
		add_action( 'deleted_post_meta', array( self::class, 'on_post_meta' ), 10, 3 );

		// Site style save (only reach.site_posts changes) and import commit.
		add_action( 'add_option_wpadc_site_style', array( self::class, 'bump' ) );
		add_action( 'update_option_wpadc_site_style', array( self::class, 'bump' ) );
		add_action( 'wpadc_after_import', array( self::class, 'bump' ) );

		// Recompute: the single cron event, and the admin fallback.
		add_action( self::CRON_HOOK, array( self::class, 'run_scheduled' ) );
		add_action( 'admin_init', array( self::class, 'maybe_recompute_in_admin' ) );
	}

	/**
	 * Add 1 to the data version and make sure one recompute is scheduled
	 * CRON_DELAY seconds ahead (an event already scheduled later, by a
	 * content change, is moved forward). For changes made through the
	 * plugin's admin. Other code calls this when it changes what counts
	 * depend on and no hook above sees it (for example Restore).
	 *
	 * @return void
	 */
	public static function bump(): void {
		self::add_to_version();
		self::schedule( time() + self::CRON_DELAY, true );
	}

	/**
	 * bump() for a content change (a post, its terms or its override meta):
	 * the recompute is scheduled no earlier than next_content_run().
	 *
	 * @return void
	 */
	private static function bump_content(): void {
		self::add_to_version();
		self::schedule( self::next_content_run(), false );
	}

	/**
	 * Add 1 to the data version.
	 *
	 * @return void
	 */
	private static function add_to_version(): void {
		$version = self::data_version() + 1;
		if ( false === get_option( self::OPTION_VERSION ) ) {
			add_option( self::OPTION_VERSION, $version, '', 'no' );
		} else {
			update_option( self::OPTION_VERSION, $version, false );
		}
	}

	/**
	 * Make sure one `wpadc_recount` event is scheduled: at `$at` when none
	 * is, else the existing one stays, unless `$sooner` and it is later
	 * than `$at` (then it is moved to `$at`). Never two events.
	 *
	 * @param int  $at     Timestamp.
	 * @param bool $sooner Move a later event forward to `$at`.
	 * @return void
	 */
	private static function schedule( int $at, bool $sooner ): void {
		// Counts are only shown at or above the floor; there is nothing to recompute below it.
		if ( ! VersionGate::is_supported() ) {
			return;
		}
		$next = wp_next_scheduled( self::CRON_HOOK );
		if ( false === $next ) {
			wp_schedule_single_event( $at, self::CRON_HOOK );
			return;
		}
		if ( $sooner && (int) $next > $at ) {
			wp_unschedule_event( (int) $next, self::CRON_HOOK );
			wp_schedule_single_event( $at, self::CRON_HOOK );
		}
	}

	/**
	 * When a recount caused by a content change may run: CRON_DELAY seconds
	 * from now, and no earlier than RECOUNT_INTERVAL seconds after the last
	 * recount finished (the cache's `computed_at`), so two recounts caused by
	 * content changes start at least RECOUNT_INTERVAL seconds apart.
	 *
	 * @return int Timestamp.
	 */
	public static function next_content_run(): int {
		$at    = time() + self::CRON_DELAY;
		$cache = get_option( self::OPTION_COUNTS );
		if ( is_array( $cache ) && isset( $cache['computed_at'] ) && (int) $cache['computed_at'] > 0 ) {
			$at = max( $at, (int) $cache['computed_at'] + self::RECOUNT_INTERVAL );
		}
		return $at;
	}

	/**
	 * The current data version.
	 *
	 * @return int
	 */
	public static function data_version(): int {
		return (int) get_option( self::OPTION_VERSION, 0 );
	}

	/**
	 * The last cache, valid or not, in the ENG-18 shape. With no cache yet:
	 * version 0, `computed_at` 0 and empty parts.
	 *
	 * @return array
	 */
	public static function get(): array {
		$stored = get_option( self::OPTION_COUNTS, false );
		$empty  = array(
			'version'     => 0,
			'computed_at' => 0,
			'by_rule'     => array(),
			'overlaps'    => array(),
			'reach'       => array(
				'posts'      => 0,
				'site_posts' => 0,
			),
		);
		if ( ! is_array( $stored ) ) {
			return $empty;
		}
		return array_merge( $empty, $stored );
	}

	/**
	 * Whether a cache exists.
	 *
	 * @return bool
	 */
	public static function exists(): bool {
		return is_array( get_option( self::OPTION_COUNTS, false ) );
	}

	/**
	 * Whether the cache is missing or older than the data version.
	 *
	 * @return bool
	 */
	public static function is_stale(): bool {
		if ( ! self::exists() ) {
			return true;
		}
		return (int) self::get()['version'] !== self::data_version();
	}

	/**
	 * The cache, computed now when none exists yet (ENG-20: the first
	 * `GET /rules/summary` is synchronous). A stale cache is returned as is.
	 *
	 * @return array
	 */
	public static function get_or_compute(): array {
		return self::exists() ? self::get() : self::recompute();
	}

	/**
	 * Compute the counts now and store them under the data version read at
	 * the start, so a change made during the pass leaves the cache stale.
	 *
	 * @return array The stored cache.
	 */
	public static function recompute(): array {
		if ( false === get_option( self::OPTION_VERSION ) ) {
			add_option( self::OPTION_VERSION, 0, '', 'no' );
		}
		$version = self::data_version();
		$result  = MatchCounter::compute();
		$cache   = array(
			'version'     => $version,
			'computed_at' => time(),
			'by_rule'     => $result['by_rule'],
			'overlaps'    => $result['overlaps'],
			'reach'       => $result['reach'],
		);

		if ( false === get_option( self::OPTION_COUNTS ) ) {
			add_option( self::OPTION_COUNTS, $cache, '', 'no' );
		} else {
			update_option( self::OPTION_COUNTS, $cache, false );
		}

		self::$rule_meta_bumped = false;
		return $cache;
	}

	/**
	 * `wpadc_recount` callback: recompute unless something already did.
	 *
	 * @return void
	 */
	public static function run_scheduled(): void {
		if ( self::is_stale() ) {
			self::recompute();
		}
	}

	/**
	 * Admin fallback (ENG-20, APP-19): on a plugin admin screen loaded by a
	 * user with `manage_options`, when the cache is stale:
	 *
	 * - WP-Cron works (should_recount_inline() is false): never count in this
	 *   request. The screen shows the last counts marked as updating; if no
	 *   `wpadc_recount` event is scheduled, one is (as bump() does).
	 * - WP-Cron is off or stuck (should_recount_inline() is true): recompute
	 *   in this request, unless a recompute finished or an inline one started
	 *   in the last 5 minutes. Before counting it asks PHP for
	 *   INLINE_TIME_LIMIT seconds when its limit is lower (a large site can exceed the usual 30 s
	 *   `max_execution_time`), and the start is recorded first, so a pass
	 *   that is still stopped by the host's limit is not retried on every
	 *   page load.
	 *
	 * Sites force either way with the `wpadc_recount_inline` filter (see
	 * should_recount_inline()).
	 *
	 * @return void
	 */
	public static function maybe_recompute_in_admin(): void {
		if ( ! VersionGate::is_supported() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reads the screen slug only.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( 0 !== strpos( $page, 'wpadc-' ) ) {
			return;
		}
		if ( ! self::is_stale() ) {
			return;
		}
		if ( ! self::should_recount_inline() ) {
			if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
				wp_schedule_single_event( time() + self::CRON_DELAY, self::CRON_HOOK );
			}
			return;
		}
		if ( time() - (int) self::get()['computed_at'] < self::FALLBACK_INTERVAL || false !== get_transient( self::INLINE_LOCK ) ) {
			return;
		}
		set_transient( self::INLINE_LOCK, time(), self::FALLBACK_INTERVAL );
		$limit = (int) ini_get( 'max_execution_time' );
		if ( $limit > 0 && $limit < self::INLINE_TIME_LIMIT && function_exists( 'set_time_limit' ) ) {
			set_time_limit( self::INLINE_TIME_LIMIT ); // Raise only; 0 (no limit, as in WP-CLI) stays.
		}
		self::recompute();
		delete_transient( self::INLINE_LOCK );
	}

	/**
	 * Whether the admin fallback may count in the page load: true when WP-Cron
	 * is off (`DISABLE_WP_CRON`) or the scheduled `wpadc_recount` event is
	 * overdue by more than FALLBACK_INTERVAL (cron is stuck); false while an
	 * event is pending on time or none is scheduled.
	 *
	 * Filter `wpadc_recount_inline` (bool $inline, int|false $next): the
	 * decision and the event's timestamp (false when none is scheduled).
	 * Return true to always count in the page load (for example a site whose
	 * system cron runs wp-cron.php rarely), false to never do it (counts then
	 * come only from the cron event). The 5-minute throttle still applies when
	 * this returns true.
	 *
	 * @return bool
	 */
	public static function should_recount_inline(): bool {
		$next   = wp_next_scheduled( self::CRON_HOOK );
		$inline = self::cron_is_stuck( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON, $next, time() );
		return (bool) apply_filters( 'wpadc_recount_inline', $inline, $next );
	}

	/**
	 * The default of should_recount_inline(), with its inputs passed in (tests).
	 *
	 * @param bool      $cron_disabled Whether `DISABLE_WP_CRON` is true.
	 * @param int|false $next          Timestamp of the scheduled event, false when none.
	 * @param int       $now           Current time.
	 * @return bool
	 */
	public static function cron_is_stuck( bool $cron_disabled, $next, int $now ): bool {
		if ( $cron_disabled ) {
			return true;
		}
		return false !== $next && $now - (int) $next > self::FALLBACK_INTERVAL;
	}

	/**
	 * `save_post`: a rule save (create, update, status change) or a save of a
	 * published post of a counted type. Counts cover published posts only
	 * (MatchCounter), so a draft, pending, private or scheduled save changes
	 * nothing and must not start a full-site recount (security review S13);
	 * a change to or from `publish` is seen by on_transition_post_status().
	 *
	 * @param int           $post_id Post ID.
	 * @param \WP_Post|null $post    Post.
	 * @return void
	 */
	public static function on_save_post( $post_id, $post = null ): void {
		$post = $post instanceof \WP_Post ? $post : get_post( (int) $post_id );
		if ( self::counts_depend_on( $post ) && self::is_rule_or_published( $post ) ) {
			self::bump_for( $post );
		}
	}

	/**
	 * `deleted_post`, `trashed_post`, `untrashed_post` of a rule, or of a
	 * published post (deleting one skips the status transition). Trashing
	 * and untrashing a post go through `transition_post_status`.
	 *
	 * @param int           $post_id Post ID.
	 * @param \WP_Post|null $post    Post (passed by `deleted_post`; the row is gone by then).
	 * @return void
	 */
	public static function on_post_event( $post_id, $post = null ): void {
		$post = $post instanceof \WP_Post ? $post : get_post( (int) $post_id );
		if ( self::counts_depend_on( $post ) && self::is_rule_or_published( $post ) ) {
			self::bump_for( $post );
		}
	}

	/**
	 * `transition_post_status` of a public post, to or from `publish` only.
	 * Rule saves are covered by `save_post`.
	 *
	 * @param string        $new_status New status.
	 * @param string        $old_status Old status.
	 * @param \WP_Post|null $post       Post.
	 * @return void
	 */
	public static function on_transition_post_status( $new_status, $old_status, $post = null ): void {
		if ( $post instanceof \WP_Post
			&& RuleRepository::POST_TYPE !== $post->post_type
			&& ( 'publish' === $new_status || 'publish' === $old_status )
			&& self::counts_depend_on( $post ) ) {
			self::bump_content();
		}
	}

	/**
	 * `set_object_terms` on a published post of a counted type.
	 *
	 * @param int $object_id Object ID.
	 * @return void
	 */
	public static function on_set_object_terms( $object_id ): void {
		$post = get_post( (int) $object_id );
		if ( $post instanceof \WP_Post
			&& RuleRepository::POST_TYPE !== $post->post_type
			&& 'publish' === $post->post_status
			&& self::counts_depend_on( $post ) ) {
			self::bump_content();
		}
	}

	/**
	 * `added_post_meta`, `updated_post_meta`, `deleted_post_meta`: the four
	 * per-post override keys on a published post that is not a revision
	 * (security review S13: overrides on a draft change no count), and the
	 * `_wpadc_*` meta of a rule (counted once per burst, see
	 * $rule_meta_bumped).
	 *
	 * @param mixed  $meta_id    Meta ID (or IDs).
	 * @param int    $object_id  Post ID.
	 * @param string $meta_key   Meta key.
	 * @return void
	 */
	public static function on_post_meta( $meta_id, $object_id, $meta_key ): void {
		unset( $meta_id );
		if ( ! is_string( $meta_key ) || 0 !== strpos( $meta_key, self::META_PREFIX ) ) {
			return; // Every other meta write on the site ends here.
		}
		$post = get_post( (int) $object_id );
		if ( ! $post instanceof \WP_Post || self::is_revision( $post ) ) {
			return;
		}

		if ( RuleRepository::POST_TYPE === $post->post_type ) {
			if ( self::$rule_meta_bumped ) {
				return;
			}
			self::$rule_meta_bumped = true;
			self::bump();
			return;
		}

		if ( in_array( $meta_key, self::OVERRIDE_KEYS, true ) && 'publish' === $post->post_status ) {
			self::bump_content();
		}
	}

	/**
	 * bump() for a rule (only admins write rules), bump_content() for any
	 * other post.
	 *
	 * @param \WP_Post $post Post.
	 * @return void
	 */
	private static function bump_for( \WP_Post $post ): void {
		if ( RuleRepository::POST_TYPE === $post->post_type ) {
			self::bump();
		} else {
			self::bump_content();
		}
	}

	/**
	 * Forget the per-request rule meta burst flag (tests).
	 *
	 * @return void
	 */
	public static function reset_request_state(): void {
		self::$rule_meta_bumped = false;
	}

	/**
	 * Whether a post is one the counts depend on: a rule, or a public post
	 * of a counted type. Revisions, autosaves, attachments and auto-drafts
	 * are not.
	 *
	 * @param \WP_Post|null $post Post.
	 * @return bool
	 */
	private static function counts_depend_on( $post ): bool {
		if ( ! $post instanceof \WP_Post || 'auto-draft' === $post->post_status || self::is_revision( $post ) ) {
			return false;
		}
		if ( RuleRepository::POST_TYPE === $post->post_type ) {
			return true;
		}
		return in_array( $post->post_type, MatchCounter::post_types(), true );
	}

	/**
	 * Whether a post is a rule (any status counts: a Draft rule can turn
	 * Live) or a published post (the only posts MatchCounter counts).
	 *
	 * @param \WP_Post $post Post.
	 * @return bool
	 */
	private static function is_rule_or_published( \WP_Post $post ): bool {
		return RuleRepository::POST_TYPE === $post->post_type || 'publish' === $post->post_status;
	}

	/**
	 * Whether a post is a revision or an autosave.
	 *
	 * @param \WP_Post $post Post.
	 * @return bool
	 */
	private static function is_revision( \WP_Post $post ): bool {
		return 'revision' === $post->post_type
			|| false !== wp_is_post_revision( $post->ID )
			|| false !== wp_is_post_autosave( $post->ID );
	}
}
