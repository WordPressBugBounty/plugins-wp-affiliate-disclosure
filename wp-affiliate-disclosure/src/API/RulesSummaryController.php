<?php
/**
 * REST: rules summary (API-6) and the read-only preview (API-7).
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
use WPADC\Compat\Tier;
use WPADC\Disclosure\CountCache;
use WPADC\Disclosure\Matcher;
use WPADC\Disclosure\Markup;
use WPADC\Disclosure\MatchCounter;
use WPADC\Disclosure\PostOverrides;
use WPADC\Disclosure\Resolver;
use WPADC\Disclosure\RuleRepository;
use WPADC\Disclosure\RuleStore;
use WPADC\Disclosure\RuleSummary;
use WPADC\Disclosure\RuleValidator;
use WPADC\Disclosure\State;
use WPADC\Styling\ColorSanitizer;
use WPADC\Styling\CssGenerator;
use WPADC\Styling\StyleResolver;

/**
 * `GET /rules/summary` and `POST /rules/preview`.
 */
final class RulesSummaryController {

	/** Most posts the preview lists as the rule's posts (API-7 `post_ids`). */
	const POST_IDS = 50;

	/** Most posts in the preview select (API-7 `preview_posts`). */
	const PREVIEW_POSTS = 12;

	/**
	 * Class a new (unsaved) rule's disclosure carries in `preview_html`, in
	 * place of `wpadc-rule-<id>`, so `preview_css` has something to target.
	 */
	const NEW_RULE_CLASS = 'wpadc-rule-new';

	/** Style colour fields the preview takes from the draft (API-7). */
	const STYLE_COLORS = array( 'bg_color', 'text_color', 'border_color' );

