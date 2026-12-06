<?php
/**
 * Builder Controller Class
 *
 * @author 		MojofyWP
 * @package 	builder/builder
 * 
 */

defined( 'ABSPATH' ) || exit;

if ( !class_exists('WPADC_Builder') ) :

class WPADC_Builder {

	/**
	 * Class instance
	 *
	 * @access private
	 * @var object
	 */
	private static $_instance = null;

	/**
	 * model
	 *
	 * @access private
	 * @var object
	 */
	private $_model = null;

	/**
	 * hook prefix
	 *
	 * @access private
	 * @var string
	 */
	private $_hook_prefix = null;

	/**
	 * Get class instance
	 *
	 * @access public
	 * @return object
	 */
	public static function get_instance() {
		if ( is_null( self::$_instance ) )
			self::$_instance = new WPADC_Builder();

		return self::$_instance;
	}

	/**
	 * Get Model
	 *
	 * @access public
	 * @return WPADC_Builder_Model
	 */
	public function get_model() {
		return $this->_model;
	}
	
	/**
	 * Class Constructor
	 * @access private
	 */
    function __construct() {

		$this->_hook_prefix = wpadc()->plugin_hook() . 'builder/';

    	// setup variables
    	$this->_model = new WPADC_Builder_Model();

		// register wpadc as custom post type
		add_action( 'init', array( &$this->_model, 'register_wpadc' ), 1 );

		// add wpadc shortcode (v1.4 unified handler)
		add_shortcode( 'wpadc' , array(&$this, 'render_shortcode') );

		// v1.4 — register human-readable alias only if no other plugin already owns it.
		if ( ! shortcode_exists( 'affiliate_disclosure' ) ) {
			add_shortcode( 'affiliate_disclosure' , array(&$this, 'render_shortcode') );
		}

		// add filter to the_content
		// v1.5 (fix 03.1, D6) — always registered, on every WordPress version, at the
		// v1.4 priorities. The v1.5 skip checks live in should_inject_disclosure().
		add_filter( 'the_content', array(&$this, 'add_statement_before_post'), 5 );
		add_filter( 'the_content', array(&$this, 'add_statement_after_post'), 8 );
		// v1.4 — after-paragraph injection runs at priority 11 (one tick after wpautop priority 10).
		add_filter( 'the_content', array(&$this, 'insert_after_paragraph_filter'), 11 );
    }

