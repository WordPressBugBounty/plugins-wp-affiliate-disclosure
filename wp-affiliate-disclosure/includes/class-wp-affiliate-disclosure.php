<?php
/**
 * WP Affiliate Disclosure Core Class
 *
 * @author 		MojofyWP
 * @package 	includes
 * 
 */

defined( 'ABSPATH' ) || exit;

if ( !class_exists('WPAffiliateDisclosure') ) :

class WPAffiliateDisclosure {

	/**
	 * Class instance
	 *
	 * @access private
	 * @var object
	 */
	private static $_instance = null;

	/**
	 * Absolute url to plugin's directory 
	 *
	 * @access private
	 * @var string
	 */
	private $_plugin_url = null;

	/**
	 * Absolute path to plugin's directory 
	 *
	 * @access private
	 * @var string
	 */
	private $_plugin_path = null;

	/**
	 * Plugin hook prefix ( for filter & action hooks )
	 *
	 * @access private
	 * @var string
	 */
	private $_plugin_hook = null;

	/**
	 * Plugin metabox prefix
	 *
	 * @access private
	 * @var string
	 */
	private $_plugin_meta_prefix = null;

	/**
	 * Plugin option id
	 *
	 * @access private
	 * @var string
	 */
	private $_plugin_options = null;

	/**
	 * Plugin labels
	 *
	 * @access private
	 * @var array
	 */
	private $_labels = null;

	/**
	 * Get class instance
	 *
	 * @access public
	 * @return object
	 */
	public static function get_instance() {
		if ( is_null( self::$_instance ) )
			self::$_instance = new WPAffiliateDisclosure();

		return self::$_instance;
	}

	/**
	 * Retrieve plugin path
	 *
	 * @access public
	 * @param string $path (optional) - appended into plugin directory
	 * @return string
	 */
	public function plugin_path( $path = '' ) {
		return $this->_plugin_path . ltrim($path, '/');
	}

	/**
	 * Retrieve plugin url
	 *
	 * @access public
	 * @param string $url (optional) - appended into plugin directory
	 * @return string
	 */
	public function plugin_url( $url = '' ) {
		return $this->_plugin_url . ltrim($url, '/');
	}

	/**
	 * Get plugin hook (for filter & action hooks )
	 *
	 * @access public
	 * @return string
	 */
	public function plugin_hook() {
		return $this->_plugin_hook;
	}

	/**
	 * Get plugin metabox prefix
	 *
	 * @access public
	 * @return string
	 */
	public function plugin_meta_prefix() {
		return $this->_plugin_meta_prefix;
	}

	/**
	 * Get plugin option id
	 *
	 * @access public
	 * @return string
	 */
	public function plugin_options() {
		return $this->_plugin_options;
	}

	/**
	 * Get plugin labels
	 *
	 * @access public
	 * @return array
	 */
	public function plugin_labels() {
		return apply_filters( 'wpadc_plugin_labels' , array(
			'wp-affiliate-disclosure' => __( 'WP Affiliate Disclosure' , 'wp-affiliate-disclosure' )
		) );
	}
	
	/**
	 * Class Constructor
	 *
	 * @access private
	 */
    function __construct() {

    	// setup variables
		$this->_plugin_path = WPADC_PATH;
		$this->_plugin_url = WPADC_URL;
		$this->_plugin_hook = 'wpadc_';
		$this->_plugin_meta_prefix = '_wpadc_';
		$this->_plugin_options = 'wp-affiliate-disclosure';
		$this->_labels = array();

		// include required files
		add_action( 'init' , array(&$this, 'includes') , 0 );

		// register widget on every tier, so instances placed while Premium was
		// active keep rendering after a downgrade (ENG-8, RP-9, OPEN-9)
		add_action( 'widgets_init', array(&$this, 'register_widgets') );

		// enqueue main css & scripts
		add_action( 'wp_enqueue_scripts', array(&$this, 'register_css') , 49 );

    }

	/**
	 * Enqueue css
	 *
	 * @access public
	 */
	public function register_css() {
		$asset = $this->get_built_asset( 'build/frontend/style', 'assets/css/core.css' );
		wp_enqueue_style('wp-affiliate-disclosure', $this->plugin_url( $asset['path'] ), $asset['dependencies'] , $asset['version'] );
		wp_enqueue_script( 'wpadc-frontend', $this->plugin_url( 'assets/js/frontend.js' ), array(), WPADC_VERSION, true );
	}

	/**
	 * Resolve wp-scripts generated assets while keeping legacy CSS as a source checkout fallback.
	 *
	 * @access private
	 * @param string $build_path Build path without extension.
	 * @param string $fallback_path Legacy CSS path.
	 * @return array
	 */
	private function get_built_asset( $build_path, $fallback_path ) {
		$css_path   = $build_path . '.css';
		$asset_path = $build_path . '.asset.php';
		$asset      = array(
			'path'         => $fallback_path,
			'dependencies' => array(),
			'version'      => WPADC_VERSION,
		);

		if ( file_exists( $this->plugin_path( $css_path ) ) ) {
			$asset['path'] = $css_path;
		}

		if ( file_exists( $this->plugin_path( $asset_path ) ) ) {
			$metadata = include $this->plugin_path( $asset_path );

			if ( is_array( $metadata ) ) {
				$asset['dependencies'] = isset( $metadata['dependencies'] ) && is_array( $metadata['dependencies'] ) ? $metadata['dependencies'] : array();
				$asset['version']      = isset( $metadata['version'] ) ? $metadata['version'] : WPADC_VERSION;
			}
		}

		return $asset;
	}

	/**
	 * Include required files
	 *
	 * @access public
	 */
	public function includes() {

		// Include builder files ( if use builder )
		require_once $this->plugin_path('builder/builder-helpers.php');

		// include all disclosure statement mvc
		require_once $this->plugin_path('includes/disclosure_statement/model.php');
		require_once $this->plugin_path('includes/disclosure_statement/view.php');
		require_once $this->plugin_path('includes/disclosure_statement/controller.php');

		// Include the builder model and controller (rule post type, shortcodes, the_content)
		require_once $this->plugin_path('builder/builder/model.php');
		require_once $this->plugin_path('builder/builder/controller.php');

	}

	/**
	 * Register widgets (every tier, ENG-8)
	 *
	 * @access public
	 */
	public function register_widgets() {
		require_once $this->plugin_path('includes/widgets/widget.php');
	}

	/* END
	------------------------------------------------------------------- */

} // end - class WPAffiliateDisclosure

endif; // end - !class_exists('WPAffiliateDisclosure')
