<?php
/**
 * Resolution of the automatic disclosures for one post (ENG-7, ENG-16, ENG-21, ENG-22).
 *
 * @package WP_Affiliate_Disclosure
 */

declare(strict_types=1);

namespace WPADC\Disclosure;

defined( 'ABSPATH' ) || exit;

use WPADC\Blocks\NoticeRenderer;
use WPADC\Compat\Tier;
use WPADC\Compat\VersionGate;
use WPADC\Editor\PostMeta;
use WPADC\Styling\Presets;
use WPADC\Styling\StyleResolver;

/**
 * Answers, for one post and without rendering anything, which Live rule wins
 * each automatic placement, whether a skip applies and which disclosures the
 * post shows. It is the counting twin of the render loop in
 * WPADC_Disclosure_Statement::render(): rules come from RuleRepository (ENG-4
 * order, Live only), the per-post overrides go through the same internal
 * `wpadc_disclosure_statement/auto_rule` filter, matching is Matcher::evaluate()
 * and the look is StyleResolver. It never runs `the_content` or renders blocks.
 *
 * Skip reasons come from PostOverrides::skip_reason(), the order the content
 * filter applies them: `disabled` (per-post toggle), `block` (a disclosure
 * block that renders, "block wins") and `filter` (the
 * `wpadc_skip_auto_insertion` filter). Block detection is State's one walk.
 * Below the floor (VersionGate) none of the v1.5 skips and overrides exist,
 * so none applies.
 *
 * explain() builds the ED-39 answer (what shows, why, the ED-40 trail) on
 * top of resolve(); the editor sidebar, the Posts column and the Help
 * checker all read it (one resolution path, HLP-9).
 *
 * `$context` keys (all optional):
 *  - `rules`: a rule list in RuleRepository::live_rules() shape and order,
 *    used instead of loading it (the counting pass loads it once).
 *  - `rule`:  one unsaved draft rule array. It replaces the Live rule with the
 *    same `id` in place, or, when no Live rule has that ID (a Draft, or a new
 *    rule with ID 0), is added in ENG-4 position; either way it is treated as
 *    Live. Used by the preview.
 *  - `content`: post content to detect blocks in instead of the stored
 *    content (unsaved editor content, explain()).
 */
final class Resolver {

	/** Skip reason: the per-post "Disable" toggle. */
	const SKIP_DISABLED = PostOverrides::SKIP_DISABLED;

	/** Skip reason: a disclosure block replaces the automatic disclosure. */
	const SKIP_BLOCK = PostOverrides::SKIP_BLOCK;

	/** Skip reason: the `wpadc_skip_auto_insertion` filter. */
	const SKIP_FILTER = PostOverrides::SKIP_FILTER;

	/** The ED-40 trail codes, the only codes explain() puts in a trail. */
	const TRAIL_CODES = array(
		'post-disabled',
		'filter',
		'block-present',
		'block-ignored',
		'draft',
		'no-text',
		'post-type',
		'condition',
		'exclude',
		'match',
		'placement-override',
		'shortcode-only',
		'widget',
		'won',
		'lower-priority',
		'not-loaded',
		'below-floor',
	);

	/**
	 * Resolve one post.
	 *
	 * @param \WP_Post $post    Post.
	 * @param array    $context See the class docblock.
	 * @return array {
	 *     @type int      $post_id    Post ID.
	 *     @type string   $skip       '' or a SKIP_* reason (the automatic disclosures are then not resolved).
	 *     @type bool     $block      A disclosure block shows on the post.
	 *     @type bool     $block_site A shown block takes its look from the site style.
	 *     @type array    $placements Automatic placement => array( `winner` => rule ID, `matching` => rule IDs in order, `source` => style source of the winner: `post`, `rule` or `site`, `preset` => the winner's stored preset slug or '' ).
	 *     @type int[]    $shown      Rule IDs that win at least one placement, in placement order.
	 *     @type bool     $site_look  An automatic winner takes its look from the site style.
	 * }
	 */
	public static function resolve( \WP_Post $post, array $context = array() ): array {
		$post_id = (int) $post->ID;
		$out     = array(
			'post_id'    => $post_id,
			'skip'       => '',
			'block'      => false,
			'block_site' => false,
			'placements' => array(),
			'shown'      => array(),
			'site_look'  => false,
		);

		$v15     = VersionGate::is_supported();
		$content = isset( $context['content'] ) && is_string( $context['content'] ) ? $context['content'] : null;

		if ( $v15 ) {
			$out['block'] = null === $content
				? State::post_has_disclosure_block( $post_id )
				: State::content_has_disclosure_block( $content, $post_id );
			if ( $out['block'] ) {
				$out['block_site'] = State::content_takes_site_look( null === $content ? (string) $post->post_content : $content );
			}
			$out['skip'] = PostOverrides::skip_reason( $post_id, $out['block'] );
		}

		if ( '' !== $out['skip'] ) {
			return $out;
		}

		$rules = self::rules( $context );
		$shown = array();
		foreach ( PostOverrides::AUTO_POSITIONS as $placement ) {
			$matching = array();
			$winner   = null;
			foreach ( $rules as $rule ) {
				$candidate = self::for_placement( $rule, $placement, $post );
				if ( null === $candidate ) {
					continue;
				}
				$matching[] = (int) $rule['id'];
				if ( null === $winner ) {
					$winner = $candidate;
				}
			}
			if ( null === $winner ) {
				continue;
			}

			$style = StyleResolver::for_rule( $winner, $post_id );

			$out['placements'][ $placement ] = array(
				'winner'   => (int) $winner['id'],
				'matching' => $matching,
				'source'   => $style['source'],
				'preset'   => $style['slug'],
			);
			if ( ! in_array( (int) $winner['id'], $shown, true ) ) {
				$shown[] = (int) $winner['id'];
			}
			if ( 'site' === $style['source'] ) {
				$out['site_look'] = true;
			}
		}
		$out['shown'] = $shown;

		return $out;
	}

	/**
	 * The Live rules for resolution (ENG-4 order), with `$context` applied.
	 *
	 * @param array $context See the class docblock.
	 * @return array[]
	 */
	public static function rules( array $context = array() ): array {
		$rules = isset( $context['rules'] ) && is_array( $context['rules'] )
			? array_values( $context['rules'] )
			: self::memo_live_rules();

		if ( ! isset( $context['rule'] ) || ! is_array( $context['rule'] ) ) {
			return $rules;
		}

		$draft       = array_merge( self::rule_defaults(), $context['rule'] );
		$draft['id'] = (int) $draft['id'];

		if ( $draft['id'] > 0 ) {
			foreach ( $rules as $index => $rule ) {
				if ( (int) $rule['id'] === $draft['id'] ) {
					$rules[ $index ] = $draft;
					return $rules;
				}
			}
		}

		// Not Live yet: place it by ENG-4 (priority, then ID; a new rule has no ID and sorts last).
		$sortable       = $draft;
		$sortable['id'] = $draft['id'] > 0 ? $draft['id'] : PHP_INT_MAX;
		foreach ( $rules as $index => $rule ) {
			if ( RuleRepository::compare( $sortable, $rule ) < 0 ) {
				array_splice( $rules, $index, 0, array( $draft ) );
				return $rules;
			}
		}
		$rules[] = $draft;
		return $rules;
	}

