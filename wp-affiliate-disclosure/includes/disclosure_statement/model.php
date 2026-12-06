<?php
/**
 * Disclosure Statement Model Class
 *
 * @author 		MojofyWP
 * @package 	includes/disclosure_statement
 * 
 */

defined( 'ABSPATH' ) || exit;

if ( !class_exists('WPADC_Disclosure_Statement_Model') ) :

class WPADC_Disclosure_Statement_Model {

	/**
	 * instance
	 *
	 * @access private
	 * @var array
	 */
	private $instance = null;

	/**
	 * Hook prefix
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
		return $this->instance;
	}

	/**
	 * Class Constructor
	 *
	 * @access private
	 */
    function __construct( $instance = array() ) {
		
		// setup variables
		$this->instance = $instance;
		$this->_hook_prefix = wpadc()->plugin_hook() . 'disclosure_statement/model/';
		
	}
	

	/**
	 * Get disclosure rules
	 *
	 * Live rules only (`publish`), on every tier, in ENG-4 order: priority
	 * ascending, ties by ID, rules with no priority meta last by ID. Loading
	 * and order live in \WPADC\Disclosure\RuleRepository; the array shape and
	 * the `get_disclosure_rules` filter are unchanged.
	 *
	 * @access public
	 * @param int $explicit_rule_id Rule ID for the shortcode `rule="X"` lookup; 0 for every Live rule.
	 * @return array Rules keyed by ID for an explicit lookup, otherwise a list.
	 */
	public function get_disclosure_rules( $explicit_rule_id = 0 ) {

		$rules = array();

		// Explicit rule lookup (shortcode rule="X"): a Live wpadc rule or nothing.
		if ( $explicit_rule_id > 0 ) {
			$rule = \WPADC\Disclosure\RuleRepository::find_live( (int) $explicit_rule_id );
			if ( null !== $rule ) {
				$rules[ (int) $explicit_rule_id ] = $rule;
			}
			return apply_filters( $this->_hook_prefix . 'get_disclosure_rules' , $rules , $this );
		}

		// Already in ENG-4 order (unranked rules last), so no re-sort here.
		$rules = \WPADC\Disclosure\RuleRepository::live_rules();

		return apply_filters( $this->_hook_prefix . 'get_disclosure_rules' , $rules , $this );
	}

	/**
	 * sort by priority: priority ascending, ties by rule ID ascending (ENG-4).
	 *
	 * @access public
	 * @return int
	 */
	public function sort_by_priority( $a, $b ) {
		return \WPADC\Disclosure\RuleRepository::compare( $a, $b );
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

} // end - class WPADC_Disclosure_Statement_Model

endif; // end - !class_exists('WPADC_Disclosure_Statement_Model')