	/**
	 * v1.4 — Unified shortcode handler for [wpadc] and [affiliate_disclosure].
	 *
	 * Supported attributes (apply to BOTH shortcodes):
	 *   - style    : minimal|boxed|banner|inline (silently ignored if invalid)
	 *   - template : amazon|ftc (silently ignored if not in TemplateLibrary)
	 *   - variant  : short|long (default short)
	 *   - text     : custom override text (wp_kses_post; wins over template)
	 *   - rule     : numeric wpadc post id (0 = first match)
	 *   - id       : [wpadc] only — wrapper HTML id (legacy v1.3 behavior)
	 *
	 * @access public
	 * @param array  $atts          Shortcode attributes.
	 * @param string $content       Shortcode inner content (unused).
	 * @param string $shortcode_tag The actual tag used (wpadc | affiliate_disclosure).
	 * @return string
	 */
	public function render_shortcode( $atts = array(), $content = '', $shortcode_tag = '' ) {

		$atts = shortcode_atts( array(
			'style'    => '',
			'template' => '',
			'variant'  => 'short',
			'text'     => '',
			'rule'     => 0,
			'id'       => '',
		), $atts , $shortcode_tag ? $shortcode_tag : 'affiliate_disclosure' );

		$rule_id = absint( $atts['rule'] );

		// 1. Resolve text: text > template > rule's stored text.
		$override_text = '';
		if ( ! empty( $atts['text'] ) ) {
			$override_text = wp_kses_post( $atts['text'] );
		} elseif ( ! empty( $atts['template'] ) ) {
			$template_id = sanitize_key( $atts['template'] );
			$variant     = in_array( $atts['variant'], array( 'short', 'long' ), true ) ? $atts['variant'] : 'short';
			if ( class_exists( '\\WPADC\\Templates\\TemplateLibrary' ) ) {
				// Template text comes from translations: kses it as the block path does.
				$override_text = wp_kses_post( \WPADC\Templates\TemplateLibrary::get_text( $template_id, $variant ) );
			}
		}

		// rule="X" names a Live rule or nothing (ENG-2): a Draft, trashed or
		// deleted rule never prints its text. Without explicit text or a
		// template there is nothing else to show. The default rule (no
		// rule="") is the first Live rule with text in ENG-4 order; both go
		// through \WPADC\Disclosure\RuleRepository via the model.
		if ( $rule_id > 0 && '' === $override_text && ! \WPADC\Disclosure\RuleRepository::is_live( $rule_id ) ) {
			return apply_filters( $this->_hook_prefix . 'render_shortcode' , '' , $atts , $shortcode_tag , $this );
		}

		// 2. Resolve style class.
		$style_class  = '';
		$valid_styles = array( 'minimal', 'boxed', 'banner', 'inline' );
		if ( ! empty( $atts['style'] ) ) {
			$style = sanitize_key( $atts['style'] );
			if ( in_array( $style, $valid_styles, true ) ) {
				$style_class = 'wpadc-preset-' . $style;
			}
		}

		// v1.5 (fix 03.3) — per-post overrides fill in what the shortcode leaves
		// open. Explicit text, template and style attributes always win, and so
		// does an explicit rule="N": that shortcode shows rule N's own text and
		// style. Only named presets apply here ('custom' has no class).
		// VersionGate is tested first: class_exists() autoloads PostOverrides,
		// and no v1.5 class may load below the floor (FLR-12).
		if ( 0 === $rule_id
			&& \WPADC\Compat\VersionGate::is_supported()
			&& class_exists( '\WPADC\Disclosure\PostOverrides' )
			&& \WPADC\Disclosure\PostOverrides::is_registered() ) {
			$current_post_id = (int) get_the_ID();
			if ( $current_post_id ) {
				$overrides = \WPADC\Disclosure\PostOverrides::get( $current_post_id );
				if ( empty( $atts['text'] ) && empty( $atts['template'] ) && '' !== $overrides['text'] ) {
					$override_text = $overrides['text'];
				}
				if ( empty( $atts['style'] ) && in_array( $overrides['preset'], $valid_styles, true ) ) {
					$style_class = 'wpadc-preset-' . $overrides['preset'];
				}
			}
		}

		// 3. Legacy wrapper id — only honored on [wpadc].
		$wrapper_id = '';
		if ( 'wpadc' === $shortcode_tag && ! empty( $atts['id'] ) ) {
			$wrapper_id = sanitize_html_class( $atts['id'] );
		}

		$component = new WPADC_Disclosure_Statement();
		$html = $component->render( 'shortcode', array(
			'rule_id'             => $rule_id,
			'override_text'       => $override_text,
			'style_class'         => $style_class,
			'wrapper_id'          => $wrapper_id,
			'skip_position_check' => true,
		) );

		return apply_filters( $this->_hook_prefix . 'render_shortcode' , ( !empty( $html ) ? $html : '' ) , $atts , $shortcode_tag , $this );
	}

