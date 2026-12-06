<?php
/**
 * The "which posts" sentence of a rule (APP-15, API-1 `summary`).
 *
 * @package WP_Affiliate_Disclosure
 */

declare(strict_types=1);

namespace WPADC\Disclosure;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the muted sentence under a rule name: "All posts", "Posts in
 * Reviews and Buying guides", "Specific posts: "Title"", "Specific posts:
 * none picked yet", with an exception suffix. Nothing is escaped here; the
 * app escapes on output.
 */
final class RuleSummary {

	/**
	 * The sentence for a rule.
	 *
	 * Accepts the REST shape (`post_types`, `condition`, `condition_targets`,
	 * `advanced_filter`, `advanced_filter_targets`) and the stored-meta shape
	 * (`post_type` CSV, `ids`, `taxonomies`, `excludes_ids`,
	 * `exclude_taxonomies`), so a saved rule and an unsaved draft read alike.
	 *
	 * @param array $rule Rule fields.
	 * @return string
	 */
	public static function sentence( array $rule ): string {
		$types     = self::post_types( $rule );
		$condition = isset( $rule['condition'] ) ? (string) $rule['condition'] : 'none';
		$plural    = self::types_phrase( $types );

		if ( 'ids' === $condition ) {
			$titles = self::titles( self::targets( $rule, 'condition_targets', 'ids' ) );
			if ( empty( $titles ) ) {
				$sentence = __( 'Specific posts: none picked yet', 'wp-affiliate-disclosure' );
			} else {
				/* translators: %s: quoted post titles, comma-separated. */
				$sentence = sprintf( __( 'Specific posts: %s', 'wp-affiliate-disclosure' ), implode( ', ', self::quote_all( $titles ) ) );
			}
		} elseif ( 'taxonomy' === $condition ) {
			$names = self::term_names( self::targets( $rule, 'condition_targets', 'taxonomies' ), $types );
			if ( empty( $names ) ) {
				/* translators: %s: post types, for example "Posts". */
				$sentence = sprintf( __( '%s in categories: none picked yet', 'wp-affiliate-disclosure' ), self::ucfirst( $plural ) );
			} else {
				/* translators: 1: post types, for example "Posts"; 2: term names, for example "Reviews and Buying guides". */
				$sentence = sprintf( __( '%1$s in %2$s', 'wp-affiliate-disclosure' ), self::ucfirst( $plural ), self::join( $names ) );
			}
		} elseif ( count( $types ) > 1 ) {
			$sentence = self::ucfirst( $plural ); // "Posts and pages".
		} else {
			/* translators: %s: post types, for example "posts". */
			$sentence = sprintf( __( 'All %s', 'wp-affiliate-disclosure' ), $plural );
		}

		return $sentence . self::exception_suffix( $rule, $types );
	}

	/**
	 * Join words as "a, b and c" (DS-71).
	 *
	 * @param string[] $items Items.
	 * @return string
	 */
	public static function join( array $items ): string {
		$items = array_values( $items );
		$count = count( $items );
		if ( $count < 2 ) {
			return $count ? $items[0] : '';
		}
		$last = array_pop( $items );
		/* translators: 1: comma-separated items, 2: the last item. */
		return sprintf( __( '%1$s and %2$s', 'wp-affiliate-disclosure' ), implode( ', ', $items ), $last );
	}

	/**
	 * The ", except ..." suffix, or ''.
	 *
	 * @param array    $rule  Rule fields.
	 * @param string[] $types Post types.
	 * @return string
	 */
	private static function exception_suffix( array $rule, array $types ): string {
		$filter = isset( $rule['advanced_filter'] ) ? (string) $rule['advanced_filter'] : '';

		if ( 'exclude_ids' === $filter ) {
			$titles = self::titles( self::targets( $rule, 'advanced_filter_targets', 'excludes_ids' ) );
			if ( ! empty( $titles ) ) {
				/* translators: %s: quoted post titles, comma-separated. */
				return sprintf( __( ', except %s', 'wp-affiliate-disclosure' ), implode( ', ', self::quote_all( $titles ) ) );
			}
		} elseif ( 'exclude_taxonomy' === $filter ) {
			$names = self::term_names( self::targets( $rule, 'advanced_filter_targets', 'exclude_taxonomies' ), $types );
			if ( ! empty( $names ) ) {
				/* translators: %s: term names, for example "Guides". */
				return sprintf( __( ', except posts in %s', 'wp-affiliate-disclosure' ), self::join( $names ) );
			}
		}
		return '';
	}

	/**
	 * Post types of the rule, `post` when none.
	 *
	 * @param array $rule Rule fields.
	 * @return string[]
	 */
	private static function post_types( array $rule ): array {
		$raw = array();
		if ( isset( $rule['post_types'] ) ) {
			$raw = (array) $rule['post_types'];
		} elseif ( isset( $rule['post_type'] ) ) {
			$raw = explode( ',', (string) $rule['post_type'] );
		}
		$types = array();
		foreach ( $raw as $type ) {
			$type = sanitize_key( (string) $type );
			if ( '' !== $type && ! in_array( $type, $types, true ) ) {
				$types[] = $type;
			}
		}
		return empty( $types ) ? array( 'post' ) : $types;
	}