	/**
	 * Whether a rule wins or at least matches a post at one automatic
	 * placement: the rule after the per-post overrides, or null.
	 *
	 * Same sequence as the render loop: the internal `auto_rule` filter (the
	 * per-post text, preset and placement overrides), then (a) the rule has
	 * the placement, then Matcher::evaluate() for (b)-(e).
	 *
	 * @param array    $rule      Rule array.
	 * @param string   $placement Automatic placement.
	 * @param \WP_Post $post      Post.
	 * @return array|null
	 */
	public static function for_placement( array $rule, string $placement, \WP_Post $post ): ?array {
		/** This filter is documented in includes/disclosure_statement/controller.php. */
		$rule = apply_filters( wpadc()->plugin_hook() . 'disclosure_statement/auto_rule', $rule, $placement, (int) $post->ID );
		if ( ! is_array( $rule ) ) {
			return null;
		}
		$positions = ! empty( $rule['statement_position'] ) ? explode( ',', (string) $rule['statement_position'] ) : array();
		// phpcs:ignore WordPress.PHP.StrictInArray.MissingTrueStrict -- loose on purpose, as in the render loop.
		if ( ! in_array( $placement, $positions ) ) {
			return null;
		}
		return Matcher::MATCH === Matcher::evaluate( $rule, $post ) ? $rule : null;
	}

	/**
	 * What shows on a post and why (ED-39), with the ED-40 trail.
	 *
	 * Built on resolve(): the winners, the skip and block detection are
	 * resolve()'s; explain() adds the per-rule trail, the lines, the facts
	 * and the override form's state. It never runs `the_content`.
	 *
	 * `$unsaved` (all optional) replaces stored values for this call only;
	 * nothing is written (no meta, no terms, no cache bump, no option):
	 *  - `content`: post content (block markup) to detect blocks in.
	 *  - `meta` (or the keys at the top level): any of the four override
	 *    meta keys (PostOverrides::META_KEYS).
	 *  - `terms`: taxonomy name (or its REST base) => term IDs; each given
	 *    taxonomy replaces the post's stored terms in it.
	 *
	 * @param \WP_Post $post    Post.
	 * @param array    $unsaved See above.
	 * @return array The ED-39 `resolution` object.
	 */
	public static function explain( \WP_Post $post, array $unsaved = array() ): array {
		$meta = isset( $unsaved['meta'] ) && is_array( $unsaved['meta'] ) ? $unsaved['meta'] : array();
		foreach ( PostOverrides::META_KEYS as $key ) {
			if ( array_key_exists( $key, $unsaved ) ) {
				$meta[ $key ] = $unsaved[ $key ];
			}
		}
		$content = isset( $unsaved['content'] ) && is_string( $unsaved['content'] ) ? $unsaved['content'] : null;
		$terms   = isset( $unsaved['terms'] ) && is_array( $unsaved['terms'] ) ? self::clean_terms( $post, $unsaved['terms'] ) : array();

		return PostOverrides::with_unsaved(
			(int) $post->ID,
			$meta,
			static function () use ( $post, $content, $terms ) {
				return self::with_terms(
					(int) $post->ID,
					$terms,
					static function () use ( $post, $content ) {
						return self::build_explanation( $post, $content );
					}
				);
			}
		);
	}