	/**
	 * Guard for the_content callbacks — only inject disclosures inside the
	 * main loop on singular front-end content. Prevents disclosures from
	 * leaking into widgets, REST output, excerpts, and featured-image
	 * processing where the_content may run outside the loop.
	 *
	 * Called by each of the three callbacks (priorities 5, 8 and 11), so the
	 * v1.5 checks, including the wpadc_skip_auto_insertion filter, may run
	 * up to three times per the_content call.
	 *
	 * @access private
	 * @return bool
	 */
	private function should_inject_disclosure() {
		if ( is_admin() ) {
			return false;
		}
		if ( ! function_exists( 'in_the_loop' ) || ! in_the_loop() ) {
			return false;
		}
		if ( ! is_main_query() ) {
			return false;
		}
		if ( is_home() || is_archive() ) {
			return false;
		}
		if ( ! is_singular() ) {
			return false;
		}
		$post_id = (int) get_the_ID();
		// 2.0 (FLR-11, D5 fix) — below WPADC_MIN_WP a saved disclosure block
		// with fallback text replaces every automatic placement. Core block
		// parsing only: no v1.5 class is loaded or called down here. Per-post
		// overrides, disable and wpadc_skip_auto_insertion stay v1.5-only.
		if ( ! \WPADC\Compat\VersionGate::is_supported() ) {
			return ! ( $post_id && $this->post_has_saved_disclosure_block( $post_id ) );
		}
		// v1.5 (fix 03.2) — per-post disable, block presence and the
		// wpadc_skip_auto_insertion filter. Runs only after the v1.4 checks
		// above (never on archives, feeds or admin) and only at or above
		// WPADC_MIN_WP: PostOverrides is registered by Plugin::register_v15_services(),
		// and VersionGate is the explicit floor gate (fix 02.5), tested first
		// because class_exists() autoloads PostOverrides.
		if ( class_exists( '\WPADC\Disclosure\PostOverrides' )
			&& \WPADC\Disclosure\PostOverrides::is_registered() ) {
			if ( $post_id && \WPADC\Disclosure\PostOverrides::should_skip( $post_id ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * 2.0 (FLR-11–FLR-14) — Below the floor only: whether the post's content
	 * holds an affiliate-disclosure/notice block whose saved `.wpadc-fallback`
	 * copy has text. Below WPADC_MIN_WP the block type is not registered, so
	 * WordPress prints that saved copy and it is the post's disclosure.
	 *
	 * Uses only core functions available below the floor (has_block() as a
	 * fast exit, parse_blocks(), innerBlocks walked recursively); it never
	 * loads a v1.5 class (State, NoticeRenderer, PostOverrides, BlocksProvider).
	 * A block with an empty or missing fallback (saved before the fallback
	 * existed) does not count (FLR-13). Reusable-block references are not
	 * followed. A post that still needs its password counts as having no
	 * block, as at the floor. The result passes through
	 * `wpadc_post_has_disclosure_block` with the floor's arguments (FLR-14).
	 *
	 * @access private
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private function post_has_saved_disclosure_block( int $post_id ): bool {
		$post   = get_post( $post_id );
		$result = false;
		if ( $post instanceof WP_Post
			&& ! post_password_required( $post )
			&& has_block( 'affiliate-disclosure/notice', $post ) ) {
			$result = $this->blocks_hold_saved_disclosure( parse_blocks( (string) $post->post_content ), 0 );
		}

		/** This filter is documented in src/Disclosure/State.php (post_has_disclosure_block()). */
		return (bool) apply_filters( 'wpadc_post_has_disclosure_block', $result, $post_id );
	}

	/**
	 * Walk parsed blocks (and their innerBlocks) for a notice block with
	 * non-empty saved fallback text.
	 *
	 * @access private
	 * @param array $blocks parse_blocks() output.
	 * @param int   $depth  Nesting depth (stops at 50).
	 * @return bool
	 */
	private function blocks_hold_saved_disclosure( array $blocks, int $depth ): bool {
		if ( $depth > 50 ) {
			return false;
		}
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			if ( isset( $block['blockName'] ) && 'affiliate-disclosure/notice' === $block['blockName']
				&& '' !== self::saved_fallback_text( isset( $block['innerHTML'] ) ? (string) $block['innerHTML'] : '' ) ) {
				return true;
			}
			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] )
				&& $this->blocks_hold_saved_disclosure( $block['innerBlocks'], $depth + 1 ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The text of the saved `.wpadc-fallback` element in a block's innerHTML:
	 * tags stripped, entities decoded, then whitespace, every Unicode space
	 * and separator and every invisible format character (zero-width
	 * characters, word joiner, BOM, soft hyphen) trimmed (FLR-13). The same
	 * character class as WPADC\Blocks\NoticeRenderer::INVISIBLE_PATTERN,
	 * kept literal here so no v1.5 class loads below the floor. '' when
	 * there is no such element.
	 *
	 * @access private
	 * @param string $html Block innerHTML.
	 * @return string
	 */
	private static function saved_fallback_text( string $html ): string {
		if ( false === strpos( $html, 'wpadc-fallback' ) ) {
			return '';
		}
		$pattern = '/<([a-z][a-z0-9-]*)\b[^>]*\bclass\s*=\s*("|\')(?:[^"\']*\s)?wpadc-fallback(?:\s[^"\']*)?\2[^>]*>(.*?)<\/\1\s*>/is';
		if ( ! preg_match( $pattern, $html, $match ) ) {
			return '';
		}
		$text = html_entity_decode( wp_strip_all_tags( $match[3] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = preg_replace( '/^[\s\p{Z}\p{Cf}\x{0085}]+|[\s\p{Z}\p{Cf}\x{0085}]+$/u', '', $text );
		return is_string( $text ) ? $text : '';
	}

	/**
	 * add disclosure statement before content
	 *
	 * @access public
	 * @return string
	 */
	public function add_statement_before_post( $content ) {
		if ( ! $this->should_inject_disclosure() ) {
			return $content;
		}
		$component = new WPADC_Disclosure_Statement();
		$statement = $component->render( 'before-content' );
		return ( !empty( $statement ) ? $statement : '' ) . $content;
	}

	/**
	 * add disclosure statement after content
	 *
	 * @access public
	 * @return string
	 */
	public function add_statement_after_post( $content ) {
		if ( ! $this->should_inject_disclosure() ) {
			return $content;
		}
		$component = new WPADC_Disclosure_Statement();
		$statement = $component->render( 'after-content' );
		return $content . ( !empty( $statement ) ? $statement : '' );
	}

	/**
	 * v1.4 — Inject disclosure after Nth paragraph for matching rules.
	 *
	 * Runs at the_content priority 11 (after wpautop). Iterates each rule's
	 * statement_position CSV and inserts after the requested paragraph.
	 *
	 * @access public
	 * @param string $content Post content (already wpautop'd).
	 * @return string
	 */
	public function insert_after_paragraph_filter( $content ) {
		// v1.5 (fix 03.7) — a third party may call apply_filters( 'the_content', null ).
		// preg_split() below would raise a PHP 8.1+ deprecation for null.
		if ( ! is_string( $content ) ) {
			return $content;
		}
		if ( ! $this->should_inject_disclosure() ) {
			return $content;
		}

		$component      = new WPADC_Disclosure_Statement();
		$placement_to_n = array(
			'after_p1' => 1,
			'after_p2' => 2,
			'after_p3' => 3,
		);

		// Collect first, then insert in descending order so earlier insertions
		// don't shift paragraph offsets for later ones.
		$insertions = array();
		foreach ( $placement_to_n as $position => $n ) {
			$disclosure = $component->render( $position );
			if ( ! empty( $disclosure ) ) {
				$insertions[ $n ] = $disclosure;
			}
		}

		krsort( $insertions );
		foreach ( $insertions as $n => $disclosure ) {
			$content = $this->insert_after_paragraph( $content, $disclosure, $n );
		}

		return $content;
	}

	/**
	 * Insert disclosure HTML after the Nth top-level paragraph of content (the
	 * same logic the `the_content` callback uses), for the rule preview.
	 *
	 * @access public
	 * @param string $content    Post content (already wpautop'd).
	 * @param string $disclosure HTML to insert.
	 * @param int    $n          Paragraph number (1, 2, or 3).
	 * @return string
	 */
	public static function insert_html_after_paragraph( $content, $disclosure, $n ) {
		return self::get_instance()->insert_after_paragraph( (string) $content, (string) $disclosure, (int) $n );
	}

	/**
	 * Insert disclosure HTML after the Nth paragraph in content.
	 *
	 * @access private
	 * @param string $content    Post content (already wpautop'd).
	 * @param string $disclosure HTML to insert.
	 * @param int    $n          Paragraph number (1, 2, or 3).
	 * @return string
	 */
	private function insert_after_paragraph( $content, $disclosure, $n ) {
		// Split content into text fragments and HTML tags so we can track
		// block-element nesting depth. Only top-level </p> tags (depth === 0)
		// count as real content paragraphs — this prevents paragraphs inside
		// injected disclosure wrappers (already added at earlier filter priorities)
		// from being counted.
		$parts = preg_split( '/(<[^>]+>)/', $content, -1, PREG_SPLIT_DELIM_CAPTURE );

		$block_open  = '/^<(div|article|section|aside|nav|header|footer|figure|blockquote|details|ul|ol|table)\b[^>]*>$/i';
		$block_close = '/^<\/(div|article|section|aside|nav|header|footer|figure|blockquote|details|ul|ol|table)>$/i';

		$depth    = 0;
		$p_count  = 0;
		$out      = '';
		$inserted = false;

		foreach ( $parts as $part ) {
			if ( preg_match( $block_open, $part ) ) {
				$depth++;
			} elseif ( preg_match( $block_close, $part ) ) {
				$depth = max( 0, $depth - 1 );
			}

			$out .= $part;

			if ( ! $inserted && $depth === 0 && strtolower( $part ) === '</p>' ) {
				$p_count++;
				if ( $p_count >= $n ) {
					$out     .= $disclosure;
					$inserted = true;
				}
			}
		}

		if ( ! $inserted ) {
			$out .= $disclosure;
		}

		return $out;
	}

	/**
	 * sample function
	 *
	 * @access public
	 * @return string
	 */
	public function sample_func() {

		$output = '';

		return apply_filters( $this->_hook_prefix . 'sample_func' , $output , $this );
	}

	/* END
	------------------------------------------------------------------- */

} // end - class WPADC_Builder

WPADC_Builder::get_instance();

endif; // end - !class_exists('WPADC_Builder')