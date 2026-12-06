<?php
/**
 * Builder Model Class
 *
 * @author 		MojofyWP
 * @package 	builder/builder
 * 
 */

defined( 'ABSPATH' ) || exit;

if ( !class_exists('WPADC_Builder_Model') ) :

class WPADC_Builder_Model {

	/**
	 * Hook prefix
	 *
	 * @access private
	 * @var string
	 */
	private $_hook_prefix = null;

	/**
	 * Class Constructor
	 *
	 * @access private
	 */
    function __construct() {
		
		// setup variables
		$this->_hook_prefix = wpadc()->plugin_hook() . 'builder/model/';
		
    }

	/**
	 * Register post type
	 *
	 * @access public
	 */
	public function register_wpadc() {

		register_post_type( 'wpadc' , apply_filters( wpadc()->plugin_hook() . 'register_wpadc', array(
			'labels'             => array(
				'name'               => __( 'Affiliate Disclosure', 'wp-affiliate-disclosure' ),
				'singular_name'      => __( 'Affiliate Disclosure', 'wp-affiliate-disclosure' ),
				'menu_name'          => __( 'Affiliate Disclosure', 'wp-affiliate-disclosure' ),
				'all_items'          => __( 'Affiliate Disclosure', 'wp-affiliate-disclosure' ),
				'add_new'            => __( 'Add New Affiliate Disclosure', 'wp-affiliate-disclosure' ),
				'add_new_item'       => __( 'Add New Affiliate Disclosure', 'wp-affiliate-disclosure' ),
				'edit_item'          => __( 'Edit Affiliate Disclosure', 'wp-affiliate-disclosure' ),
				'edit'               => __( 'Edit', 'wp-affiliate-disclosure' ),
				'new_item'           => __( 'New Affiliate Disclosure', 'wp-affiliate-disclosure' ),
				'view_item'          => __( 'View Affiliate Disclosure', 'wp-affiliate-disclosure' ),
				'search_items'       => __( 'Search Affiliate Disclosure', 'wp-affiliate-disclosure' ),
				'not_found'          => __( 'No Affiliate Disclosure Found', 'wp-affiliate-disclosure' ),
				'not_found_in_trash' => __( 'No Affiliate Disclosure found in Trash', 'wp-affiliate-disclosure' ),
				'view'               => __( 'View Affiliate Disclosure', 'wp-affiliate-disclosure' )
			),
			'public'             => false,
			'show_ui'            => false,
			// Rules are admin-only on every core path (XML-RPC, edit.php bulk
			// actions, current_user_can on a rule ID): every capability maps
			// to manage_options, and map_meta_cap is off so the meta caps
			// edit_post / read_post / delete_post resolve to it directly.
			'capability_type'    => 'post',
			'capabilities'       => array(
				'edit_post'              => 'manage_options',
				'read_post'              => 'manage_options',
				'delete_post'            => 'manage_options',
				'edit_posts'             => 'manage_options',
				'edit_others_posts'      => 'manage_options',
				'edit_private_posts'     => 'manage_options',
				'edit_published_posts'   => 'manage_options',
				'publish_posts'          => 'manage_options',
				'read_private_posts'     => 'manage_options',
				'delete_posts'           => 'manage_options',
				'delete_others_posts'    => 'manage_options',
				'delete_private_posts'   => 'manage_options',
				'delete_published_posts' => 'manage_options',
				'create_posts'           => 'manage_options',
				'read'                   => 'manage_options',
			),
			'map_meta_cap'       => false,
			'hierarchical' => false,
			'rewrite' => false,
			'supports' => array( 'title' ), 
			'query_var' => false,
			'can_export' => true,
			'show_in_nav_menus' => false
		) ) );
		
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

} // end - class WPADC_Builder_Model

endif; // end - !class_exists('WPADC_Builder_Model')