	/** Style number fields the preview takes from the draft (API-7). */
	const STYLE_NUMBERS = array( 'border_width', 'border_radius', 'padding_y', 'padding_x', 'margin_y', 'margin_x' );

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
			'/rules/summary',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_summary' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/rules/preview',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'preview' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
			)
		);
	}

	/**
	 * Capability check.
	 *
	 * @return bool|WP_Error
	 */
	public function permissions_check() {
		if ( ! is_user_logged_in() ) {
			return new WP_Error( 'rest_forbidden', __( 'You must be logged in to manage disclosure rules.', 'wp-affiliate-disclosure' ), array( 'status' => 401 ) );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'rest_forbidden', __( 'You do not have permission to manage disclosure rules.', 'wp-affiliate-disclosure' ), array( 'status' => 403 ) );
		}
		return true;
	}

	/* ------------------------------------------------------------------ */
	/* GET /rules/summary                                                 */
	/* ------------------------------------------------------------------ */

	/**
	 * The summary of the rules (API-6). With no count cache at all it
	 * computes once, synchronously (ENG-20); a stale cache is returned as is.
	 *
	 * @return WP_REST_Response
	 */
	public function get_summary(): WP_REST_Response {
		$cache   = CountCache::get_or_compute();
		$stale   = CountCache::is_stale();
		$premium = Tier::is_premium();
		$order   = RulesController::order_map();

		$live = 0;
		foreach ( array_keys( $order ) as $id ) {
			if ( 'publish' === get_post_status( $id ) ) {
				++$live;
			}
		}

		// The two notice conditions (APP-33, APP-34); reading them also lets a dismissal whose condition has cleared go (APP-35).
		$conditions = NoticesController::conditions( array_keys( $order ) );
		NoticesController::prune_dismissals( $conditions );
		$empty       = $conditions['empty'];
		$premium_ids = $conditions['premium'];
		$total = count( $order );

		$overlaps = array();
		foreach ( (array) $cache['overlaps'] as $group ) {
			$group         = $this->in_current_order( $group, $order );
			$group['text'] = $this->overlap_text( $group, $order );
			$overlaps[]    = $group;
		}

		return new WP_REST_Response(
			array(
				'total'                   => $total,
				'live'                    => $live,
				'draft'                   => $total - $live,
				'quota'                   => array(
					'used'  => $total,
					'limit' => $premium ? null : Tier::FREE_RULE_LIMIT,
				),
				'counts'                  => array(
					'stale'       => $stale,
					'computed_at' => (int) $cache['computed_at'],
				),
				'overlaps'                => $overlaps,
				'empty_target_rule_ids'   => $empty,
				'premium_values_rule_ids' => $premium_ids,
			),
			200
		);
	}

	/**
	 * Put a cached group's rules in the current order and make the first of
	 * them the winner (APP-27, ENG-21). A reorder never changes which rules
	 * match, so this stays exact while the counts are stale. A rule missing
	 * from the order keeps its cached place after the ordered ones.
	 *
	 * @param array $group Overlap group.
	 * @param array $order Rule ID => ENG-4 position.
	 * @return array
	 */
	private function in_current_order( array $group, array $order ): array {
		$ids  = array_values( array_map( 'intval', (array) $group['rule_ids'] ) );
		$rank = array();
		foreach ( $ids as $index => $rule_id ) {
			$rank[ $rule_id ] = isset( $order[ $rule_id ] ) ? array( 0, (int) $order[ $rule_id ] ) : array( 1, $index );
		}
		usort(
			$ids,
			static function ( $a, $b ) use ( $rank ) {
				return $rank[ $a ] <=> $rank[ $b ];
			}
		);
		$group['rule_ids'] = $ids;
		if ( $ids ) {
			$group['winner_id'] = $ids[0];
		}
		return $group;
	}

	/**
	 * "On 18 posts, rules 1 and 2 both match Before the content. Rule 1 is
	 * used there." (APP-27; rules are named by their order number).
	 *
	 * @param array $group Overlap group.
	 * @param array $order Rule ID => ENG-4 position.
	 * @return string
	 */
	private function overlap_text( array $group, array $order ): string {
		$numbers = array();
		foreach ( (array) $group['rule_ids'] as $rule_id ) {
			$numbers[] = (string) ( $order[ (int) $rule_id ] ?? (int) $rule_id );
		}
		$posts     = (int) $group['posts'];
		$placement = RuleValidator::placement_label( (string) $group['placement'] );
		$first     = (string) ( $order[ (int) $group['winner_id'] ] ?? (int) $group['winner_id'] );

		/* translators: %s: formatted number of posts. */
		$on = sprintf( _n( 'On %s post', 'On %s posts', $posts, 'wp-affiliate-disclosure' ), number_format_i18n( $posts ) );

		if ( 2 === count( $numbers ) ) {
			/* translators: 1: "On 18 posts", 2: rule numbers, for example "1 and 2", 3: placement, for example "Before the content", 4: the winning rule number. */
			return sprintf( __( '%1$s, rules %2$s both match %3$s. Rule %4$s is used there.', 'wp-affiliate-disclosure' ), $on, RuleSummary::join( $numbers ), $placement, $first );
		}
		/* translators: 1: "On 18 posts", 2: rule numbers, for example "1, 2 and 3", 3: placement, for example "Before the content", 4: the winning rule number. */
		return sprintf( __( '%1$s, rules %2$s all match %3$s. Rule %4$s is used there.', 'wp-affiliate-disclosure' ), $on, RuleSummary::join( $numbers ), $placement, $first );
	}

	/* ------------------------------------------------------------------ */
	/* POST /rules/preview                                                */
	/* ------------------------------------------------------------------ */

	/**
	 * Preview a draft rule as if it were Live (API-7). Writes nothing.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function preview( $request ) {
		$body = $request->get_json_params();
		if ( ! is_array( $body ) ) {
			$body = $request->get_params();
		}
		if ( ! isset( $body['rule'] ) || ! is_array( $body['rule'] ) ) {
			return new WP_Error(
				'rest_invalid_param',
				__( 'Invalid parameter(s): rule', 'wp-affiliate-disclosure' ),
				array(
					'status' => 400,
					'params' => array( 'rule' => __( 'rule must be an object.', 'wp-affiliate-disclosure' ) ),
				)
			);
		}

		$draft = $this->draft_rule( $body['rule'] );
		$rules = Resolver::rules( array( 'rule' => $draft ) );
		$id    = (int) $draft['id'];

		$names = array();
		foreach ( RulesController::order_map() as $rule_id => $unused ) {
			$names[ (int) $rule_id ] = wp_specialchars_decode( (string) get_post_field( 'post_title', $rule_id, 'raw' ), ENT_QUOTES );
		}

		$types          = array_values( array_filter( explode( ',', (string) $draft['post_type'] ) ) );
		$positions      = array_values( array_intersect( PostOverrides::AUTO_POSITIONS, explode( ',', (string) $draft['statement_position'] ) ) );
		$can_be_blocked = ! empty( $positions ) && ! Matcher::is_blank( (string) $draft['disclosure_statement'] );

		$shows         = 0;
		$targets       = 0;
		$blocked       = 0;
		$per_placement = array();
		$lost          = array();
		$lost_ids      = array();
		$post_ids      = array();
		$with          = array();
		$without       = array();

		State::reset_cache();
		$context = array( 'rules' => $rules );
		$page    = 1;
		do {
			$ids = $this->batch( $page );
			if ( empty( $ids ) ) {
				break;
			}
			_prime_post_caches( $ids, true, true );

			foreach ( $ids as $post_id ) {
				$post = get_post( $post_id );
				if ( ! $post instanceof WP_Post ) {
					continue;
				}

				$targeted = Matcher::matches_post_type( $draft, $post )
					&& Matcher::matches_condition( $draft, $post )
					&& ! Matcher::is_excluded( $draft, $post );
				if ( $targeted ) {
					$targets = min( MatchCounter::CAP, $targets + 1 );
				}

				$resolved = Resolver::resolve( $post, $context );
				if ( $targeted && $can_be_blocked && Resolver::SKIP_BLOCK === $resolved['skip'] ) {
					$blocked = min( MatchCounter::CAP, $blocked + 1 );
				}

				foreach ( $resolved['placements'] as $placement => $info ) {
					if ( $id === (int) $info['winner'] ) {
						$per_placement[ $placement ] = min( MatchCounter::CAP, ( $per_placement[ $placement ] ?? 0 ) + 1 );
					} elseif ( in_array( $id, array_map( 'intval', $info['matching'] ), true ) ) {
						$winner_id = (int) $info['winner'];
						if ( ! isset( $lost[ $placement ] ) ) {
							$lost[ $placement ] = array(
								'placement' => $placement,
								'posts'     => 0,
								'winners'   => array(),
							);
						}
						$lost[ $placement ]['posts'] = min( MatchCounter::CAP, $lost[ $placement ]['posts'] + 1 );
						$name                        = $names[ $winner_id ] ?? '';
						if ( '' !== $name && ! in_array( $name, $lost[ $placement ]['winners'], true ) ) {
							$lost[ $placement ]['winners'][] = $name;
						}
						if ( ! isset( $lost_ids[ $placement ] ) ) {
							$lost_ids[ $placement ] = array();
						}
						if ( count( $lost_ids[ $placement ] ) < self::POST_IDS ) {
							$lost_ids[ $placement ][] = (int) $post_id;
						}
					}
				}

				$shown = in_array( $id, array_map( 'intval', $resolved['shown'] ), true );
				if ( $shown ) {
					$shows = min( MatchCounter::CAP, $shows + 1 );
					if ( count( $post_ids ) < self::POST_IDS ) {
						$post_ids[] = (int) $post_id;
					}
				}

				if ( in_array( $post->post_type, $types, true ) ) {
					$row = array(
						'id'    => (int) $post_id,
						'title' => $this->plain_title( $post ),
						'shows' => $shown,
					);
					if ( $shown && count( $with ) < self::PREVIEW_POSTS ) {
						$with[] = $row;
					} elseif ( ! $shown && count( $without ) < self::PREVIEW_POSTS ) {
						$without[] = $row;
					}
				}
			}

			if ( function_exists( 'wp_cache_flush_runtime' ) && ! wp_using_ext_object_cache() ) {
				wp_cache_flush_runtime();
			}
			++$page;
		} while ( count( $ids ) >= MatchCounter::BATCH );

		$preview_posts = array_slice( array_merge( $with, $without ), 0, self::PREVIEW_POSTS );

		// The post to render: the requested one when it is a published public post, else the first listed.
		$preview_post_id = 0;
		$requested       = isset( $body['preview_post_id'] ) ? (int) $body['preview_post_id'] : 0;
		if ( $requested > 0 && $this->is_previewable( $requested ) ) {
			$preview_post_id = $requested;
		} elseif ( ! empty( $preview_posts ) ) {
			$preview_post_id = (int) $preview_posts[0]['id'];
		}
		$preview_html = $preview_post_id > 0 ? $this->preview_html( $preview_post_id, $draft, $rules ) : '';
		$preview_css  = CssGenerator::rule_css( $this->draft_style( $body['rule'], $draft ), $id > 0 ? 'wpadc-rule-' . $id : self::NEW_RULE_CLASS );

		$display = MatchCounter::display( $shows );
		$types_r = array_values( $types );
		$lost = $this->sort_placements( $lost );

		// The posts "List them" names under "It also matches m more": those of the placement with the most (the first on a tie), so the list and m agree.
		$lost_post_ids = array();
		$most          = 0;
		foreach ( $lost as $row ) {
			if ( (int) $row['posts'] > $most ) {
				$most          = (int) $row['posts'];
				$lost_post_ids = $lost_ids[ $row['placement'] ] ?? array();
			}
		}

		return new WP_REST_Response(
			array(
				'shows'           => $shows,
				'targets'         => $targets,
				'per_placement'   => (object) $per_placement,
				'lost'            => $lost,
				'blocked'         => $blocked,
				'post_ids'        => $post_ids,
				'lost_post_ids'   => $lost_post_ids,
				'preview_posts'   => $preview_posts,
				'preview_post_id' => $preview_post_id,
				'preview_html'    => $preview_html,
				'preview_css'     => $preview_css,
				'number'          => $display['number'],
				'short'           => RulesController::short_label( array( 'post_types' => $types_r ), $display ),
			),
			200
		);
	}

	/**
	 * Lost rows in placement order.
	 *
	 * @param array $lost Rows keyed by placement.
	 * @return array[]
	 */
	private function sort_placements( array $lost ): array {
		$rows = array();
		foreach ( PostOverrides::AUTO_POSITIONS as $placement ) {
			if ( isset( $lost[ $placement ] ) ) {
				$rows[] = $lost[ $placement ];
			}
		}
		return $rows;
	}

	/**
	 * The draft in the stored rule shape (RuleRepository / Resolver): the
	 * saved rule when `id` names one, else the defaults, with the REST fields
	 * of the draft laid over it. Incomplete drafts are fine: nothing is
	 * validated, and a missing placement or post type matches nothing.
	 * `label` is the draft's label (AccessibleView uses it over the stored
	 * one); a new draft with no style mode gets RulesController::default_style_mode().
	 *
	 * @param array $input Draft rule, REST field names.
	 * @return array
	 */
	private function draft_rule( array $input ): array {
		$id     = isset( $input['id'] ) ? (int) $input['id'] : 0;
		$exists = $id > 0 && 'wpadc' === get_post_type( $id ) && 'trash' !== get_post_status( $id );

		$values = $exists ? RuleStore::values( $id ) : array_merge( RuleStore::defaults(), array( 'style_mode' => '' ) );
		if ( ! $exists ) {
			$id = 0;
		}

		if ( isset( $input['statement'] ) && is_string( $input['statement'] ) ) {
			$values['disclosure_statement'] = wp_kses_post( $input['statement'] );
		}
		if ( array_key_exists( 'placement', $input ) ) {
			$values['statement_position'] = $this->csv( $input['placement'], 'sanitize_key' );
		}
		if ( array_key_exists( 'post_types', $input ) ) {
			$values['post_type'] = $this->csv( $input['post_types'], 'sanitize_key' );
		} elseif ( ! $exists ) {
			$values['post_type'] = 'post';
		}
		if ( isset( $input['condition'] ) && is_string( $input['condition'] ) ) {
			$values['condition'] = sanitize_key( $input['condition'] );
		}
		if ( array_key_exists( 'condition_targets', $input ) ) {
			$csv = $this->csv( $input['condition_targets'], 'sanitize_text_field' );
			if ( 'ids' === $values['condition'] ) {
				$values['ids']        = $csv;
				$values['taxonomies'] = '';
			} elseif ( 'taxonomy' === $values['condition'] ) {
				$values['taxonomies'] = $csv;
				$values['ids']        = '';
			}
		}
		if ( isset( $input['advanced_filter'] ) && is_string( $input['advanced_filter'] ) ) {
			$filter                    = sanitize_key( $input['advanced_filter'] );
			$values['advanced_filter'] = 'none' === $filter ? '' : $filter;
		}
		if ( array_key_exists( 'advanced_filter_targets', $input ) ) {
			$csv = $this->csv( $input['advanced_filter_targets'], 'sanitize_text_field' );
			if ( 'exclude_ids' === $values['advanced_filter'] ) {
				$values['excludes_ids']        = $csv;
				$values['exclude_taxonomies']  = '';
			} elseif ( 'exclude_taxonomy' === $values['advanced_filter'] ) {
				$values['exclude_taxonomies'] = $csv;
				$values['excludes_ids']       = '';
			}
		}

		if ( isset( $input['style'] ) && is_array( $input['style'] ) ) {
			$style = $input['style'];
			$mode  = isset( $style['mode'] ) ? (string) $style['mode'] : '';
			if ( StyleResolver::MODE_SITE === $mode ) {
				$values['style_mode'] = StyleResolver::MODE_SITE;
			} elseif ( StyleResolver::MODE_OWN === $mode ) {
				$values['style_mode'] = StyleResolver::MODE_OWN;
				if ( array_key_exists( 'preset', $style ) ) {
					$values['style_preset']         = sanitize_key( (string) $style['preset'] );
					$values['customize_appearance'] = '' === $values['style_preset'] ? 0 : 'on';
				} else {
					$values['customize_appearance'] = 'on';
				}
			} elseif ( array_key_exists( 'preset', $style ) ) {
				$values['style_preset'] = sanitize_key( (string) $style['preset'] );
			}
		}

		// A new draft with no style mode follows the site style unless it sends own style values (API-3, as on create).
		if ( ! $exists && '' === (string) $values['style_mode'] ) {
			$values['style_mode'] = RulesController::default_style_mode( $input );
		}

		// Label (accessible markup): the draft's when it sends one (empty means the default), else the stored one.
		if ( isset( $input['label'] ) && is_string( $input['label'] ) ) {
			$label = trim( StyleResolver::sanitize_label( $input['label'] ) );
			$label = '' === $label ? StyleResolver::default_label() : $label;
		} else {
			$label = StyleResolver::label( $id );
		}

		// Order (ENG-4): a saved rule keeps its place; a new one goes last; a ranked draft keeps the priority it sends only when premium.
		if ( $exists && metadata_exists( 'post', $id, RuleRepository::PRIORITY_KEY ) ) {
			$priority = (int) get_post_meta( $id, RuleRepository::PRIORITY_KEY, true );
		} else {
			$priority = RuleRepository::next_priority();
		}

		$rule = array(
			'id'                      => $id,
			'disclosure_statement'    => (string) $values['disclosure_statement'],
			'statement_position'      => (string) $values['statement_position'],
			'priority'                => $priority,
			'post_type'               => (string) $values['post_type'],
			'condition'               => '' === (string) $values['condition'] ? 'none' : (string) $values['condition'],
			'ids'                     => (string) $values['ids'],
			'taxonomies'              => (string) $values['taxonomies'],
			'advanced_filter'         => (string) $values['advanced_filter'],
			'exclude_taxonomies'      => (string) $values['exclude_taxonomies'],
			'excludes_ids'            => (string) $values['excludes_ids'],
			'customize_appearance'    => $values['customize_appearance'],
			'style_preset'            => (string) $values['style_preset'],
			'content_parent_selector' => '' === (string) $values['content_parent_selector'] ? '.entry-content' : (string) $values['content_parent_selector'],
			'label'                   => $label,
		);
		if ( '' !== (string) $values['style_mode'] ) {
			$rule['style_mode'] = (string) $values['style_mode'];
		} else {
			$rule['style_mode'] = StyleResolver::MODE_OWN;
		}
		return $rule;
	}

	/**
	 * The draft's style for CssGenerator::rule_css(): the saved rule's style
	 * (none for a new rule), the draft's mode, preset and customization
	 * (draft_rule()), then the colours, border and spacing the draft sends.
	 * A malformed value is ignored, never an error: the preview works on
	 * incomplete drafts. An empty colour clears it.
	 *
	 * @param array $input Draft rule, REST field names.
	 * @param array $draft draft_rule() of it.
	 * @return array
	 */
	private function draft_style( array $input, array $draft ): array {
		$style = (int) $draft['id'] > 0 ? CssGenerator::rule_style( (int) $draft['id'] ) : array();

		$style['mode']                 = (string) $draft['style_mode'];
		$style['customize_appearance'] = (string) $draft['customize_appearance'];
		$style['preset']               = (string) $draft['style_preset'];

		$sent = isset( $input['style'] ) && is_array( $input['style'] ) ? $input['style'] : array();
		foreach ( self::STYLE_COLORS as $key ) {
			if ( ! isset( $sent[ $key ] ) || ! is_string( $sent[ $key ] ) ) {
				continue;
			}
			$color = ColorSanitizer::sanitize( $sent[ $key ] );
			if ( '' !== $color || '' === trim( $sent[ $key ] ) ) {
				$style[ $key ] = $color;
			}
		}
		if ( isset( $sent['border_style'] ) && in_array( $sent['border_style'], array( '', 'solid', 'dashed', 'dotted', 'none' ), true ) ) {
			$style['border_style'] = $sent['border_style'];
		}
		foreach ( self::STYLE_NUMBERS as $key ) {
			if ( isset( $sent[ $key ] ) && is_numeric( $sent[ $key ] ) ) {
				$style[ $key ] = absint( $sent[ $key ] );
			}
		}
		return $style;
	}

	/**
	 * A CSV from a list (or a string), each item through a sanitizer.
	 *
	 * @param mixed    $value     Array or string.
	 * @param callable $sanitizer Sanitizer.
	 * @return string
	 */
	private function csv( $value, $sanitizer ): string {
		$items = is_array( $value ) ? $value : explode( ',', is_string( $value ) ? $value : '' );
		$out   = array();
		foreach ( $items as $item ) {
			if ( ! is_scalar( $item ) ) {
				continue;
			}
			$item = trim( (string) call_user_func( $sanitizer, (string) $item ) );
			if ( '' !== $item ) {
				$out[] = $item;
			}
		}
		return implode( ',', $out );
	}

	/**
	 * One batch of published public posts, newest first (as the counting pass).
	 *
	 * @param int $page Page, from 1.
	 * @return int[]
	 */
	private function batch( int $page ): array {
		$types = MatchCounter::post_types();
		if ( empty( $types ) ) {
			return array();
		}
		$query = new \WP_Query(
			array(
				'post_type'              => $types,
				'post_status'            => 'publish',
				'posts_per_page'         => MatchCounter::BATCH,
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
	 * Whether the post is a published post of a public type.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private function is_previewable( int $post_id ): bool {
		$post = get_post( $post_id );
		return $post instanceof WP_Post
			&& 'publish' === $post->post_status
			&& in_array( $post->post_type, MatchCounter::post_types(), true );
	}

	/**
	 * Plain-text title of a post.
	 *
	 * @param WP_Post $post Post.
	 * @return string
	 */
	private function plain_title( WP_Post $post ): string {
		$title = html_entity_decode( wp_strip_all_tags( $post->post_title ), ENT_QUOTES, 'UTF-8' );
		if ( '' === $title ) {
			/* translators: %d: post ID. */
			$title = sprintf( __( 'Untitled (%d)', 'wp-affiliate-disclosure' ), $post->ID );
		}
		return $title;
	}

	/**
	 * The preview post with the draft's disclosure inserted where the draft
	 * wins, through the front-end view and paragraph logic. It does not run
	 * `the_content` (other plugins' filters, the main-loop guard).
	 *
	 * Shortcodes, in the_content's order (blocks, wpautop, then shortcodes):
	 * the plugin's own `[affiliate_disclosure]` and `[wpadc]` render with the
	 * draft as if Live (preview_shortcodes()); every other shortcode is
	 * removed, never run.
	 *
	 * @param int   $post_id Post ID.
	 * @param array $draft   Draft rule (stored shape).
	 * @param array $rules   Resolver::rules() with the draft in place.
	 * @return string
	 */
	private function preview_html( int $post_id, array $draft, array $rules ): string {
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post ) {
			return '';
		}

		State::reset_cache();
		$resolved = Resolver::resolve( $post, array( 'rules' => $rules ) );
		$content  = $this->preview_shortcodes( shortcode_unautop( wpautop( do_blocks( (string) $post->post_content ) ) ), $post, $draft, $rules );

		$parts = array();
		if ( '' === $resolved['skip'] ) {
			foreach ( $resolved['placements'] as $placement => $info ) {
				if ( (int) $draft['id'] !== (int) $info['winner'] ) {
					continue;
				}
				$rule = Resolver::for_placement( $draft, $placement, $post );
				if ( null === $rule ) {
					continue;
				}
				$rule['selected']    = $placement;
				$rule['wrapper_id']  = '';
				$rule['style_class'] = isset( $rule['style_class'] ) ? (string) $rule['style_class'] : '';
				if ( '' === $rule['style_class'] ) {
					$style                = StyleResolver::for_rule( $rule, (int) $post->ID );
					$rule['style_class']  = $style['legacy_class'];
					$rule['style_source'] = $style['source'];
				}
				$html = Markup::render_statement( $rule, Markup::source_for_post( (int) $post->ID, (string) $placement ) );
				if ( 0 === (int) $draft['id'] ) {
					// A new rule has no `wpadc-rule-<id>`: mark it for `preview_css`.
					$html = (string) preg_replace( '/class="([^"]*)"/', 'class="$1 ' . self::NEW_RULE_CLASS . '"', $html, 1 );
				}
				$parts[ $placement ] = $html;
			}
		}

		if ( isset( $parts['before-content'] ) ) {
			$content = $parts['before-content'] . $content;
		}
		if ( isset( $parts['after-content'] ) ) {
			$content .= $parts['after-content'];
		}
		$paragraphs = array(
			'after_p3' => 3,
			'after_p2' => 2,
			'after_p1' => 1,
		);
		foreach ( $paragraphs as $placement => $n ) {
			if ( isset( $parts[ $placement ] ) ) {
				$content = \WPADC_Builder::insert_html_after_paragraph( $content, $parts[ $placement ], $n );
			}
		}

		return wp_kses_post( $content );
	}

	/**
	 * The plugin's own shortcodes rendered with the draft, every other one
	 * removed (preview_html()). Only `wpadc` and `affiliate_disclosure` run,
	 * and only while their callback is the plugin's
	 * (WPADC_Builder::render_shortcode()): `$shortcode_tags` is limited to
	 * them for the call and restored after it. Third-party shortcodes are
	 * stripped first, so a disclosure's own text is never searched for them.
	 *
	 * Which rule a shortcode shows is render_shortcode()'s choice, with the
	 * draft in the Live rules (preview_shortcode()).
	 *
	 * @param string  $content Content after blocks and wpautop.
	 * @param WP_Post $post    Preview post.
	 * @param array   $draft   Draft rule (stored shape).
	 * @param array   $rules   Resolver::rules() with the draft in place.
	 * @return string
	 */
	private function preview_shortcodes( string $content, WP_Post $post, array $draft, array $rules ): string {
		global $shortcode_tags;
		if ( false === strpos( $content, '[' ) || ! is_array( $shortcode_tags ) ) {
			return $content;
		}

		$all     = $shortcode_tags;
		$own     = array();
		$foreign = array();
		foreach ( $all as $tag => $callback ) {
			if ( in_array( $tag, array( 'wpadc', 'affiliate_disclosure' ), true )
				&& is_array( $callback ) && isset( $callback[0] ) && $callback[0] instanceof \WPADC_Builder ) {
				$own[ $tag ] = $callback;
			} else {
				$foreign[ $tag ] = $callback;
			}
		}

		try {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- limited for this call, restored below.
			$shortcode_tags = $foreign;
			$content        = strip_shortcodes( $content );

			$wrapped = array();
			foreach ( $own as $tag => $callback ) {
				$wrapped[ $tag ] = function ( $atts, $inner = '', $shortcode_tag = '' ) use ( $callback, $post, $draft, $rules ) {
					return $this->preview_shortcode( $callback, is_array( $atts ) ? $atts : array(), (string) $inner, (string) $shortcode_tag, $post, $draft, $rules );
				};
			}
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- limited for this call, restored below.
			$shortcode_tags = $wrapped;
			if ( ! empty( $wrapped ) ) {
				$content = do_shortcode( $content );
			}
		} finally {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restored.
			$shortcode_tags = $all;
		}
		return $content;
	}

	/**
	 * One of the plugin's shortcodes in the preview, through
	 * render_shortcode() as on the front end, with the draft as if Live:
	 *
	 * - `rule="<draft id>"`: the draft (even when it is a Draft), with the
	 *   explicit-rule behaviour (no per-post override).
	 * - no `rule`: the rule render_shortcode() picks from the Live rules
	 *   with the draft in place (`$rules`, ENG-4 order): the first with text,
	 *   with the post's overrides.
	 * - `rule="<another id>"`: that rule as on the front end (nothing for a
	 *   rule that is not Live).
	 *
	 * The draft's rule list replaces the model's for the call only (the
	 * `disclosure_statement/model/get_disclosure_rules` filter); the global
	 * post is the preview post (or none, for the explicit draft) and is
	 * restored. A new draft's disclosure gets NEW_RULE_CLASS, as in
	 * preview_html().
	 *
	 * @param callable $callback      WPADC_Builder::render_shortcode().
	 * @param array    $atts          Shortcode attributes.
	 * @param string   $inner         Enclosed content.
	 * @param string   $shortcode_tag Tag.
	 * @param WP_Post  $post          Preview post.
	 * @param array    $draft         Draft rule (stored shape).
	 * @param array    $rules         Resolver::rules() with the draft in place.
	 * @return string
	 */
	private function preview_shortcode( $callback, array $atts, string $inner, string $shortcode_tag, WP_Post $post, array $draft, array $rules ): string {
		$draft_id = (int) $draft['id'];
		$rule_id  = isset( $atts['rule'] ) ? absint( $atts['rule'] ) : 0;
		$list     = null;
		$as_post  = $post;
		$is_draft = false;

		if ( $rule_id > 0 && $rule_id === $draft_id ) {
			// render_shortcode() would refuse a Draft (ENG-2): ask for the default rule, which is the draft alone, with no post (so no override).
			unset( $atts['rule'] );
			$list     = array( $draft );
			$as_post  = null;
			$is_draft = true;
		} elseif ( 0 === $rule_id ) {
			$list = $rules;
			foreach ( $rules as $rule ) {
				if ( ! Matcher::is_blank( (string) $rule['disclosure_statement'] ) ) {
					$is_draft = $draft_id === (int) $rule['id'];
					break;
				}
			}
		}

		$hook   = wpadc()->plugin_hook() . 'disclosure_statement/model/get_disclosure_rules';
		$filter = static function () use ( $list ) {
			return $list;
		};
		if ( null !== $list ) {
			add_filter( $hook, $filter, PHP_INT_MAX );
		}
		$previous = $GLOBALS['post'] ?? null;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- render_shortcode() reads the post through get_the_ID(); restored below.
		$GLOBALS['post'] = $as_post;
		try {
			$html = (string) call_user_func( $callback, $atts, $inner, $shortcode_tag );
		} finally {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restored.
			$GLOBALS['post'] = $previous;
			if ( null !== $list ) {
				remove_filter( $hook, $filter, PHP_INT_MAX );
			}
		}

		if ( $is_draft && 0 === $draft_id && '' !== $html ) {
			$html = (string) preg_replace( '/class="([^"]*)"/', 'class="$1 ' . self::NEW_RULE_CLASS . '"', $html, 1 );
		}
		return $html;
	}
}
