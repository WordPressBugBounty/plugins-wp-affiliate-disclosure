<?php
/**
 * Match counts per rule, overlaps and reach (ENG-16, ENG-17, ENG-21, ENG-22).
 *
 * @package WP_Affiliate_Disclosure
 */

declare(strict_types=1);

namespace WPADC\Disclosure;

defined( 'ABSPATH' ) || exit;

/**
 * One pass over the published posts of the public post types, newest first,
 * in batches. For each post it asks Resolver who wins each automatic
 * placement (the render loop's own answer, never rendered) and tallies:
 *
 *  - `shows`: Live rule wins at least one automatic placement (block wins,
 *    per-post disable and placement overrides, Matcher) on the post.
 *  - `targets`: the rule's targeting (post type, condition, exception)
 *    matches the post, whatever the rule's status or the other rules do.
 *    Computed for every Live, Draft, Pending and Private rule.
 *  - `per_placement`: posts won per automatic placement.
 *  - `example_post_id`: the newest post the rule shows on (0 for none).
 *
 * Shortcode and widget placements are not counted. `shows`, `targets` and
 * each `per_placement` value saturate at 1,001 (ENG-17); overlaps and reach
 * are exact. See display() for the "1,000+" display value.
 */
final class MatchCounter {

	/** The value a counter stops at: one above the displayed limit (ENG-17). */
	const CAP = 1001;

	/** Largest count displayed as a plain number. */
	const DISPLAY_LIMIT = 1000;

	/** Posts per batch. */
	const BATCH = 200;

	/** Most post IDs listed in one overlap group (ENG-18). */
	const OVERLAP_POST_IDS = 20;

	/** Rule statuses that have a count (Rule::STATUSES). */
	const RULE_STATUSES = array( 'publish', 'draft', 'pending', 'private' );

	/**
	 * Run the pass.
	 *
	 * `$context` is the Resolver context (`rule`: an unsaved draft treated as
	 * Live in place of its saved copy). Writes nothing.
	 *
	 * @param array $context Optional, see Resolver.
	 * @return array {
	 *     @type array $by_rule  Rule ID (string) => `shows`, `targets`, `per_placement`, `example_post_id`.
	 *     @type array $overlaps Groups: `placement`, `rule_ids`, `winner_id`, `posts`, `post_ids`.
	 *     @type array $reach    `posts`, `site_posts`.
	 * }
	 */
	public static function compute( array $context = array() ): array {
		// Block detection results are per request; the content may have changed since.
		State::reset_cache();

		$live      = Resolver::rules( $context );
		$targeting = self::targeting_rules( $live );
		$by_rule   = array();
		foreach ( $targeting as $rule ) {
			$by_rule[ (string) $rule['id'] ] = array(
				'shows'           => 0,
				'targets'         => 0,
				'per_placement'   => array(),
				'example_post_id' => 0,
			);
		}

		$overlaps = array();
		$reach    = array(
			'posts'      => 0,
			'site_posts' => 0,
		);

		$resolve_context = array( 'rules' => $live );
		$page            = 1;
		do {
			$ids = self::batch( $page );
			if ( empty( $ids ) ) {
				break;
			}
			_prime_post_caches( $ids, true, true );

			foreach ( $ids as $post_id ) {
				$post = get_post( $post_id );
				if ( ! $post instanceof \WP_Post ) {
					continue;
				}

				foreach ( $targeting as $rule ) {
					if ( Matcher::matches_post_type( $rule, $post )
						&& Matcher::matches_condition( $rule, $post )
						&& ! Matcher::is_excluded( $rule, $post ) ) {
						$key                         = (string) $rule['id'];
						$by_rule[ $key ]['targets'] = min( self::CAP, $by_rule[ $key ]['targets'] + 1 );
					}
				}

				$resolved = Resolver::resolve( $post, $resolve_context );

				foreach ( $resolved['placements'] as $placement => $info ) {
					$key = (string) $info['winner'];
					if ( ! isset( $by_rule[ $key ] ) ) {
						continue;
					}
					$count = isset( $by_rule[ $key ]['per_placement'][ $placement ] ) ? $by_rule[ $key ]['per_placement'][ $placement ] : 0;
					$by_rule[ $key ]['per_placement'][ $placement ] = min( self::CAP, $count + 1 );

					if ( count( $info['matching'] ) >= 2 ) {
						self::add_overlap( $overlaps, $placement, $info['matching'], $post_id );
					}
				}
				foreach ( $resolved['shown'] as $rule_id ) {
					$key = (string) $rule_id;
					if ( ! isset( $by_rule[ $key ] ) ) {
						continue;
					}
					$by_rule[ $key ]['shows'] = min( self::CAP, $by_rule[ $key ]['shows'] + 1 );
					if ( 0 === $by_rule[ $key ]['example_post_id'] ) {
						$by_rule[ $key ]['example_post_id'] = $post_id;
					}
				}

				if ( $resolved['block'] || ! empty( $resolved['shown'] ) ) {
					++$reach['posts'];
					if ( $resolved['block_site'] || $resolved['site_look'] ) {
						++$reach['site_posts'];
					}
				}
			}

			// Keep memory flat on large sites; the rule list is held in memory.
			if ( function_exists( 'wp_cache_flush_runtime' ) && ! wp_using_ext_object_cache() ) {
				wp_cache_flush_runtime();
			}
			++$page;
		} while ( count( $ids ) >= self::BATCH );

		return array(
			'by_rule'  => $by_rule,
			'overlaps' => self::finish_overlaps( $overlaps ),
			'reach'    => $reach,
		);
	}

