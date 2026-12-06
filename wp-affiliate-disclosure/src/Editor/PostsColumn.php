<?php
/**
 * The "Disclosure" column of the post list screens and its "Why this
 * disclosure?" row action (ED-37, OPEN-6).
 *
 * @package WP_Affiliate_Disclosure
 */

declare(strict_types=1);

namespace WPADC\Editor;

defined( 'ABSPATH' ) || exit;

use WPADC\Disclosure\Resolver;

/**
 * One cell per row, from Resolver::explain() on the saved post (the same call
 * the editor card and the Help checker make): never `the_content`, never a
 * render of the post. Registered only at or above the floor, from
 * Plugin::register_v15_services().
 */
final class PostsColumn {

	/** Column key. */
	const COLUMN = 'wpadc_disclosure';

	/**
	 * Whether the caches of the page of rows were primed in this request.
	 *
	 * @var bool
	 */
	private static $primed = false;

	/**
	 * ID of the post whose cell is being built (0 outside a cell).
	 *
	 * @var int
	 */
	private static $current = 0;

	/**
	 * Hook the list screens.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'load-edit.php', array( $this, 'hook_list_screen' ) );
	}

	/**
	 * On a list screen of a supported post type (Posts, Pages and the types a
	 * rule targets), add the column and the row action.
	 *
	 * @return void
	 */
	public function hook_list_screen(): void {
		$screen = get_current_screen();
		if ( ! $screen || '' === (string) $screen->post_type ) {
			return;
		}
		$type = (string) $screen->post_type;
		if ( ! in_array( $type, PostMeta::supported_post_types(), true ) ) {
			return;
		}

		self::$primed = false;
		add_filter( "manage_{$type}_posts_columns", array( $this, 'add_column' ) );
		add_action( "manage_{$type}_posts_custom_column", array( $this, 'render_cell' ), 10, 2 );
		add_filter( 'post_row_actions', array( $this, 'row_actions' ), 10, 2 );
		add_filter( 'page_row_actions', array( $this, 'row_actions' ), 10, 2 );
	}