	/**
	 * The ED-39 object for a post, with any unsaved values already in place.
	 *
	 * @param \WP_Post    $post    Post.
	 * @param string|null $content Unsaved content, or null for the stored content.
	 * @return array
	 */
	private static function build_explanation( \WP_Post $post, ?string $content ): array {
		$post_id  = (int) $post->ID;
		$v15      = VersionGate::is_supported();
		$live     = self::rules();
		$context  = array( 'rules' => $live );
		if ( null !== $content ) {
			$context['content'] = $content;
		}
		$resolved = self::resolve( $post, $context );
		$scan     = null === $content ? (string) $post->post_content : $content;
		// As detection: a post that still needs its password shows the form, not its blocks.
		$blocks = post_password_required( $post ) ? array() : self::block_entries( $scan, $v15, $post_id );
		$trail  = array();

		foreach ( $blocks as $block ) {
			if ( ! $block['counts'] ) {
				/* translators: 1: where the block is, for example "after paragraph 1"; 2: why it does not count. */
				$trail[] = self::entry( null, null, null, 'info', 'block-ignored', sprintf( __( 'Block %1$s: %2$s', 'wp-affiliate-disclosure' ), $block['position_label'], $block['reason'] ) );
			}
		}
		if ( ! $v15 ) {
			$trail[] = self::entry( null, null, null, 'info', 'below-floor', __( 'WordPress is below 6.6: the 1.4 disclosure path runs on its own. Disclosure blocks, turning it off for a post and per-post overrides are not applied.', 'wp-affiliate-disclosure' ) );
		}

		// Post-level skip, in PostOverrides::skip_reason() order.
		$skip = null;
		if ( self::SKIP_DISABLED === $resolved['skip'] ) {
			$skip = array(
				'code' => 'post-disabled',
				'text' => __( 'Turned off for this post: automatic disclosures skipped. A disclosure block in the post still shows.', 'wp-affiliate-disclosure' ),
			);
		} elseif ( self::SKIP_BLOCK === $resolved['skip'] ) {
			$skip = array(
				'code' => 'block-present',
				'text' => __( 'Block in post: automatic disclosures skipped', 'wp-affiliate-disclosure' ), // WE-6, verbatim.
			);
		} elseif ( self::SKIP_FILTER === $resolved['skip'] ) {
			$skip = array(
				'code' => 'filter',
				'text' => __( 'Skipped by a site filter: a theme or plugin turns off automatic disclosures for this post (wpadc_skip_auto_insertion). A disclosure block in the post still shows.', 'wp-affiliate-disclosure' ),
			);
		}
		if ( null !== $skip ) {
			$trail[] = self::entry( null, null, null, 'skipped', $skip['code'], $skip['text'] );
		}
		if ( self::SKIP_DISABLED === $resolved['skip'] && $resolved['block'] ) {
			$trail[] = self::entry( null, null, null, 'info', 'block-present', __( 'The post also has a disclosure block, which shows (turning it off does not remove the block).', 'wp-affiliate-disclosure' ) );
		}

		$overrides = $v15 ? PostOverrides::get( $post_id ) : array(
			'text'      => '',
			'placement' => '',
			'preset'    => '',
		);
		$disabled  = $v15 && PostOverrides::is_disabled( $post_id );
		$type_one  = self::type_label( $post );

		$placements = array();
		foreach ( PostOverrides::AUTO_POSITIONS as $placement ) {
			$placements[ $placement ] = array(
				'winner'      => null,
				'text_source' => null,
				'style'       => null,
				'candidates'  => array(),
			);
		}

		$can_manage = current_user_can( 'manage_options' );
		$ordered    = self::ordered_rules( $live );
		if ( ! $can_manage ) {
			// Rule names are private to admins and only Live rules are public
			// (through the block's rule picker): a user who can edit a post but
			// not manage the plugin does not see Draft, pending or private rules
			// in the trail (security review S2). The order is then among Live rules.
			$ordered = array_values(
				array_filter(
					$ordered,
					static function ( array $item ): bool {
						return null !== $item['rule'];
					}
				)
			);
		}
		$orders        = array();
		$names         = array();
		$matched_rules = array();
		$hook          = wpadc()->plugin_hook() . 'disclosure_statement/auto_rule';
		foreach ( $ordered as $index => $item ) {
			$orders[ $item['id'] ] = $index + 1;
			$names[ $item['id'] ]  = $item['name'];
		}

		foreach ( $ordered as $item ) {
			$id    = $item['id'];
			$name  = $item['name'];
			$order = $orders[ $id ];

			if ( null === $item['rule'] ) {
				$trail[] = self::entry( $id, $name, null, 'skipped', 'draft', __( 'Draft: not turned on, so it never shows.', 'wp-affiliate-disclosure' ), $order );
				continue;
			}

			$rule = $item['rule'];
			/** This filter is documented in includes/disclosure_statement/controller.php. */
			$effective = apply_filters( $hook, $rule, PostOverrides::AUTO_POSITIONS[0], $post_id );
			if ( ! is_array( $effective ) ) {
				$effective = $rule;
			}

			$code = Matcher::evaluate( $effective, $post );
			if ( Matcher::MATCH !== $code ) {
				$trail[] = self::entry( $id, $name, null, 'skipped', $code, self::miss_text( $code, $effective, $type_one ), $order );
				continue;
			}
			/* translators: 1: post type, for example "post"; 2: what the rule targets, for example "Posts in Reviews". */
			$trail[] = self::entry( $id, $name, null, 'matched', 'match', sprintf( __( 'Matches this %1$s (%2$s).', 'wp-affiliate-disclosure' ), $type_one, RuleSummary::sentence( $effective ) ), $order );

			$stored          = Rule::parse_positions( (string) ( $rule['statement_position'] ?? '' ) );
			$matched_rules[] = array(
				'rule_id'          => $id,
				'name'             => $name,
				'placements'       => $stored,
				'placement_labels' => array_map( array( RuleValidator::class, 'placement_label' ), $stored ),
				'edit_url'         => $can_manage ? admin_url( 'admin.php?page=wpadc-builder&view=edit&id=' . $id ) : null,
			);

			$positions = Rule::parse_positions( (string) ( $effective['statement_position'] ?? '' ) );
			if ( '' !== $overrides['placement'] ) {
				/* translators: %s: placement, for example "After paragraph 2". */
				$trail[] = self::entry( $id, $name, null, 'info', 'placement-override', sprintf( __( 'Placement overridden for this post: %s (replaces the rule\'s placements).', 'wp-affiliate-disclosure' ), RuleValidator::placement_label( $overrides['placement'] ) ), $order );
			}
			if ( in_array( 'shortcode', $positions, true ) ) {
				$trail[] = self::entry( $id, $name, 'shortcode', 'info', 'shortcode-only', __( 'Shortcode only: shows only where [affiliate_disclosure] is typed.', 'wp-affiliate-disclosure' ), $order );
			}
			if ( in_array( 'widget', $positions, true ) ) {
				$trail[] = self::entry( $id, $name, 'widget', 'info', 'widget', __( 'Widget: shows in the sidebar widget, not in the post.', 'wp-affiliate-disclosure' ), $order );
			}

			foreach ( PostOverrides::AUTO_POSITIONS as $placement ) {
				if ( null === self::for_placement( $rule, $placement, $post ) ) {
					continue;
				}
				$placements[ $placement ]['candidates'][] = $id;
				$label                                    = RuleValidator::placement_label( $placement );

				if ( null !== $skip ) {
					if ( 'block-present' === $skip['code'] ) {
						/* translators: %s: placement, for example "Before the content". */
						$text = sprintf( __( 'Skipped at %s: the post has a disclosure block.', 'wp-affiliate-disclosure' ), $label );
					} elseif ( 'filter' === $skip['code'] ) {
						/* translators: %s: placement, for example "Before the content". */
						$text = sprintf( __( 'Skipped at %s: a site filter turns off automatic disclosures for this post.', 'wp-affiliate-disclosure' ), $label );
					} else {
						/* translators: %s: placement, for example "Before the content". */
						$text = sprintf( __( 'Skipped at %s: automatic disclosures are turned off for this post.', 'wp-affiliate-disclosure' ), $label );
					}
					$trail[] = self::entry( $id, $name, $placement, 'skipped', $skip['code'], $text, $order );
					continue;
				}

				$won    = $resolved['placements'][ $placement ] ?? null;
				$winner = null === $won ? 0 : (int) $won['winner'];
				if ( $winner === $id ) {
					$override_text                           = '' !== $overrides['text'];
					$placements[ $placement ]['winner']      = array(
						'rule_id' => $id,
						'name'    => $name,
					);
					$placements[ $placement ]['text_source'] = $override_text ? 'override' : 'rule';
					$placements[ $placement ]['style']       = array(
						'preset' => (string) $won['preset'],
						'source' => (string) $won['source'],
						'label'  => self::preset_label( (string) $won['preset'] ),
					);
					if ( $override_text ) {
						/* translators: 1: placement, for example "Before the content"; 2: style, for example "Soft style". */
						$text = sprintf( __( 'Used for %1$s, with this post\'s override text, %2$s.', 'wp-affiliate-disclosure' ), $label, self::style_phrase( (string) $won['preset'] ) );
					} else {
						/* translators: 1: placement, for example "Before the content"; 2: style, for example "Soft style". */
						$text = sprintf( __( 'Used for %1$s, %2$s.', 'wp-affiliate-disclosure' ), $label, self::style_phrase( (string) $won['preset'] ) );
					}
					$trail[] = self::entry( $id, $name, $placement, 'won', 'won', $text, $order );
				} else {
					/* translators: 1: placement; 2: the winning rule's position in the order; 3: the winning rule's name. */
					$text    = sprintf( __( 'Matches %1$s, but rule %2$d "%3$s" comes first and is used there.', 'wp-affiliate-disclosure' ), $label, $orders[ $winner ] ?? 0, $names[ $winner ] ?? '' );
					$trail[] = self::entry( $id, $name, $placement, 'lost', 'lower-priority', $text, $order );
				}
			}
		}

		$shown      = self::shown( $blocks, $placements, $v15 );
		$auto_names = array();
		$any_auto   = false;
		foreach ( $shown as $line ) {
			if ( 'automatic' === $line['kind'] ) {
				$any_auto                             = true;
				$auto_names[ (int) $line['rule_id'] ] = $names[ (int) $line['rule_id'] ] ?? '';
			}
		}
		$any_override = '' !== $overrides['text'] || '' !== $overrides['placement'] || '' !== $overrides['preset'];

		// Why (ED-25).
		if ( null !== $skip && 'block-present' === $skip['code'] ) {
			// Only the rule that would have won each placement (its first
			// candidate in order), deduped, in placement order.
			$skipped = array();
			foreach ( $placements as $slot ) {
				if ( array() !== $slot['candidates'] ) {
					$first             = (int) $slot['candidates'][0];
					$skipped[ $first ] = $names[ $first ] ?? '';
				}
			}
			if ( array() !== $skipped ) {
				/* translators: %s: rule names, for example "A · Reviews disclosure". */
				$why = sprintf( __( 'The post has a disclosure block with text, so the automatic disclosure from %s is skipped.', 'wp-affiliate-disclosure' ), RuleSummary::join( array_values( $skipped ) ) );
			} else {
				$why = __( 'The post has a disclosure block with text, so the automatic disclosure is skipped.', 'wp-affiliate-disclosure' );
			}
		} elseif ( self::SKIP_DISABLED === $resolved['skip'] ) {
			$why = $resolved['block']
				? __( 'Automatic disclosures are turned off for this post. The disclosure block still shows.', 'wp-affiliate-disclosure' )
				: __( 'Automatic disclosures are turned off for this post.', 'wp-affiliate-disclosure' );
		} elseif ( self::SKIP_FILTER === $resolved['skip'] ) {
			$why = __( 'Automatic disclosures are turned off for this post by a site filter.', 'wp-affiliate-disclosure' );
		} elseif ( $any_auto ) {
			/* translators: %s: rule names, for example "B · Main affiliate disclosure". */
			$why = sprintf( __( 'From rule %s.', 'wp-affiliate-disclosure' ), RuleSummary::join( array_values( $auto_names ) ) );
			if ( $any_override ) {
				$why .= ' ' . self::override_sentence( $overrides );
			}
		} elseif ( ! $v15 && array() !== $shown ) {
			$why = __( 'Only the block\'s saved plain-text copy shows: the block type is not registered.', 'wp-affiliate-disclosure' );
		} elseif ( array() !== $matched_rules ) {
			/* translators: %s: rule names. */
			$why = sprintf( __( 'Rule %s matches this post but adds nothing automatically (shortcode or widget only).', 'wp-affiliate-disclosure' ), RuleSummary::join( wp_list_pluck( $matched_rules, 'name' ) ) );
		} elseif ( array() === $ordered ) {
			$why = __( 'There are no disclosure rules yet.', 'wp-affiliate-disclosure' );
		} else {
			$why = __( 'No Live rule matches this post.', 'wp-affiliate-disclosure' );
		}

		// Facts (ED-27).
		if ( null !== $skip && 'block-present' === $skip['code'] ) {
			$automatic = array(
				'code'  => 'block-present',
				'label' => __( 'Skipped (block present)', 'wp-affiliate-disclosure' ),
			);
		} elseif ( null !== $skip && 'filter' === $skip['code'] ) {
			$automatic = array(
				'code'  => 'filter',
				'label' => __( 'Off (site filter)', 'wp-affiliate-disclosure' ),
			);
		} elseif ( null !== $skip ) {
			$automatic = array(
				'code'  => 'post-disabled',
				'label' => __( 'Off for this post', 'wp-affiliate-disclosure' ),
			);
		} elseif ( $any_auto ) {
			$automatic = array(
				'code'  => 'shows',
				'label' => __( 'Shows', 'wp-affiliate-disclosure' ),
			);
		} elseif ( array() !== $matched_rules ) {
			$automatic = array(
				'code'  => 'shortcode-only',
				'label' => __( 'None here (shortcode only)', 'wp-affiliate-disclosure' ),
			);
		} else {
			$automatic = array(
				'code'  => 'no-rule',
				'label' => __( 'No rule matches this post', 'wp-affiliate-disclosure' ),
			);
		}

		$parts = array();
		if ( '' !== $overrides['text'] ) {
			$parts[] = __( 'Text', 'wp-affiliate-disclosure' );
		}
		if ( '' !== $overrides['placement'] ) {
			/* translators: %s: placement, for example "After paragraph 2". */
			$parts[] = sprintf( __( 'Placement: %s', 'wp-affiliate-disclosure' ), RuleValidator::placement_label( $overrides['placement'] ) );
		}
		if ( '' !== $overrides['preset'] ) {
			/* translators: %s: current style, such as Site or Soft. */
			$parts[] = sprintf( __( 'Style: %s', 'wp-affiliate-disclosure' ), self::preset_label( $overrides['preset'] ) );
		}

		// ED-35: the reason the override fields have no effect, in this order.
		$disabled_reason = null;
		if ( array() === $matched_rules ) {
			$disabled_reason = __( 'No rule matches this post, so there is nothing to override.', 'wp-affiliate-disclosure' );
		} elseif ( $resolved['block'] ) {
			$disabled_reason = __( 'The block replaces the automatic disclosure, so these settings have no effect while it is in the post.', 'wp-affiliate-disclosure' );
		} elseif ( $disabled || self::SKIP_FILTER === $resolved['skip'] ) {
			$disabled_reason = __( 'The automatic disclosure is turned off for this post, so these settings have no effect.', 'wp-affiliate-disclosure' );
		}

		return array(
			'placements'            => $placements,
			'trail'                 => $trail,
			'shown'                 => array_map(
				static function ( array $line ): array {
					unset( $line['sort'] );
					return $line;
				},
				$shown
			),
			'skip'                  => $skip,
			'why'                   => $why,
			'automatic'             => $automatic,
			'matched_rules'         => $matched_rules,
			'override_line'         => array() !== $parts ? RuleSummary::join( $parts ) : __( 'None', 'wp-affiliate-disclosure' ),
			'overrides_active'      => $disabled || array() !== $parts,
			'overrides_have_effect' => null === $disabled_reason,
			'disabled_reason'       => $disabled_reason,
			'disable_help'          => $resolved['block']
				? __( 'Already skipped because of the block. This setting doesn\'t remove the block.', 'wp-affiliate-disclosure' )
				: __( 'Only the automatic disclosure. A disclosure block in the post still shows.', 'wp-affiliate-disclosure' ),
			'placement_options'     => self::placement_options( $post_id ),
			'preset_options'        => self::preset_options( $post_id ),
			'preview_html'          => self::preview_html( $post, $shown, $ordered ),
			'code_path'             => $v15 ? 'v15' : 'legacy',
		);
	}

