<?php
/**
 * REST: the Help checker (HLP-17 `GET /help/find`, HLP-18 `GET /help/check`).
 *
 * @package WP_Affiliate_Disclosure
 */

declare(strict_types=1);

namespace WPADC\API;

defined( 'ABSPATH' ) || exit;

use WP_Error;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WPADC\Disclosure\Matcher;
use WPADC\Disclosure\Resolver;
use WPADC\Disclosure\RuleStore;
use WPADC\Editor\PostMeta;

/**
 * The checker answers "why does or doesn't a disclosure show on this post?"
 * from the one resolution path: `check` calls Resolver::explain() on the
 * saved post, the same call `GET /rules/resolve` makes (HLP-9), so the
 * checker, the editor sidebar and the Posts column cannot disagree. The
 * verdict, status note, steps and fixes are derived from that resolution;
 * nothing is resolved twice and nothing is written.
 */
final class HelpController {

	/** Most posts `find` returns (HLP-6). */
	const FIND_LIMIT = 10;

	/** Statuses the checker looks at. Auto-drafts and revisions are not posts a visitor could see. */
	const STATUSES = array( 'publish', 'draft', 'pending', 'future', 'private', 'trash' );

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
			'/help/find',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'find' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => array(
						'q' => array(
							'type'              => 'string',
							'sanitize_callback' => array( self::class, 'sanitize_query' ),
						),
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/help/check',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'check' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => array(
						'post_id' => array(
							'type'              => 'integer',
							'sanitize_callback' => 'absint',
						),
						// The page URL's own name for it (`&post=N`), accepted as an alias.
						'post'    => array(
							'type'              => 'integer',
							'sanitize_callback' => 'absint',
						),
					),
				),
			)
		);
	}

	/**
	 * Capability check: `manage_options`, 401 when signed out.
	 *
	 * @return bool|WP_Error
	 */
	public function permissions_check() {
		if ( ! is_user_logged_in() ) {
			return new WP_Error( 'rest_forbidden', __( 'You must be logged in to use the checker.', 'wp-affiliate-disclosure' ), array( 'status' => 401 ) );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'rest_forbidden', __( 'You do not have permission to use the checker.', 'wp-affiliate-disclosure' ), array( 'status' => 403 ) );
		}
		return true;
	}

	/**
	 * Trim a search string.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function sanitize_query( $value ): string {
		return is_scalar( $value ) ? trim( wp_strip_all_tags( (string) $value ) ) : '';
	}

	/* ------------------------------------------------------------------ */
	/* GET /help/find                                                     */
	/* ------------------------------------------------------------------ */

	/**
	 * Up to ten posts by ID, an address on this site, a slug or a title
	 * fragment (HLP-6, HLP-17). An ID or an address match comes first.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function find( WP_REST_Request $request ) {
		$q = self::sanitize_query( $request->get_param( 'q' ) );
		if ( '' === $q ) {
			return new WP_Error( 'wpadc_help_empty_query', __( 'Enter a post title or address.', 'wp-affiliate-disclosure' ), array( 'status' => 400 ) );
		}

		$ids = array();
		if ( preg_match( '/^\d+$/', $q ) ) {
			$ids[] = (int) $q;
		}
		if ( preg_match( '#^(https?:)?//#i', $q ) || '/' === substr( $q, 0, 1 ) ) {
			$ids = array_merge( $ids, $this->ids_for_address( $q ) );
		}
		$ids = array_merge( $ids, $this->ids_for_text( $q ) );

		$found = array();
		foreach ( $ids as $id ) {
			$post = $this->checkable_post( (int) $id );
			if ( null === $post || isset( $found[ $post->ID ] ) ) {
				continue;
			}
			$found[ $post->ID ] = array(
				'id'     => (int) $post->ID,
				'title'  => self::title( $post ),
				'type'   => (string) $post->post_type,
				'status' => (string) $post->post_status,
			);
			if ( count( $found ) >= self::FIND_LIMIT ) {
				break;
			}
		}

		return new WP_REST_Response( array_values( $found ) );
	}

	/**
	 * Post IDs for an address on this site: the permalink, `?p=` and
	 * `?page_id=`, then the last path segment as a slug (a draft or trashed
	 * post has no pretty permalink for `url_to_postid()`). An address on
	 * another site gives nothing.
	 *
	 * @param string $address Address or path.
	 * @return int[]
	 */
	private function ids_for_address( string $address ): array {
		$home      = wp_parse_url( home_url() );
		$parts     = wp_parse_url( $address );
		$home_host = is_array( $home ) && isset( $home['host'] ) ? strtolower( (string) $home['host'] ) : '';
		if ( ! is_array( $parts ) ) {
			return array();
		}
		if ( isset( $parts['host'] ) && strtolower( (string) $parts['host'] ) !== $home_host ) {
			return array();
		}

		$ids = array();
		$url = isset( $parts['host'] ) ? $address : home_url( (string) ( $parts['path'] ?? '' ) );
		$id  = (int) url_to_postid( $url );
		if ( $id > 0 ) {
			$ids[] = $id;
		}

		if ( isset( $parts['query'] ) ) {
			$args = array();
			parse_str( (string) $parts['query'], $args );
			foreach ( array( 'p', 'page_id' ) as $key ) {
				if ( isset( $args[ $key ] ) && is_scalar( $args[ $key ] ) && (int) $args[ $key ] > 0 ) {
					$ids[] = (int) $args[ $key ];
				}
			}
		}

		$path = trim( (string) ( $parts['path'] ?? '' ), '/' );
		if ( '' !== $path ) {
			$segments = explode( '/', $path );
			$slug     = preg_replace( '/__trashed(-\d+)?$/', '', (string) end( $segments ) );
			$slug     = sanitize_title( (string) $slug );
			if ( '' !== $slug ) {
				// A trashed post's slug carries the `__trashed` suffix.
				$ids = array_merge( $ids, $this->query_ids( '', $slug ), $this->query_ids( '', $slug . '__trashed' ) );
			}
		}
		return $ids;
	}

	/**
	 * Post IDs whose slug is the text or whose title contains it, newest first.
	 *
	 * @param string $text Search text.
	 * @return int[]
	 */
	private function ids_for_text( string $text ): array {
		return $this->query_ids( $text, sanitize_title( $text ) );
	}

	/**
	 * One query over the checkable types and statuses.
	 *
	 * @param string $title_fragment Title fragment ('' for none).
	 * @param string $slug           Exact slug ('' for none).
	 * @return int[]
	 */
	private function query_ids( string $title_fragment, string $slug ): array {
		global $wpdb;

		$types = $this->post_types();
		$where = array();
		$args  = array();
		if ( '' !== $title_fragment ) {
			$where[] = 'post_title LIKE %s';
			$args[]  = '%' . $wpdb->esc_like( $title_fragment ) . '%';
		}
		if ( '' !== $slug ) {
			$where[] = 'post_name = %s';
			$args[]  = $slug;
		}
		if ( array() === $where ) {
			return array();
		}

		$type_marks   = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
		$status_marks = implode( ', ', array_fill( 0, count( self::STATUSES ), '%s' ) );
		$sql          = "SELECT ID FROM {$wpdb->posts} WHERE post_type IN ($type_marks) AND post_status IN ($status_marks) AND (" . implode( ' OR ', $where ) . ') ORDER BY post_date DESC, ID DESC LIMIT %d';
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- the placeholders are built above and every value is passed to prepare().
		$rows = $wpdb->get_col( $wpdb->prepare( $sql, array_merge( $types, self::STATUSES, $args, array( self::FIND_LIMIT ) ) ) );
		return array_map( 'intval', (array) $rows );
	}

	/**
	 * Post, Page and every post type a rule targets (plus the types the
	 * editor features support).
	 *
	 * @return string[]
	 */
	private function post_types(): array {
		$types = array( 'post', 'page' );
		foreach ( array_merge( PostMeta::rule_post_types(), PostMeta::supported_post_types() ) as $type ) {
			$type = (string) $type;
			if ( '' !== $type && 'wpadc' !== $type && post_type_exists( $type ) && ! in_array( $type, $types, true ) ) {
				$types[] = $type;
			}
		}
		return $types;
	}

	/**
	 * The post, when it is one the checker covers.
	 *
	 * @param int $id Post ID.
	 * @return WP_Post|null
	 */
	private function checkable_post( int $id ): ?WP_Post {
		if ( $id <= 0 ) {
			return null;
		}
		$post = get_post( $id );
		if ( ! $post instanceof WP_Post ) {
			return null;
		}
		if ( ! in_array( $post->post_type, $this->post_types(), true ) || ! in_array( $post->post_status, self::STATUSES, true ) ) {
			return null;
		}
		return $post;
	}

	/* ------------------------------------------------------------------ */
	/* GET /help/check                                                    */
	/* ------------------------------------------------------------------ */

	/**
	 * The checker's answer for one saved post (HLP-7, HLP-18).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function check( WP_REST_Request $request ) {
		$post_id = absint( $request->get_param( 'post_id' ) );
		if ( $post_id <= 0 ) {
			$post_id = absint( $request->get_param( 'post' ) );
		}
		if ( $post_id <= 0 ) {
			return new WP_Error( 'rest_missing_callback_param', __( 'Missing parameter(s): post_id', 'wp-affiliate-disclosure' ), array( 'status' => 400 ) );
		}
		$post = $this->checkable_post( $post_id );
		if ( null === $post ) {
			return new WP_Error( 'rest_post_invalid_id', __( 'Invalid post ID.', 'wp-affiliate-disclosure' ), array( 'status' => 404 ) );
		}

		// The same call GET /rules/resolve makes for the saved post (HLP-9).
		$resolution = Resolver::explain( $post );
		$trashed    = 'trash' === $post->post_status;
		$lines      = array();
		foreach ( (array) ( $resolution['shown'] ?? array() ) as $line ) {
			$lines[] = self::line_text( (array) $line );
		}
		$shows = array() !== $lines && ! $trashed;

		if ( $trashed ) {
			$verdict = __( 'Nothing shows: the post is in the Trash.', 'wp-affiliate-disclosure' );
		} elseif ( array() !== $lines ) {
			/* translators: %s: what shows, one or more lines joined by "; ", for example "Automatic disclosure, before the content, Soft style". */
			$verdict = sprintf( __( 'Shows: %s.', 'wp-affiliate-disclosure' ), implode( '; ', $lines ) );
		} else {
			/* translators: %s: why nothing shows, for example "No Live rule matches this post.". */
			$verdict = sprintf( __( 'Nothing shows on this post. %s', 'wp-affiliate-disclosure' ), (string) ( $resolution['why'] ?? '' ) );
		}

		list( $steps, $fixes ) = $this->steps_and_fixes( $post, $resolution );

		return new WP_REST_Response(
			array(
				'post'        => array(
					'id'       => (int) $post->ID,
					'title'    => self::title( $post ),
					'type'     => (string) $post->post_type,
					'status'   => (string) $post->post_status,
					'edit_url' => $trashed ? '' : (string) get_edit_post_link( $post, 'raw' ),
					'view_url' => $trashed ? '' : $this->view_url( $post ),
				),
				'shows'       => $shows,
				'verdict'     => $verdict,
				'status_note' => self::status_note( $post ),
				'steps'       => $steps,
				'fixes'       => $fixes,
				'resolution'  => $resolution,
			)
		);
	}

	/**
	 * One line of "what shows", as the editor sidebar words it (ED-24):
	 * "Disclosure block, after paragraph 1, Soft style" or
	 * "Automatic disclosure, before the content, no style".
	 *
	 * @param array $line A `shown` entry of the resolution.
	 * @return string
	 */
	public static function line_text( array $line ): string {
		if ( '' !== (string) ( $line['preset'] ?? '' ) ) {
			/* translators: %s: style name, for example "Soft". */
			$style = sprintf( __( '%s style', 'wp-affiliate-disclosure' ), (string) ( $line['preset_label'] ?? '' ) );
		} else {
			$style = __( 'no style', 'wp-affiliate-disclosure' );
		}
		if ( 'automatic' === ( $line['kind'] ?? '' ) ) {
			/* translators: 1: where it shows, for example "before the content". 2: style, for example "Soft style". */
			return sprintf( __( 'Automatic disclosure, %1$s, %2$s', 'wp-affiliate-disclosure' ), (string) ( $line['position_label'] ?? '' ), $style );
		}
		/* translators: 1: where it is, for example "after paragraph 1". 2: style, for example "Soft style". */
		return sprintf( __( 'Disclosure block, %1$s, %2$s', 'wp-affiliate-disclosure' ), (string) ( $line['position_label'] ?? '' ), $style );
	}

	/**
	 * The note under the verdict for a draft, private or trashed post.
	 *
	 * @param WP_Post $post Post.
	 * @return string|null
	 */
	private static function status_note( WP_Post $post ): ?string {
		switch ( $post->post_status ) {
			case 'draft':
				return __( "This post is a draft. Visitors don't see drafts, so nothing shows on the live site yet. Below is what it will show once published.", 'wp-affiliate-disclosure' );
			case 'private':
				return __( 'This post is private. Only logged-in users who can read private posts see it, with the disclosures below.', 'wp-affiliate-disclosure' );
			case 'trash':
				return __( "This post is in the Trash, so it isn't on the site at all.", 'wp-affiliate-disclosure' );
		}
		return null;
	}

	/**
	 * The steps (one per trail entry, HLP-7) and the fixes, with the rule
	 * order prefix on a rule's entries. A Draft rule gets "Turn on" only when
	 * it would match this post.
	 *
	 * @param WP_Post $post       Post.
	 * @param array   $resolution The resolution.
	 * @return array{0: array[], 1: array[]} Steps and fixes.
	 */
	private function steps_and_fixes( WP_Post $post, array $resolution ): array {
		$steps = array();
		$fixes = array();
		$add   = static function ( string $label, string $url ) use ( &$fixes ): void {
			if ( '' === $url ) {
				return;
			}
			foreach ( $fixes as $fix ) {
				if ( $fix['label'] === $label && $fix['url'] === $url ) {
					return;
				}
			}
			$fixes[] = array(
				'label' => $label,
				'url'   => $url,
			);
		};

		$builder = admin_url( 'admin.php?page=wpadc-builder' );
		$edit    = (string) get_edit_post_link( $post, 'raw' );
		if ( 'trash' === $post->post_status ) {
			$edit = '';
		}
		$trail = (array) ( $resolution['trail'] ?? array() );

		foreach ( $trail as $entry ) {
			$entry   = (array) $entry;
			$code    = (string) ( $entry['code'] ?? '' );
			$outcome = (string) ( $entry['outcome'] ?? '' );
			$rule_id = isset( $entry['rule_id'] ) ? (int) $entry['rule_id'] : 0;
			$name    = (string) ( $entry['rule_name'] ?? '' );
			$text    = (string) ( $entry['text'] ?? '' );

			if ( 'won' === $outcome || 'matched' === $outcome ) {
				$tone = 'ok';
			} elseif ( 'skipped' === $outcome ) {
				$tone = 'no';
			} else {
				$tone = 'info';
			}
			if ( 'block-present' === $code && 0 === $rule_id ) {
				$tone = 'info'; // The block doing its job is not a failure.
			}

			$edit_rule = $rule_id > 0 ? $builder . '&view=edit&id=' . $rule_id : '';

			if ( 'draft' === $code && $rule_id > 0 && $this->draft_would_match( $rule_id, $post ) ) {
				$text .= ' ' . __( 'It would match this post.', 'wp-affiliate-disclosure' );
				/* translators: %s: rule name. */
				$add( sprintf( __( 'Turn on "%s"', 'wp-affiliate-disclosure' ), $name ), $edit_rule );
			}
			if ( in_array( $code, array( 'condition', 'post-type', 'exclude', 'no-text' ), true ) ) {
				/* translators: %s: the rule's name. */
				$add( sprintf( __( 'Edit "%s"', 'wp-affiliate-disclosure' ), $name ), $edit_rule );
			}
			if ( 'post-disabled' === $code && 0 === $rule_id ) {
				$add( __( "Turn it back on in the post's sidebar", 'wp-affiliate-disclosure' ), $edit );
			}
			if ( 'block-ignored' === $code ) {
				$add( __( 'Fix the block in the editor', 'wp-affiliate-disclosure' ), $edit );
			}
			if ( 'lower-priority' === $code ) {
				$add( __( 'Change the rule order', 'wp-affiliate-disclosure' ), $builder );
			}

			if ( $rule_id > 0 && '' !== $name ) {
				/* translators: 1: the rule's position in the order, 2: rule name, 3: what the plugin found. */
				$text = sprintf( __( 'Rule %1$d "%2$s": %3$s', 'wp-affiliate-disclosure' ), (int) ( $entry['order'] ?? 0 ), $name, $text );
			}
			$steps[] = array(
				'tone' => $tone,
				'text' => $text,
			);
		}

		$skip = isset( $resolution['skip']['code'] ) ? (string) $resolution['skip']['code'] : '';
		if ( 'block-present' === $skip ) {
			$add( __( 'Open the post in the editor', 'wp-affiliate-disclosure' ), $edit );
		}

		// Nothing automatic can show and no rule matches: a new rule is the fix.
		$no_rule = array() === (array) ( $resolution['matched_rules'] ?? array() ) && null === ( $resolution['skip'] ?? null );
		if ( $no_rule && array() === (array) ( $resolution['shown'] ?? array() ) ) {
			$add( __( 'Add a disclosure rule', 'wp-affiliate-disclosure' ), $builder . '&view=new' );
		}

		return array( $steps, $fixes );
	}

	/**
	 * Whether a rule that is not Live would match the post if turned on:
	 * the same text, post type, condition and exception checks Live rules get.
	 *
	 * @param int     $rule_id Rule ID.
	 * @param WP_Post $post    Post.
	 * @return bool
	 */
	private function draft_would_match( int $rule_id, WP_Post $post ): bool {
		$rule       = RuleStore::values( $rule_id );
		$rule['id'] = $rule_id;
		return Matcher::MATCH === Matcher::evaluate( $rule, $post );
	}

	/**
	 * The address "View the post" opens: the preview for a post that is not
	 * published, the permalink otherwise.
	 *
	 * @param WP_Post $post Post.
	 * @return string
	 */
	private function view_url( WP_Post $post ): string {
		if ( in_array( $post->post_status, array( 'draft', 'pending', 'future' ), true ) ) {
			return (string) get_preview_post_link( $post );
		}
		return (string) get_permalink( $post );
	}

	/**
	 * The post's title as plain text (no entities, no texturizing); a
	 * placeholder when it has none.
	 *
	 * @param WP_Post $post Post.
	 * @return string
	 */
	private static function title( WP_Post $post ): string {
		$title = wp_specialchars_decode( wp_strip_all_tags( (string) get_post_field( 'post_title', $post->ID, 'raw' ) ), ENT_QUOTES );
		if ( '' === trim( $title ) ) {
			/* translators: %d: post ID. */
			return sprintf( __( '(no title) #%d', 'wp-affiliate-disclosure' ), (int) $post->ID );
		}
		return $title;
	}
}