	/**
	 * Display values for a count: `number` (saturated at 1,001) and `label`
	 * ("1,000" for exactly 1,000, "1,000+" above it) (ENG-17, WE-14).
	 *
	 * @param int $count Count.
	 * @return array{number:int,label:string}
	 */
	public static function display( int $count ): array {
		$count = max( 0, min( self::CAP, $count ) );
		if ( $count > self::DISPLAY_LIMIT ) {
			/* translators: %s: the largest number shown exactly, formatted. */
			$label = sprintf( __( '%s+', 'wp-affiliate-disclosure' ), number_format_i18n( self::DISPLAY_LIMIT ) );
		} else {
			$label = number_format_i18n( $count );
		}
		return array(
			'number' => $count,
			'label'  => $label,
		);
	}

	/**
	 * The public post types the pass covers: every public type except
	 * attachments.
	 *
	 * @return string[]
	 */
	public static function post_types(): array {
		$types = get_post_types( array( 'public' => true ) );
		unset( $types['attachment'] );
		return array_values( $types );
	}

	/**
	 * Post IDs of one batch: published posts, newest first.
	 *
	 * @param int $page Page, from 1.
	 * @return int[]
	 */
	private static function batch( int $page ): array {
		$types = self::post_types();
		if ( empty( $types ) ) {
			return array();
		}
		$query = new \WP_Query(
			array(
				'post_type'              => $types,
				'post_status'            => 'publish',
				'posts_per_page'         => self::BATCH,
				'paged'                  => $page,
				'orderby'                => array(
					'date' => 'DESC',
					'ID'   => 'DESC',
				),
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'ignore_sticky_posts'    => true,
				'suppress_filters'       => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
		return array_map( 'intval', (array) $query->posts );
	}

	/**
	 * Every rule that has a count: the Live rules (with any draft context
	 * applied) and the Draft, Pending and Private rules, as arrays that carry
	 * the targeting keys. A Live rule overrides nothing here: ID lists are
	 * disjoint.
	 *
	 * @param array[] $live Resolver::rules() result.
	 * @return array[]
	 */
	private static function targeting_rules( array $live ): array {
		$ids = array();
		foreach ( $live as $rule ) {
			$ids[] = (int) $rule['id'];
		}
		$rules = $live;

		$others = get_posts(
			array(
				'post_type'        => RuleRepository::POST_TYPE,
				'post_status'      => array_values( array_diff( self::RULE_STATUSES, array( 'publish' ) ) ),
				'posts_per_page'   => -1,
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'fields'           => 'ids',
				'no_found_rows'    => true,
				'suppress_filters' => true,
			)
		);
		foreach ( array_map( 'intval', (array) $others ) as $id ) {
			if ( in_array( $id, $ids, true ) ) {
				continue; // An unsaved draft in the context stands in for its saved copy.
			}
			$rules[] = array(
				'id'                 => $id,
				'post_type'          => (string) get_post_meta( $id, '_wpadc_post_type', true ),
				'condition'          => (string) get_post_meta( $id, '_wpadc_condition', true ),
				'ids'                => (string) get_post_meta( $id, '_wpadc_ids', true ),
				'taxonomies'         => (string) get_post_meta( $id, '_wpadc_taxonomies', true ),
				'advanced_filter'    => (string) get_post_meta( $id, '_wpadc_advanced_filter', true ),
				'exclude_taxonomies' => (string) get_post_meta( $id, '_wpadc_exclude_taxonomies', true ),
				'excludes_ids'       => (string) get_post_meta( $id, '_wpadc_excludes_ids', true ),
			);
		}

		return $rules;
	}

	/**
	 * Record a post in an overlap group.
	 *
	 * @param array  $overlaps  Groups so far, keyed by placement and rule IDs.
	 * @param string $placement Placement.
	 * @param int[]  $matching  Matching rule IDs, winner first.
	 * @param int    $post_id   Post ID.
	 * @return void
	 */
	private static function add_overlap( array &$overlaps, string $placement, array $matching, int $post_id ): void {
		$key = $placement . ':' . implode( ',', $matching );
		if ( ! isset( $overlaps[ $key ] ) ) {
			$overlaps[ $key ] = array(
				'placement' => $placement,
				'rule_ids'  => array_map( 'intval', $matching ),
				'winner_id' => (int) $matching[0],
				'posts'     => 0,
				'post_ids'  => array(),
			);
		}
		++$overlaps[ $key ]['posts'];
		if ( count( $overlaps[ $key ]['post_ids'] ) < self::OVERLAP_POST_IDS ) {
			$overlaps[ $key ]['post_ids'][] = $post_id;
		}
	}

	/**
	 * Overlap groups as a list: most posts first, then placement order.
	 *
	 * @param array $overlaps Groups keyed by placement and rule IDs.
	 * @return array[]
	 */
	private static function finish_overlaps( array $overlaps ): array {
		$groups = array_values( $overlaps );
		usort(
			$groups,
			static function ( $a, $b ) {
				if ( $a['posts'] !== $b['posts'] ) {
					return $a['posts'] > $b['posts'] ? -1 : 1;
				}
				$order = array_flip( PostOverrides::AUTO_POSITIONS );
				$pa    = $order[ $a['placement'] ] ?? 99;
				$pb    = $order[ $b['placement'] ] ?? 99;
				return $pa <=> $pb;
			}
		);
		return $groups;
	}
}