	/**
	 * Per-request memo of the rule loading that does not depend on the post
	 * (Posts column: explain() runs once per row, up to 999 rows).
	 *
	 * Correctness: the memo holds only what a rule write can change: the Live
	 * rule list (RuleRepository::live_rules()) and the IDs of the non-Live
	 * rules (the get_posts() in ordered_rules()). Both are functions of the
	 * `wpadc` posts (status, title, existence) and their `_wpadc_*` meta. Every
	 * way core changes a post goes through clean_post_cache (insert, update,
	 * status change, trash, untrash, delete), and meta writes go through the
	 * added/updated/deleted_post_meta actions; both bump `$version`, which
	 * drops the memo. (`last_changed` is not used: core does not bump it for a
	 * post meta write.) The memo is also keyed on the blog ID. Only rules()
	 * without an explicit `rules` context uses it; a caller that passes its
	 * own rules or an unsaved draft rule never reads or fills it.
	 *
	 * @var array{blog:int,version:int,live:?array,others:?array}|null
	 */
	private static $memo = null;

	/**
	 * Bumped whenever a rule post or `_wpadc_` meta changes.
	 *
	 * @var int
	 */
	private static $version = 0;

	/**
	 * Test seam and invalidation: forget the memoized rule loading.
	 *
	 * @return void
	 */
	public static function reset_request_cache(): void {
		self::$memo = null;
		++self::$version;
	}

