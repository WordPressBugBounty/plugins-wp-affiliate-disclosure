<?php
/**
 * Disclosure Statement Controller Class
 *
 * @author 		MojofyWP
 * @package 	includes/disclosure_statement
 * 
 */

defined( 'ABSPATH' ) || exit;

if ( !class_exists('WPADC_Disclosure_Statement') ) :

class WPADC_Disclosure_Statement {

	/**
	 * instance
	 *
	 * @access private
	 * @var array
	 */
	private $_instance = null;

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
	 * Get instance
	 *
	 * @access public
	 * @return array
	 */
	public function get_instance() {
		return $this->_instance;
	}

	/**
	 * Get Model
	 *
	 * @access public
	 * @return WPADC_Disclosure_Statement_Model
	 */
	public function get_model() {
		return $this->_model;
	}
	
	/**
	 * Class Constructor
	 * @param array
	 * @access private
	 */
    function __construct( $args = array() ) {

		$this->_hook_prefix = wpadc()->plugin_hook() . 'disclosure_statement/';
		$defaults = $this->default_value();
		$defaults['hook_prefix'] = $this->_hook_prefix;

		$instance = apply_filters( $this->_hook_prefix . 'args' , wp_parse_args( $args, $defaults ) , $args , $defaults );

    	// setup variables
    	$this->_instance = $instance;
    	$this->_model = new WPADC_Disclosure_Statement_Model( $this->_instance );

    }

	/**
	 * default values
	 *
	 * @access public
	 */
	public function default_value() {
		return apply_filters( $this->_hook_prefix . 'default_value' , wpadcb_default_meta() );
	}

	/**
	 * Render
	 *
	 * @access public
	 * @param string $selected Position slug being rendered (before-content/after-content/after_p1/after_p2/after_p3/shortcode/widget).
	 * @param array  $args     Optional overrides:
	 *                          - rule_id (int)       Render this specific rule (verifies post_type === 'wpadc'). 0 = auto-match.
	 *                          - override_text (str) Replace the rule's stored disclosure text.
	 *                          - style_class (str)   Preset class to add (e.g. 'wpadc-preset-banner') — wins over rule's stored preset.
	 *                          - wrapper_id (str)    Legacy [wpadc id="X"] wrapper id.
	 *                          - skip_position_check (bool) When true (shortcode path), bypass position-match logic.
	 */
	public function render( $selected, $args = array() ) {
		global $post;
		$html = '';

		$args = wp_parse_args( $args, array(
			'rule_id' => 0,
			'override_text' => '',
			'style_class' => '',
			'wrapper_id' => '',
			'skip_position_check' => false,
		) );

		$rules = $this->_model->get_disclosure_rules( absint( $args['rule_id'] ) );

		// Shortcode / explicit-rule path: bypass position + post-type matching;
		// just render the rule with overrides applied. Returns first available.
		if ( ! empty( $args['skip_position_check'] ) ) {
			foreach ( $rules as $rule ) {
				$rule['selected']     = $selected;
				$rule['style_class']  = $args['style_class'];
				$rule['wrapper_id']   = $args['wrapper_id'];
				if ( ! empty( $args['override_text'] ) ) {
					$rule['disclosure_statement'] = $args['override_text'];
				}
				if ( ! empty( $rule['disclosure_statement'] ) ) {
					// The shortcode path applies the per-post override itself
					// (render_shortcode()), so resolve rule -> site only.
					if ( empty( $rule['style_class'] ) ) {
						$resolved             = \WPADC\Styling\StyleResolver::for_rule( $rule, 0 );
						$rule['style_class']  = $resolved['legacy_class'];
						$rule['style_source'] = $resolved['source'];
					}
					$html = \WPADC\Disclosure\Markup::render_statement( $rule, 'shortcode' );
					return $html;
				}
			}
			// No rule matched but override_text was supplied → render synthetic.
			if ( ! empty( $args['override_text'] ) ) {
				$synthetic = array(
					'id'                   => 0,
					'disclosure_statement' => $args['override_text'],
					'selected'             => $selected,
					'style_class'          => $args['style_class'],
					'wrapper_id'           => $args['wrapper_id'],
				);
				return \WPADC\Disclosure\Markup::render_statement( $synthetic, 'shortcode' );
			}
			return '';
		}

		// Automatic placements (ENG-7, RP-4): the first Live rule, in ENG-4
		// order, that has this placement and whose Matcher code is `match`
		// wins; evaluation stops there. A rule's exception removes only that
		// rule. Exceptions apply on every tier (ENG-8, RP-9). The post-type
		// test runs against the global post on a singular view of its type,
		// as v1.4's is_singular( $post_type ) did.
		if ( ! ( $post instanceof WP_Post ) || ! is_singular( $post->post_type ) ) {
			return $html;
		}

		foreach ( $rules as $rule ) {

			$rule['selected'] = $selected;
			$rule['style_class'] = $args['style_class'];
			$rule['wrapper_id'] = $args['wrapper_id'];
			if ( ! empty( $args['override_text'] ) ) {
				$rule['disclosure_statement'] = $args['override_text'];
			}
			/**
			 * Filters one rule on the automatic-match path, before its positions are read.
			 *
			 * Used by \WPADC\Disclosure\PostOverrides (v1.5 per-post overrides). With no
			 * callback attached this line is a no-op, so the v1.4 output is unchanged.
			 *
			 * @internal Not public API; the name and arguments may change.
			 *
			 * @param array  $rule     Rule data from the model.
			 * @param string $selected Position being rendered.
			 * @param int    $post_id  Current post ID (0 when there is no global post).
			 */
			$rule = apply_filters( $this->_hook_prefix . 'auto_rule', $rule, $selected, (int) $post->ID );
			$statement_position = ( !empty( $rule[ 'statement_position' ] ) ? explode(',',$rule[ 'statement_position' ]) : array() );

			// Style (ENG-12): the per-post override has set style_class above;
			// otherwise the rule's own style or the site default decides the
			// legacy preset class. A rule without mode meta is `own`, which
			// prints what 1.5 printed. `style_source` lets the accessible view
			// mark a site-styled disclosure (wpadc-style-site); the 1.5 view
			// ignores it.
			if ( empty( $rule['style_class'] ) ) {
				$resolved             = \WPADC\Styling\StyleResolver::for_rule( $rule, (int) $post->ID );
				$rule['style_class']  = $resolved['legacy_class'];
				$rule['style_source'] = $resolved['source'];
			}

			// (a) the rule has this placement
			if ( ! in_array( $selected, $statement_position ) ) {
				continue;
			}

			// (b)-(e) text, post type, condition, own exception
			if ( \WPADC\Disclosure\Matcher::MATCH === \WPADC\Disclosure\Matcher::evaluate( $rule, $post ) ) {
				$html = \WPADC\Disclosure\Markup::render_statement( $rule, \WPADC\Disclosure\Markup::source_for_post( (int) $post->ID, $selected ) );
				break;
			}
		} // end $rules

		return $html;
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

} // end - class WPADC_Disclosure_Statement

endif; // end - !class_exists('WPADC_Disclosure_Statement')