	/**
	 * Add the "Disclosure" column after the title.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	public function add_column( $columns ) {
		$columns = (array) $columns;
		$label   = __( 'Disclosure', 'wp-affiliate-disclosure' );
		$out     = array();
		$added   = false;
		foreach ( $columns as $key => $title ) {
			$out[ $key ] = $title;
			if ( 'title' === $key ) {
				$out[ self::COLUMN ] = $label;
				$added               = true;
			}
		}
		if ( ! $added ) {
			$out[ self::COLUMN ] = $label;
		}
		return $out;
	}

	/**
	 * Print one cell.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Post ID.
	 * @return void
	 */
	public function render_cell( $column, $post_id ): void {
		if ( self::COLUMN !== $column ) {
			return;
		}
		$post = get_post( (int) $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		self::prime_page_of_rows();

		// The rule matcher asks for the post's terms with wp_get_post_terms(), which
		// queries the database even when the term cache is primed; answer it from
		// the primed cache while this cell is built.
		self::$current = (int) $post->ID;
		add_filter( 'terms_pre_query', array( self::class, 'terms_from_cache' ), 10, 2 );
		try {
			$resolution = Resolver::explain( $post );
		} finally {
			remove_filter( 'terms_pre_query', array( self::class, 'terms_from_cache' ), 10 );
			self::$current = 0;
		}

		$cell  = self::cell( $resolution );
		$title = '' !== $cell['title'] ? ' title="' . esc_attr( $cell['title'] ) . '"' : '';
		echo '<span class="wpadc-disclosure-cell"' . $title . '>' . esc_html( $cell['text'] ) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
	}

	/**
	 * The cell for an explain() result (ED-37): "Block", "Automatic (<rule>)",
	 * both ("Block, Automatic (<rule>)"), "Off for this post" or "None". When
	 * several rules show automatic disclosures the cell names the first and
	 * adds "+<n> more", with the full list as the title.
	 *
	 * @param array $resolution Resolver::explain() result.
	 * @return array{text:string,title:string}
	 */
	public static function cell( array $resolution ): array {
		$names = array();
		foreach ( (array) ( $resolution['matched_rules'] ?? array() ) as $rule ) {
			$names[ (int) $rule['rule_id'] ] = (string) $rule['name'];
		}

		$has_block = false;
		$auto      = array();
		foreach ( (array) ( $resolution['shown'] ?? array() ) as $line ) {
			if ( 'block' === $line['kind'] || 'fallback' === $line['kind'] ) {
				$has_block = true;
			} elseif ( 'automatic' === $line['kind'] ) {
				$id = (int) $line['rule_id'];
				if ( ! isset( $auto[ $id ] ) ) {
					$auto[ $id ] = $names[ $id ] ?? '';
				}
			}
		}

		if ( ! $has_block && array() === $auto ) {
			return array(
				'text'  => empty( $resolution['skip'] )
					? __( 'None', 'wp-affiliate-disclosure' )
					: __( 'Off for this post', 'wp-affiliate-disclosure' ),
				'title' => '',
			);
		}

		$parts = array();
		$title = '';
		if ( $has_block ) {
			$parts[] = __( 'Block', 'wp-affiliate-disclosure' );
		}
		if ( array() !== $auto ) {
			$list = array_values( $auto );
			/* translators: %s: rule name, for example "A · Reviews disclosure". */
			$text = sprintf( __( 'Automatic (%s)', 'wp-affiliate-disclosure' ), $list[0] );
			if ( count( $list ) > 1 ) {
				/* translators: %d: number of further rules. */
				$text .= ' ' . sprintf( __( '+%d more', 'wp-affiliate-disclosure' ), count( $list ) - 1 );
				$title = implode( ', ', $list );
			}
			$parts[] = $text;
		}

		return array(
			'text'  => implode( ', ', $parts ),
			'title' => $title,
		);
	}

	/**
	 * Add "Why this disclosure?" for users who can open the rules and Help
	 * screens, linking to the Help checker for the post (HLP-8).
	 *
	 * @param array    $actions Row actions.
	 * @param \WP_Post $post    Post.
	 * @return array
	 */
	public function row_actions( $actions, $post ) {
		if ( ! current_user_can( 'manage_options' ) || ! $post instanceof \WP_Post || 'trash' === $post->post_status ) {
			return $actions;
		}
		$url = add_query_arg(
			array(
				'page' => 'wpadc-help',
				'tab'  => 'checker',
				'post' => (int) $post->ID,
			),
			admin_url( 'admin.php' )
		);
		/* translators: %s: post title. */
		$aria = sprintf( __( 'Why this disclosure? %s', 'wp-affiliate-disclosure' ), '“' . get_the_title( $post ) . '”' );

		$actions['wpadc_why'] = '<a href="' . esc_url( $url ) . '" aria-label="' . esc_attr( $aria ) . '">' . esc_html__( 'Why this disclosure?', 'wp-affiliate-disclosure' ) . '</a>';
		return $actions;
	}

	/**
	 * Prime the meta and term caches of the page of rows once, so the cells
	 * read the override meta and terms without a query per row.
	 *
	 * @return void
	 */
	private static function prime_page_of_rows(): void {
		if ( self::$primed ) {
			return;
		}
		self::$primed = true;

		global $wp_query;
		if ( ! $wp_query instanceof \WP_Query || empty( $wp_query->posts ) ) {
			return;
		}
		$by_type = array();
		foreach ( $wp_query->posts as $row ) {
			if ( $row instanceof \WP_Post ) {
				$by_type[ $row->post_type ][] = (int) $row->ID;
			}
		}
		foreach ( $by_type as $type => $ids ) {
			update_meta_cache( 'post', $ids );
			update_object_term_cache( $ids, $type );
		}
	}

	/**
	 * `terms_pre_query`: the terms of the current post and one taxonomy, read
	 * from the primed object term cache in the order the query would return
	 * them (by name). Any other term query, or a cache miss, runs as usual.
	 *
	 * @param array|null    $terms Terms found so far (null: not answered).
	 * @param \WP_Term_Query $query The term query.
	 * @return array|null
	 */
	public static function terms_from_cache( $terms, $query ) {
		if ( null !== $terms || self::$current <= 0 || ! $query instanceof \WP_Term_Query ) {
			return $terms;
		}
		$vars       = (array) $query->query_vars;
		$object_ids = array_map( 'intval', (array) ( $vars['object_ids'] ?? array() ) );
		$taxonomies = (array) ( $vars['taxonomy'] ?? array() );
		if ( array( self::$current ) !== $object_ids || 1 !== count( $taxonomies ) || 'all' !== ( $vars['fields'] ?? '' ) ) {
			return $terms;
		}
		foreach ( array( 'include', 'exclude', 'exclude_tree', 'name', 'slug', 'search', 'name__like', 'description__like', 'meta_query', 'meta_key' ) as $key ) {
			if ( ! empty( $vars[ $key ] ) ) {
				return $terms;
			}
		}
		if ( 'name' !== ( $vars['orderby'] ?? '' ) || 'ASC' !== strtoupper( (string) ( $vars['order'] ?? '' ) ) || ! empty( $vars['hide_empty'] ) || ! empty( $vars['number'] ) ) {
			return $terms;
		}
		$cached = get_object_term_cache( self::$current, (string) reset( $taxonomies ) );
		if ( ! is_array( $cached ) ) {
			return $terms;
		}
		foreach ( $cached as $term ) {
			if ( ! $term instanceof \WP_Term ) {
				return $terms;
			}
		}
		usort(
			$cached,
			static function ( $a, $b ): int {
				return strcasecmp( $a->name, $b->name );
			}
		);
		return $cached;
	}

	/**
	 * Test seam: forget that the caches were primed.
	 *
	 * @return void
	 */
	public static function reset_request_state(): void {
		self::$primed = false;
	}
}