	/**
	 * Invalidation callback for clean_post_cache.
	 *
	 * @param int           $post_id Post ID.
	 * @param \WP_Post|null $post    Post, when core passes it.
	 * @return void
	 */
	public static function on_post_change( $post_id, $post = null ): void {
		$type = $post instanceof \WP_Post ? $post->post_type : get_post_type( (int) $post_id );
		if ( false === $type || RuleRepository::POST_TYPE === $type ) {
			self::reset_request_cache();
		}
	}

	/**
	 * Invalidation callback for the post meta actions.
	 *
	 * @param mixed  $a Meta ID(s) (added/updated) or meta IDs (deleted).
	 * @param int    $post_id Post ID.
	 * @param string $key     Meta key.
	 * @return void
	 */
	public static function on_meta_change( $a, $post_id, $key = '' ): void {
		unset( $a, $post_id );
		if ( is_string( $key ) && 0 === strpos( $key, '_wpadc_' ) ) {
			self::reset_request_cache();
		}
	}

	/**
	 * Open the memo for this blog (hooks are (re)attached idempotently).
	 *
	 * @return void
	 */
	private static function open_memo(): void {
		if ( false === has_action( 'clean_post_cache', array( self::class, 'on_post_change' ) ) ) {
			add_action( 'clean_post_cache', array( self::class, 'on_post_change' ), 10, 2 );
			foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
				add_action( $hook, array( self::class, 'on_meta_change' ), 10, 3 );
			}
			// Hooks were missing, so changes may have been missed: start clean.
			self::$memo = null;
		}
		$blog = get_current_blog_id();
		if ( null === self::$memo || self::$memo['blog'] !== $blog ) {
			self::$memo = array(
				'blog'   => $blog,
				'live'   => null,
				'others' => null,
			);
		}
	}

	/**
	 * The Live rules, loaded once per request until a rule changes.
	 *
	 * @return array[]
	 */
	private static function memo_live_rules(): array {
		self::open_memo();
		if ( null === self::$memo['live'] ) {
			$before = self::$version;
			$loaded = RuleRepository::live_rules();
			if ( $before !== self::$version ) {
				return $loaded; // A rule changed while loading: do not keep it.
			}
			self::$memo['live'] = $loaded;
		}
		return self::$memo['live'];
	}

	/**
	 * IDs of the rules that are not Live and not trashed, loaded once per request until a rule changes.
	 *
	 * @return int[]
	 */
	private static function memo_other_rule_ids(): array {
		self::open_memo();
		if ( null === self::$memo['others'] ) {
			$before = self::$version;
			$ids    = get_posts(
				array(
					'post_type'        => RuleRepository::POST_TYPE,
					'post_status'      => array_values( array_diff( Rule::STATUSES, array( 'publish' ) ) ),
					'posts_per_page'   => -1,
					'fields'           => 'ids',
					'no_found_rows'    => true,
					'suppress_filters' => true,
				)
			);
			$ids = array_map( 'intval', (array) $ids );
			if ( $before !== self::$version ) {
				return $ids;
			}
			self::$memo['others'] = $ids;
		}
		return self::$memo['others'];
	}

	/**
	 * Every rule that is not trashed, Live or not, in ENG-4 order (ranked
	 * rules by priority then ID, unranked ones after them by ID; the Live
	 * rules keep resolve()'s order). `rule` is the rule array for a Live
	 * rule and null for any other status.
	 *
	 * @param array[] $rules The Live rules (rules()).
	 * @return array[] Each: `id`, `name`, `rule`.
	 */
	private static function ordered_rules( array $rules ): array {
		$live = array();
		foreach ( $rules as $rule ) {
			$live[ (int) $rule['id'] ] = $rule;
		}
		$others = self::memo_other_rule_ids();

		$items = array();
		foreach ( array_merge( array_keys( $live ), array_map( 'intval', (array) $others ) ) as $id ) {
			if ( isset( $items[ $id ] ) ) {
				continue;
			}
			$ranked       = metadata_exists( 'post', $id, RuleRepository::PRIORITY_KEY );
			$title        = wp_specialchars_decode( (string) get_post_field( 'post_title', $id, 'raw' ), ENT_QUOTES );
			$items[ $id ] = array(
				'id'   => $id,
				/* translators: %d: rule ID. */
				'name' => '' !== trim( $title ) ? $title : sprintf( __( 'Rule %d', 'wp-affiliate-disclosure' ), $id ),
				'rule' => $live[ $id ] ?? null,
				'key'  => array( $ranked ? 0 : 1, $ranked ? (int) get_post_meta( $id, RuleRepository::PRIORITY_KEY, true ) : 0, $id ),
			);
		}
		uasort(
			$items,
			static function ( array $a, array $b ): int {
				return $a['key'] <=> $b['key'];
			}
		);
		return array_values(
			array_map(
				static function ( array $item ): array {
					unset( $item['key'] );
					return $item;
				},
				$items
			)
		);
	}

	/**
	 * The notice blocks of the content as the sidebar lists them.
	 *
	 * At or above the floor a notice in a synced pattern that does not count
	 * for this post (State::notice_blocks() with the post as host, the same
	 * author rule as detection) is listed as rendering but not counting, with
	 * the reason, so the list never says such a block replaces the disclosure
	 * and the trail explains why both show.
	 *
	 * @param string $content Content.
	 * @param bool   $v15     At or above the floor (the block type is registered).
	 * @param int    $post_id The post the content belongs to.
	 * @return array[] Each: `position` (int, or null when nested), `position_label`, `sort`,
	 *                 `renders`, `counts`, `preset`, `rule_id`, `reason`, `fallback`.
	 */
	private static function block_entries( string $content, bool $v15, int $post_id ): array {
		$out = array();
		foreach ( State::notice_blocks( $content, $v15 ? $post_id : 0 ) as $found ) {
			$attrs = $found['attrs'];
			$entry = array(
				'position'       => $found['nested'] ? null : (int) $found['position'],
				'position_label' => self::block_position_label( $found['nested'] ? null : (int) $found['position'] ),
				'sort'           => (int) $found['position'] + 0.5,
				'renders'        => false,
				'counts'         => false,
				'preset'         => '',
				'rule_id'        => 0,
				'reason'         => '',
				'fallback'       => '',
			);

			if ( ! $v15 ) {
				$entry['fallback'] = trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( $found['html'] ) ) );
				$entry['reason']   = __( 'WordPress is below 6.6, so the block type is not registered: WordPress prints the block\'s saved plain-text copy and the automatic disclosure is not skipped.', 'wp-affiliate-disclosure' );
				$out[]             = $entry;
				continue;
			}

			$resolved = NoticeRenderer::resolve( $attrs );
			if ( null === $resolved ) {
				$entry['reason'] = isset( $attrs['bindToRule'] ) && true === $attrs['bindToRule']
					? __( 'it is linked to a rule that is missing, a Draft or has no text, so it shows nothing.', 'wp-affiliate-disclosure' )
					: __( 'it has no text, so it is ignored and the automatic disclosure shows.', 'wp-affiliate-disclosure' );
			} elseif ( 'all' === $found['hidden'] ) {
				$entry['reason'] = __( 'it is hidden, so it counts as absent and the automatic disclosure shows.', 'wp-affiliate-disclosure' );
			} else {
				$entry['renders'] = true;
				$entry['preset']  = (string) $resolved['preset'];
				$entry['rule_id'] = (int) $resolved['rule_id'];
				if ( 'viewport' === $found['hidden'] ) {
					$entry['reason'] = __( 'it is hidden on some screen sizes, so it counts as absent and the automatic disclosure also shows.', 'wp-affiliate-disclosure' );
				} elseif ( isset( $found['counts'] ) && false === $found['counts'] ) {
					$entry['reason'] = __( 'it comes from a synced pattern made by someone who cannot change this post\'s disclosure, so the automatic disclosure also shows.', 'wp-affiliate-disclosure' );
				} else {
					$entry['counts'] = true;
				}
			}
			$out[] = $entry;
		}
		return $out;
	}

	/**
	 * The disclosures the post shows, in document order (ED-24).
	 *
	 * @param array[] $blocks     block_entries().
	 * @param array   $placements The explanation's placements.
	 * @param bool    $v15        At or above the floor.
	 * @return array[]
	 */
	private static function shown( array $blocks, array $placements, bool $v15 ): array {
		$shown = array();
		foreach ( $blocks as $block ) {
			if ( $v15 && $block['renders'] ) {
				$shown[] = array(
					'kind'           => 'block',
					'position'       => $block['position'],
					'position_label' => $block['position_label'],
					'preset'         => $block['preset'],
					'preset_label'   => self::preset_label( $block['preset'] ),
					'rule_id'        => $block['rule_id'],
					'sort'           => $block['sort'],
				);
			} elseif ( ! $v15 && '' !== $block['fallback'] ) {
				$shown[] = array(
					'kind'           => 'fallback',
					'position'       => $block['position'],
					'position_label' => $block['position_label'],
					'preset'         => '',
					'preset_label'   => self::preset_label( '' ),
					'rule_id'        => 0,
					'sort'           => $block['sort'],
				);
			}
		}
		$sort = array(
			'before-content' => -1,
			'after_p1'       => 1.25,
			'after_p2'       => 2.25,
			'after_p3'       => 3.25,
			'after-content'  => PHP_INT_MAX,
		);
		foreach ( $placements as $placement => $slot ) {
			if ( null === $slot['winner'] ) {
				continue;
			}
			$shown[] = array(
				'kind'           => 'automatic',
				'position'       => $placement,
				'position_label' => self::lower( RuleValidator::placement_label( $placement ) ),
				'preset'         => $slot['style']['preset'],
				'preset_label'   => $slot['style']['label'],
				'rule_id'        => $slot['winner']['rule_id'],
				'sort'           => $sort[ $placement ] ?? PHP_INT_MAX,
			);
		}
		$index = 0;
		foreach ( $shown as &$line ) {
			$line['index'] = $index++;
		}
		unset( $line );
		usort(
			$shown,
			static function ( array $a, array $b ): int {
				return array( $a['sort'], $a['index'] ) <=> array( $b['sort'], $b['index'] );
			}
		);
		foreach ( $shown as &$line ) {
			unset( $line['index'] );
		}
		unset( $line );
		return $shown;
	}

	/**
	 * Read-only front-end markup of the first automatic disclosure (ED-26),
	 * or null when none shows. Same view and style resolution as the
	 * render loop; no `the_content` run, no legacy `#wpadc-wrapper` id.
	 *
	 * @param \WP_Post $post    Post.
	 * @param array[]  $shown   shown().
	 * @param array[]  $ordered ordered_rules().
	 * @return string|null
	 */
	private static function preview_html( \WP_Post $post, array $shown, array $ordered ): ?string {
		if ( ! class_exists( '\WPADC_Disclosure_Statement_View' ) ) {
			return null;
		}
		foreach ( $shown as $line ) {
			if ( 'automatic' !== $line['kind'] ) {
				continue;
			}
			$rule = null;
			foreach ( $ordered as $item ) {
				if ( $item['id'] === (int) $line['rule_id'] ) {
					$rule = $item['rule'];
				}
			}
			$rule = is_array( $rule ) ? self::for_placement( $rule, (string) $line['position'], $post ) : null;
			if ( null === $rule ) {
				return null;
			}
			$rule['selected']    = (string) $line['position'];
			$rule['wrapper_id']  = '';
			$rule['style_class'] = isset( $rule['style_class'] ) ? (string) $rule['style_class'] : '';
			if ( '' === $rule['style_class'] ) {
				$style                = StyleResolver::for_rule( $rule, (int) $post->ID );
				$rule['style_class']  = $style['legacy_class'];
				$rule['style_source'] = $style['source'];
			}
			add_filter( 'wpadc_emit_legacy_wrapper_id', '__return_false', PHP_INT_MAX );
			try {
				$html = Markup::render_statement( $rule, Markup::source_for_post( (int) $post->ID, (string) $line['position'] ) );
			} finally {
				remove_filter( 'wpadc_emit_legacy_wrapper_id', '__return_false', PHP_INT_MAX );
			}
			return wp_kses_post( trim( (string) $html ) );
		}
		return null;
	}

	/**
	 * The "Where in the post" options (ED-33): Premium ones are `locked` on
	 * free, except the value the post already stores (a stored value can be
	 * kept, as the meta write gate allows).
	 *
	 * @param int $post_id Post ID.
	 * @return array[]
	 */
	private static function placement_options( int $post_id ): array {
		$stored  = PostMeta::normalize_placement( (string) get_post_meta( $post_id, PostOverrides::META_PLACEMENT, true ) );
		$premium = Tier::is_premium();
		$options = array(
			array(
				'value'   => '',
				'label'   => __( 'Use the rule\'s placement', 'wp-affiliate-disclosure' ),
				'premium' => false,
				'locked'  => false,
			),
		);
		foreach ( PostMeta::VALID_PLACEMENTS as $value ) {
			$is_premium = Tier::is_premium_placement( $value );
			$options[]  = array(
				'value'   => $value,
				'label'   => RuleValidator::placement_label( $value ),
				'premium' => $is_premium,
				'locked'  => $is_premium && ! $premium && $stored !== $value,
			);
		}
		return $options;
	}

	/**
	 * The "Style" options (ED-34) the override meta accepts, in UI order;
	 * "Custom (as set in 1.x)" only while the post stores it.
	 *
	 * @param int $post_id Post ID.
	 * @return array[]
	 */
	private static function preset_options( int $post_id ): array {
		$options = array(
			array(
				'value' => '',
				'label' => __( 'Use the rule\'s style', 'wp-affiliate-disclosure' ),
			),
		);
		foreach ( Presets::UI_TO_SLUG as $slug ) {
			if ( in_array( $slug, PostMeta::VALID_PRESETS, true ) ) {
				$options[] = array(
					'value' => $slug,
					'label' => self::preset_label( $slug ),
				);
			}
		}
		if ( Presets::CUSTOM === get_post_meta( $post_id, PostOverrides::META_PRESET, true ) ) {
			$options[] = array(
				'value' => Presets::CUSTOM,
				'label' => self::preset_label( Presets::CUSTOM ),
			);
		}
		return $options;
	}

	/**
	 * The ED-25 override sentence, parts in the order text, placement, style.
	 *
	 * @param array $overrides PostOverrides::get().
	 * @return string
	 */
	private static function override_sentence( array $overrides ): string {
		$mask = ( '' !== $overrides['text'] ? 1 : 0 ) | ( '' !== $overrides['placement'] ? 2 : 0 ) | ( '' !== $overrides['preset'] ? 4 : 0 );
		switch ( $mask ) {
			case 1:
				return __( 'Text is overridden for this post.', 'wp-affiliate-disclosure' );
			case 2:
				return __( 'Placement is overridden for this post.', 'wp-affiliate-disclosure' );
			case 3:
				return __( 'Text and placement are overridden for this post.', 'wp-affiliate-disclosure' );
			case 4:
				return __( 'Style is overridden for this post.', 'wp-affiliate-disclosure' );
			case 5:
				return __( 'Text and style are overridden for this post.', 'wp-affiliate-disclosure' );
			case 6:
				return __( 'Placement and style are overridden for this post.', 'wp-affiliate-disclosure' );
			case 7:
				return __( 'Text, placement and style are overridden for this post.', 'wp-affiliate-disclosure' );
		}
		return '';
	}

	/**
	 * Trail text for a Matcher miss.
	 *
	 * @param string $code     Matcher code.
	 * @param array  $rule     Rule array (overrides applied).
	 * @param string $type_one The post's type, singular, lower case.
	 * @return string
	 */
	private static function miss_text( string $code, array $rule, string $type_one ): string {
		switch ( $code ) {
			case Matcher::NO_TEXT:
				return __( 'Has no disclosure text, so it shows nothing.', 'wp-affiliate-disclosure' );
			case Matcher::POST_TYPE:
				/* translators: %s: post type, for example "page". */
				return sprintf( __( 'Shows on other post types, not on this %s.', 'wp-affiliate-disclosure' ), $type_one );
			case Matcher::CONDITION:
				/* translators: 1: post type, for example "post"; 2: what the rule targets, for example "Posts in Reviews". */
				return sprintf( __( 'Does not target this %1$s (%2$s).', 'wp-affiliate-disclosure' ), $type_one, RuleSummary::sentence( $rule ) );
			case Matcher::EXCLUDE:
				/* translators: %s: post type, for example "post". */
				return sprintf( __( 'Skips this %s: the rule\'s exceptions leave it out.', 'wp-affiliate-disclosure' ), $type_one );
		}
		return '';
	}

	/**
	 * One trail entry (ED-39). `order` is the rule's position in the rule
	 * order (1-based), for the Help checker's "Rule <order>" prefix.
	 *
	 * @param int|null    $rule_id   Rule ID, or null for a post-level entry.
	 * @param string|null $rule_name Rule name, or null.
	 * @param string|null $placement Placement slug, or null.
	 * @param string      $outcome   skipped|matched|won|lost|info.
	 * @param string      $code      ED-40 code.
	 * @param string      $text      Translated text.
	 * @param int|null    $order     Rule order, or null.
	 * @return array
	 */
	private static function entry( ?int $rule_id, ?string $rule_name, ?string $placement, string $outcome, string $code, string $text, ?int $order = null ): array {
		return array(
			'rule_id'   => $rule_id,
			'rule_name' => $rule_name,
			'placement' => $placement,
			'outcome'   => $outcome,
			'code'      => $code,
			'text'      => $text,
			'order'     => $order,
		);
	}

	/**
	 * Where a block is, in words.
	 *
	 * @param int|null $position Top-level paragraphs before it, or null when nested.
	 * @return string
	 */
	private static function block_position_label( ?int $position ): string {
		if ( null === $position ) {
			return __( 'in the post', 'wp-affiliate-disclosure' );
		}
		if ( 0 === $position ) {
			return __( 'before the content', 'wp-affiliate-disclosure' );
		}
		/* translators: %d: paragraph number. */
		return sprintf( __( 'after paragraph %d', 'wp-affiliate-disclosure' ), $position );
	}

	/**
	 * A stored preset slug's name (ENG-13 names).
	 *
	 * @param string $slug Stored slug.
	 * @return string
	 */
	private static function preset_label( string $slug ): string {
		switch ( $slug ) {
			case 'boxed':
				return __( 'Soft', 'wp-affiliate-disclosure' );
			case 'minimal':
				return __( 'Outline', 'wp-affiliate-disclosure' );
			case 'banner':
				return __( 'Banner', 'wp-affiliate-disclosure' );
			case 'inline':
				return __( 'Inline', 'wp-affiliate-disclosure' );
			case Presets::MATCH:
				return __( 'Match theme', 'wp-affiliate-disclosure' );
			case Presets::CUSTOM:
				return __( 'Custom (as set in 1.x)', 'wp-affiliate-disclosure' );
			case '':
				return __( 'No style', 'wp-affiliate-disclosure' );
		}
		return $slug;
	}

	/**
	 * "<Preset> style", or "no style".
	 *
	 * @param string $slug Stored slug.
	 * @return string
	 */
	private static function style_phrase( string $slug ): string {
		if ( '' === $slug ) {
			return __( 'no style', 'wp-affiliate-disclosure' );
		}
		/* translators: %s: style name, for example "Soft". */
		return sprintf( __( '%s style', 'wp-affiliate-disclosure' ), self::preset_label( $slug ) );
	}

	/**
	 * The post's type in words, singular, lower case ("post", "page").
	 *
	 * @param \WP_Post $post Post.
	 * @return string
	 */
	private static function type_label( \WP_Post $post ): string {
		$object = get_post_type_object( $post->post_type );
		$label  = $object && isset( $object->labels->singular_name ) ? (string) $object->labels->singular_name : (string) $post->post_type;
		return self::lower( $label );
	}

	/**
	 * Lower-case a label (multibyte-safe when available).
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function lower( string $text ): string {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $text ) : strtolower( $text );
	}

	/**
	 * Unsaved terms: taxonomy (a name or a REST base) of the post's type =>
	 * positive term IDs. Unknown taxonomies are dropped.
	 *
	 * @param \WP_Post $post  Post.
	 * @param array    $terms Raw `terms`.
	 * @return array<string,int[]>
	 */
	private static function clean_terms( \WP_Post $post, array $terms ): array {
		$by_base = array();
		foreach ( get_object_taxonomies( $post->post_type, 'objects' ) as $name => $taxonomy ) {
			$by_base[ (string) $name ] = (string) $name;
			if ( ! empty( $taxonomy->rest_base ) && is_string( $taxonomy->rest_base ) ) {
				$by_base[ $taxonomy->rest_base ] = (string) $name;
			}
		}
		$clean = array();
		foreach ( $terms as $key => $ids ) {
			if ( ! isset( $by_base[ (string) $key ] ) || ! is_array( $ids ) ) {
				continue;
			}
			$clean[ $by_base[ (string) $key ] ] = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
		}
		return $clean;
	}

	/**
	 * Run a callback with unsaved terms in place of the post's stored ones
	 * (through the `get_object_terms` filter, removed again afterwards).
	 * Nothing is written.
	 *
	 * @param int      $post_id Post ID.
	 * @param array    $terms   clean_terms().
	 * @param callable $fn      Callback.
	 * @return mixed
	 */
	private static function with_terms( int $post_id, array $terms, callable $fn ) {
		if ( array() === $terms ) {
			return $fn();
		}
		$filter = static function ( $found, $object_ids, $taxonomies, $args ) use ( $post_id, $terms ) {
			$taxonomies = array_values( (array) $taxonomies );
			$given      = array_values( array_intersect( $taxonomies, array_keys( $terms ) ) );
			$fields     = isset( $args['fields'] ) ? (string) $args['fields'] : 'all';
			if ( ! is_array( $found ) || array() === $given || array( $post_id ) !== array_map( 'intval', (array) $object_ids ) ) {
				return $found;
			}
			$whole = in_array( $fields, array( 'all', 'all_with_object_id' ), true );
			if ( ! $whole && count( $given ) !== count( $taxonomies ) ) {
				return $found; // Mixed request with a field list: leave it.
			}

			$replacement = array();
			foreach ( $given as $taxonomy ) {
				if ( array() === $terms[ $taxonomy ] ) {
					continue;
				}
				$list = get_terms(
					array(
						'taxonomy'   => $taxonomy,
						'include'    => $terms[ $taxonomy ],
						'hide_empty' => false,
					)
				);
				if ( is_array( $list ) ) {
					$replacement = array_merge( $replacement, $list );
				}
			}

			if ( $whole ) {
				$kept = array_filter(
					$found,
					static function ( $term ) use ( $given ) {
						return ! ( $term instanceof \WP_Term ) || ! in_array( $term->taxonomy, $given, true );
					}
				);
				if ( 'all_with_object_id' === $fields ) {
					foreach ( $replacement as $term ) {
						$term->object_id = $post_id;
					}
				}
				return array_values( array_merge( $kept, $replacement ) );
			}
			$map = array(
				'ids'    => 'term_id',
				'tt_ids' => 'term_taxonomy_id',
				'names'  => 'name',
				'slugs'  => 'slug',
			);
			if ( ! isset( $map[ $fields ] ) ) {
				return $found;
			}
			return wp_list_pluck( $replacement, $map[ $fields ] );
		};

		add_filter( 'get_object_terms', $filter, PHP_INT_MAX, 4 );
		try {
			return $fn();
		} finally {
			remove_filter( 'get_object_terms', $filter, PHP_INT_MAX );
		}
	}

	/**
	 * Keys and defaults of a rule array (RuleRepository shape) for a draft
	 * that does not carry all of them.
	 *
	 * @return array
	 */
	private static function rule_defaults(): array {
		return array(
			'id'                      => 0,
			'disclosure_statement'    => '',
			'statement_position'      => '',
			'priority'                => 1,
			'post_type'               => 'post',
			'condition'               => 'none',
			'ids'                     => '',
			'taxonomies'              => '',
			'advanced_filter'         => '',
			'exclude_taxonomies'      => '',
			'excludes_ids'            => '',
			'customize_appearance'    => 0,
			'style_preset'            => '',
			'content_parent_selector' => '.entry-content',
		);
	}
}