	/**
	 * Lower-case plural phrase: "posts", "posts and pages".
	 *
	 * @param string[] $types Post types.
	 * @return string
	 */
	private static function types_phrase( array $types ): string {
		$words = array();
		foreach ( $types as $type ) {
			if ( 'post' === $type ) {
				$words[] = __( 'posts', 'wp-affiliate-disclosure' );
			} elseif ( 'page' === $type ) {
				$words[] = __( 'pages', 'wp-affiliate-disclosure' );
			} else {
				$object  = get_post_type_object( $type );
				$words[] = $object && isset( $object->labels->name ) && '' !== $object->labels->name
					? self::lower( (string) $object->labels->name )
					: $type;
			}
		}
		return self::join( $words );
	}

	/**
	 * A list field of the rule from the REST key or the meta key.
	 *
	 * @param array  $rule     Rule fields.
	 * @param string $rest_key REST key.
	 * @param string $meta_key Meta key.
	 * @return string[]
	 */
	private static function targets( array $rule, string $rest_key, string $meta_key ): array {
		if ( isset( $rule[ $rest_key ] ) ) {
			$raw = (array) $rule[ $rest_key ];
		} elseif ( isset( $rule[ $meta_key ] ) ) {
			$raw = explode( ',', (string) $rule[ $meta_key ] );
		} else {
			$raw = array();
		}
		$out = array();
		foreach ( $raw as $value ) {
			$value = trim( (string) $value );
			if ( '' !== $value ) {
				$out[] = $value;
			}
		}
		return $out;
	}

	/**
	 * Titles of the posts with these IDs; missing posts are skipped.
	 *
	 * A post the current user may not read (another user's draft, a private
	 * or trashed post) shows as "Post <ID>" without its title, unless the
	 * user can manage the plugin (security review S2: the editor sidebar's
	 * trail reaches Contributors and Authors).
	 *
	 * @param string[] $ids Post IDs.
	 * @return string[]
	 */
	private static function titles( array $ids ): array {
		$titles     = array();
		$can_manage = current_user_can( 'manage_options' );
		foreach ( $ids as $id ) {
			$post = get_post( (int) $id );
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}
			if ( ! $can_manage && ! current_user_can( 'read_post', $post->ID ) ) {
				/* translators: %d: post ID. */
				$titles[] = sprintf( __( 'Post %d', 'wp-affiliate-disclosure' ), $post->ID );
				continue;
			}
			$title = html_entity_decode( wp_strip_all_tags( $post->post_title ), ENT_QUOTES, 'UTF-8' );
			if ( '' === $title ) {
				/* translators: %d: post ID. */
				$title = sprintf( __( 'Untitled (%d)', 'wp-affiliate-disclosure' ), $post->ID );
			}
			$titles[] = $title;
		}
		return $titles;
	}

	/**
	 * Names of the terms with these slugs, in the taxonomies of the post types.
	 * A slug with no term shows as the slug.
	 *
	 * @param string[] $slugs Term slugs.
	 * @param string[] $types Post types.
	 * @return string[]
	 */
	private static function term_names( array $slugs, array $types ): array {
		if ( empty( $slugs ) ) {
			return array();
		}
		$taxonomies = array();
		foreach ( $types as $type ) {
			$taxonomies = array_merge( $taxonomies, get_object_taxonomies( $type ) );
		}
		$taxonomies = array_values( array_unique( $taxonomies ) );

		$found = array();
		if ( ! empty( $taxonomies ) ) {
			$terms = get_terms(
				array(
					'taxonomy'   => $taxonomies,
					'slug'       => $slugs,
					'hide_empty' => false,
				)
			);
			if ( is_array( $terms ) ) {
				foreach ( $terms as $term ) {
					if ( $term instanceof \WP_Term && ! isset( $found[ $term->slug ] ) ) {
						$found[ $term->slug ] = html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' );
					}
				}
			}
		}

		$names = array();
		foreach ( $slugs as $slug ) {
			$names[] = isset( $found[ $slug ] ) ? $found[ $slug ] : $slug;
		}
		return array_values( array_unique( $names ) );
	}

	/**
	 * Wrap each title in straight double quotes.
	 *
	 * @param string[] $titles Titles.
	 * @return string[]
	 */
	private static function quote_all( array $titles ): array {
		return array_map(
			static function ( $title ) {
				return '"' . $title . '"';
			},
			$titles
		);
	}

	/**
	 * Upper-case the first character.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function ucfirst( string $text ): string {
		if ( function_exists( 'mb_strtoupper' ) && '' !== $text ) {
			return mb_strtoupper( mb_substr( $text, 0, 1 ) ) . mb_substr( $text, 1 );
		}
		return ucfirst( $text );
	}

	/**
	 * Lower-case text.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function lower( string $text ): string {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $text ) : strtolower( $text );
	}
}
