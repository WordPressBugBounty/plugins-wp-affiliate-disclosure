<?php
declare(strict_types=1);
namespace WPADC\Disclosure;

defined( 'ABSPATH' ) || exit;

/**
 * Rule loading and order for every render path (ENG-1, ENG-2, ENG-4, ENG-8).
 *
 * - Only Live rules (`post_status = publish`) are ever returned for rendering:
 *   automatic placements, the shortcodes (including `rule="ID"`) and linked
 *   blocks all read through here, so a Draft, trashed or deleted rule never
 *   renders (ENG-2, ED-17, WE-3).
 * - Every Live rule loads on every tier: there is no Freemius gate (ENG-8).
 * - Order (ENG-4): `_wpadc_priority` ascending, ties by post ID ascending;
 *   Live rules with no priority meta load too, after every ranked rule, by ID.
 *   The query has no `meta_key` (that would drop unranked rules, as 1.5 did)
 *   and the order is decided in PHP.
 *
 * Rule arrays have exactly the keys and defaults the 1.5 model built
 * (`WPADC_Disclosure_Statement_Model::get_disclosure_rules()`), so the legacy
 * controller and view are unchanged.
 */
final class RuleRepository {

	/** Rule post type. */
	const POST_TYPE = 'wpadc';

	/** Priority meta key. */
	const PRIORITY_KEY = '_wpadc_priority';

	/**
	 * Every Live rule in ENG-4 order, as a 0-indexed list of rule arrays.
	 *
	 * @return array[]
	 */
	public static function live_rules(): array {
		$query = new \WP_Query(
			array(
				'post_type'              => self::POST_TYPE,
				'post_status'            => 'publish',
				'posts_per_page'         => -1,
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
			)
		);

		$ids = array_map( 'intval', (array) $query->posts );
		if ( empty( $ids ) ) {
			return array();
		}
		update_meta_cache( 'post', $ids );

		$ranked   = array();
		$unranked = array();
		foreach ( $ids as $id ) {
			$rule = self::build( $id );
			if ( self::is_ranked( $id ) ) {
				$ranked[] = $rule;
			} else {
				$unranked[] = $rule;
			}
		}

		usort( $ranked, array( self::class, 'compare' ) );
		// $unranked is already in ID order (query order).

		return array_merge( $ranked, $unranked );
	}

	/**
	 * One Live rule by ID, or null when the ID is not a `wpadc` post with
	 * status `publish` (Draft, trash, deleted, another post type).
	 *
	 * @param int $id Rule ID.
	 * @return array|null
	 */
	public static function find_live( int $id ): ?array {
		return self::is_live( $id ) ? self::build( $id ) : null;
	}

	/**
	 * Whether the ID is a Live rule.
	 *
	 * @param int $id Rule ID.
	 * @return bool
	 */
	public static function is_live( int $id ): bool {
		if ( $id <= 0 ) {
			return false;
		}
		$post = get_post( $id );
		return $post instanceof \WP_Post && self::POST_TYPE === $post->post_type && 'publish' === $post->post_status;
	}

	/**
	 * Priority for a new rule: the highest priority of the non-trash rules
	 * plus 1 (1 when there is none). Rules with no priority meta are ignored.
	 *
	 * @return int
	 */
	public static function next_priority(): int {
		$ids = get_posts(
			array(
				'post_type'        => self::POST_TYPE,
				'post_status'      => 'any', // Every status except trash and auto-draft.
				'posts_per_page'   => -1,
				'fields'           => 'ids',
				'no_found_rows'    => true,
				'suppress_filters' => true,
			)
		);

		$max = 0;
		foreach ( array_map( 'intval', (array) $ids ) as $id ) {
			if ( self::is_ranked( $id ) ) {
				$max = max( $max, (int) get_post_meta( $id, self::PRIORITY_KEY, true ) );
			}
		}
		return $max + 1;
	}

	/**
	 * Write priorities 1..n in the given order. Non-positive and repeated
	 * IDs are skipped.
	 *
	 * @param int[] $ids Rule IDs, first = priority 1.
	 * @return void
	 */
	public static function write_order( array $ids ): void {
		$priority = 0;
		$seen     = array();
		foreach ( $ids as $id ) {
			$id = (int) $id;
			if ( $id <= 0 || isset( $seen[ $id ] ) ) {
				continue;
			}
			$seen[ $id ] = true;
			++$priority;
			update_post_meta( $id, self::PRIORITY_KEY, $priority );
		}
	}

	/**
	 * ENG-4 comparator for rule arrays (`priority`, `id`): priority
	 * ascending, then ID ascending. Unranked rules are placed by
	 * live_rules(), not here.
	 *
	 * @param array $a Rule array.
	 * @param array $b Rule array.
	 * @return int
	 */
	public static function compare( $a, $b ): int {
		$pa = (int) ( $a['priority'] ?? 0 );
		$pb = (int) ( $b['priority'] ?? 0 );
		if ( $pa !== $pb ) {
			return $pa < $pb ? -1 : 1;
		}
		$ia = (int) ( $a['id'] ?? 0 );
		$ib = (int) ( $b['id'] ?? 0 );
		if ( $ia === $ib ) {
			return 0;
		}
		return $ia < $ib ? -1 : 1;
	}

	/**
	 * Whether the rule has a priority meta row (1.5's `meta_key` query
	 * returned exactly these rules).
	 *
	 * @param int $id Rule ID.
	 * @return bool
	 */
	private static function is_ranked( int $id ): bool {
		return metadata_exists( 'post', $id, self::PRIORITY_KEY );
	}

	/**
	 * The rule array, keys and defaults exactly as the 1.5 model built them.
	 *
	 * @param int $id Rule ID.
	 * @return array
	 */
	private static function build( int $id ): array {
		return array(
			'id'                      => $id,
			'disclosure_statement'    => self::meta( $id, 'disclosure_statement', '' ),
			'statement_position'      => self::meta( $id, 'statement_position', 'before-after-content' ),
			'priority'                => intval( self::meta( $id, 'priority', 1 ) ),
			'post_type'               => self::meta( $id, 'post_type', 'post' ),
			'condition'               => self::meta( $id, 'condition', 'none' ),
			'ids'                     => self::meta( $id, 'ids', '' ),
			'taxonomies'              => self::meta( $id, 'taxonomies', '' ),
			'advanced_filter'         => self::meta( $id, 'advanced_filter', '' ),
			'exclude_taxonomies'      => self::meta( $id, 'exclude_taxonomies', '' ),
			'excludes_ids'            => self::meta( $id, 'excludes_ids', '' ),
			'customize_appearance'    => self::meta( $id, 'customize_appearance', 0 ),
			'style_preset'            => self::meta( $id, 'style_preset', '' ),
			'content_parent_selector' => self::meta( $id, 'content_parent_selector', '.entry-content' ),
		);
	}

	/**
	 * One rule meta value through wpadcb_get_meta() (and its filter), as 1.5 read it.
	 *
	 * @param int    $id      Rule ID.
	 * @param string $key     Meta key without prefix.
	 * @param mixed  $default Default.
	 * @return mixed
	 */
	private static function meta( int $id, string $key, $default ) {
		if ( function_exists( 'wpadcb_get_meta' ) ) {
			return wpadcb_get_meta(
				array(
					'id'      => $id,
					'key'     => $key,
					'default' => $default,
				)
			);
		}
		return get_post_meta( $id, '_wpadc_' . $key, true );
	}
}
