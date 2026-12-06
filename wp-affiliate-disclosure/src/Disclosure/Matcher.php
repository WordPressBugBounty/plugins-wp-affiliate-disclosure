<?php
declare(strict_types=1);
namespace WPADC\Disclosure;

defined( 'ABSPATH' ) || exit;

/**
 * Whether one rule matches one post (ENG-7 (b)–(e), exclude fix RP-4).
 *
 * Shared by the front-end render loop (WPADC_Disclosure_Statement::render())
 * and RuleResolver (resolve, editor sidebar, bound blocks), so both answer
 * the same way. The placement check (ENG-7 (a)) stays with the caller.
 *
 * Order: (b) non-blank text, (c) post type, (d) condition (`none`, `ids`,
 * `taxonomy`), (e) the rule's own exception (`exclude_ids` /
 * `exclude_taxonomy`). The exception is evaluated only after the condition
 * passed and removes only this rule; it never clears what an earlier rule
 * produced. No tier gate: exceptions apply on every tier (ENG-8, RP-9).
 *
 * The returned codes are the ED-40 trail codes.
 */
final class Matcher {

	const MATCH     = 'match';
	const NO_TEXT   = 'no-text';
	const POST_TYPE = 'post-type';
	const CONDITION = 'condition';
	const EXCLUDE   = 'exclude';

	/**
	 * Evaluate a rule array (RuleRepository shape) against a post.
	 *
	 * @param array    $rule Rule array.
	 * @param \WP_Post $post Post.
	 * @return string One of the class constants.
	 */
	public static function evaluate( array $rule, \WP_Post $post ): string {
		if ( self::is_blank( (string) ( $rule['disclosure_statement'] ?? '' ) ) ) {
			return self::NO_TEXT;
		}
		if ( ! self::matches_post_type( $rule, $post ) ) {
			return self::POST_TYPE;
		}
		if ( ! self::matches_condition( $rule, $post ) ) {
			return self::CONDITION;
		}
		if ( self::is_excluded( $rule, $post ) ) {
			return self::EXCLUDE;
		}
		return self::MATCH;
	}

	/**
	 * Whether disclosure text is empty once tags, entities, whitespace,
	 * non-breaking spaces and zero-width characters are removed (ENG-5).
	 *
	 * @param string $text Text or HTML.
	 * @return bool
	 */
	public static function is_blank( string $text ): bool {
		$plain = html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$plain = preg_replace( '/[\s\x{00A0}\x{200B}\x{200C}\x{200D}\x{2060}\x{FEFF}]+/u', '', $plain );
		if ( null === $plain ) {
			// Invalid UTF-8: fall back to a plain trim.
			$plain = trim( wp_strip_all_tags( $text ) );
		}
		return '' === $plain;
	}

	/**
	 * (c) The post's type is in the rule's list. An empty list matches nothing (v1.4).
	 *
	 * @param array    $rule Rule array.
	 * @param \WP_Post $post Post.
	 * @return bool
	 */
	public static function matches_post_type( array $rule, \WP_Post $post ): bool {
		$post_types = ! empty( $rule['post_type'] ) ? explode( ',', (string) $rule['post_type'] ) : array();
		foreach ( $post_types as $post_type ) {
			if ( '' !== $post_type && $post_type === $post->post_type ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * (d) The rule's condition: `ids` (post ID listed), `taxonomy` (a term
	 * slug listed), anything else = all posts. Comparisons as in v1.4.
	 *
	 * @param array    $rule Rule array.
	 * @param \WP_Post $post Post.
	 * @return bool
	 */
	public static function matches_condition( array $rule, \WP_Post $post ): bool {
		$condition = (string) ( $rule['condition'] ?? '' );
		if ( 'ids' === $condition ) {
			if ( empty( $rule['ids'] ) ) {
				return false;
			}
			// phpcs:ignore WordPress.PHP.StrictInArray.MissingTrueStrict -- loose on purpose, as in v1.4.
			return in_array( $post->ID, explode( ',', (string) $rule['ids'] ) );
		}
		if ( 'taxonomy' === $condition ) {
			return self::post_has_term_slug( $post, explode( ',', (string) ( $rule['taxonomies'] ?? '' ) ) );
		}
		return true;
	}

	/**
	 * (e) The rule's own exception (`exclude_ids`, `exclude_taxonomy`), on every tier.
	 *
	 * @param array    $rule Rule array.
	 * @param \WP_Post $post Post.
	 * @return bool
	 */
	public static function is_excluded( array $rule, \WP_Post $post ): bool {
		$filter = (string) ( $rule['advanced_filter'] ?? '' );
		if ( 'exclude_ids' === $filter ) {
			if ( empty( $rule['excludes_ids'] ) ) {
				return false;
			}
			// phpcs:ignore WordPress.PHP.StrictInArray.MissingTrueStrict -- loose on purpose, as in v1.4.
			return in_array( $post->ID, explode( ',', (string) $rule['excludes_ids'] ) );
		}
		if ( 'exclude_taxonomy' === $filter ) {
			return self::post_has_term_slug( $post, explode( ',', (string) ( $rule['exclude_taxonomies'] ?? '' ) ) );
		}
		return false;
	}

	/**
	 * Whether the post has a term (any taxonomy of its type) whose slug is listed.
	 *
	 * @param \WP_Post $post  Post.
	 * @param string[] $slugs Term slugs.
	 * @return bool
	 */
	private static function post_has_term_slug( \WP_Post $post, array $slugs ): bool {
		foreach ( get_object_taxonomies( $post->post_type ) as $taxonomy ) {
			$terms = wp_get_post_terms( $post->ID, $taxonomy );
			if ( ! is_array( $terms ) ) {
				continue;
			}
			foreach ( $terms as $term ) {
				// phpcs:ignore WordPress.PHP.StrictInArray.MissingTrueStrict -- loose on purpose, as in v1.4.
				if ( $term->slug && in_array( $term->slug, $slugs ) ) {
					return true;
				}
			}
		}
		return false;
	}
}
