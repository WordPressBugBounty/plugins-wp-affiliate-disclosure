<?php
/**
 * Builder Helper Functions
 *
 * @author 		MojofyWP
 * @package 	builder
 *
 */

defined( 'ABSPATH' ) || exit;

/* ------------------------------------------------------------------------------- */

if ( ! function_exists('wpadcb_sample_func') ) :
/**
 * Sample
 *
 * @return string
 */
function wpadcb_sample_func() {
	
	return apply_filters( 'wpadcb_sample_func' , ( !empty( $output ) ? $output : '' ) );
}
endif;

/* ------------------------------------------------------------------------------- */

if ( ! function_exists('wpadcb_default_meta') ) :
/**
 * Lists of default meta value for affiliate disclosure rule
 *
 * @return array
 */
function wpadcb_default_meta() {

	$values = array(
		'disclosure_statement' => esc_html__( 'This post contains affiliate links.', 'wp-affiliate-disclosure' ),
		'statement_position' => 'before-content,after-content',
		'post_type' => 'post',
		'condition' => 'none',
		'ids' => '',
		'taxonomies' => '',
		'advanced_filter' => 'none',
		'exclude_taxonomies' => '',
		'excludes_ids' => '',
		'priority' => 1,
		// v1.4 — styling meta
		'customize_appearance' => 0,
		'style_preset' => '',
		'style_bg_color' => '',
		'style_text_color' => '',
		'style_border_color' => '',
		'style_border_style' => '',
		'style_border_width' => 0,
		'style_border_radius' => 0,
		'style_padding_y' => 0,
		'style_padding_x' => 0,
		'style_margin_y' => 0,
		'style_margin_x' => 0,
		// v1.4 — template meta
		'template_id' => '',
		'template_variant' => '',
		// v1.5 — after-paragraph parent selector
		'content_parent_selector' => '.entry-content',
	);

	return apply_filters( 'wpadcb_default_meta' , $values );
}
endif;

/* ------------------------------------------------------------------------------- */

if ( ! function_exists('wpadcb_default_meta_v2') ) :
/**
 * Read defaults for the 2.0 rule meta (ENG-11, ENG-12): `label` and
 * `style_mode`. Kept apart from wpadcb_default_meta() on purpose: that list is
 * what the legacy builder saves, the export maps and the importer writes, and
 * a rule without these two rows must stay a rule without them (a missing
 * `_wpadc_style_mode` is `own`; a missing label reads as the default).
 *
 * @return array
 */
function wpadcb_default_meta_v2() {

	$values = array(
		'label'      => esc_html__( 'Affiliate disclosure', 'wp-affiliate-disclosure' ),
		'style_mode' => 'own',
	);

	return apply_filters( 'wpadcb_default_meta_v2' , $values );
}
endif;

/* ------------------------------------------------------------------------------- */

if ( ! function_exists('wpadcb_sanitize_meta_values') ) :
/**
 * Sanitize an array of rule meta values (v1.4 styling + template fields).
 *
 * Applies caps and color sanitization. Unknown keys pass through untouched
 * to preserve existing behavior for v1.3 fields.
 *
 * @param array $values Raw values keyed by meta name (without prefix).
 * @return array Sanitized values.
 */
function wpadcb_sanitize_meta_values( $values ) {
	if ( ! is_array( $values ) ) {
		return $values;
	}

	$presets        = array( 'minimal', 'boxed', 'banner', 'inline', 'match', 'custom', '' );
	$border_styles  = array( 'solid', 'dashed', 'dotted', 'none', '' );
	$template_ids   = array( 'amazon', 'ftc', '' );
	$template_vars  = array( 'short', 'long', '' );

	if ( isset( $values['style_preset'] ) ) {
		$preset = sanitize_key( $values['style_preset'] );
		$values['style_preset'] = in_array( $preset, $presets, true ) ? $preset : '';
	}
	if ( isset( $values['style_bg_color'] ) ) {
		$values['style_bg_color'] = wpadc_sanitize_color( $values['style_bg_color'] );
	}
	// Trimmed first: sanitize_hex_color() ends its pattern with `$`, which
	// accepts a trailing newline, so `#fff\n` would be stored as is (security review S8).
	if ( isset( $values['style_text_color'] ) ) {
		$hex = is_string( $values['style_text_color'] ) ? sanitize_hex_color( trim( $values['style_text_color'] ) ) : null;
		$values['style_text_color'] = is_string( $hex ) ? $hex : '';
	}
	if ( isset( $values['style_border_color'] ) ) {
		$hex = is_string( $values['style_border_color'] ) ? sanitize_hex_color( trim( $values['style_border_color'] ) ) : null;
		$values['style_border_color'] = is_string( $hex ) ? $hex : '';
	}
	if ( isset( $values['style_border_style'] ) ) {
		$style = sanitize_key( $values['style_border_style'] );
		$values['style_border_style'] = in_array( $style, $border_styles, true ) ? $style : '';
	}
	if ( isset( $values['style_border_width'] ) ) {
		$values['style_border_width'] = wpadc_clamp_int( $values['style_border_width'], 0, 10 );
	}
	if ( isset( $values['style_border_radius'] ) ) {
		$values['style_border_radius'] = wpadc_clamp_int( $values['style_border_radius'], 0, 50 );
	}
	foreach ( array( 'style_padding_y', 'style_padding_x', 'style_margin_y', 'style_margin_x' ) as $key ) {
		if ( isset( $values[ $key ] ) ) {
			$values[ $key ] = wpadc_clamp_int( $values[ $key ], 0, 60 );
		}
	}
	if ( isset( $values['template_id'] ) ) {
		$tid = sanitize_key( $values['template_id'] );
		$values['template_id'] = in_array( $tid, $template_ids, true ) ? $tid : '';
	}
	if ( isset( $values['template_variant'] ) ) {
		$tv = sanitize_key( $values['template_variant'] );
		$values['template_variant'] = in_array( $tv, $template_vars, true ) ? $tv : '';
	}
	if ( isset( $values['content_parent_selector'] ) ) {
		$values['content_parent_selector'] = sanitize_text_field( $values['content_parent_selector'] );
	}

	return apply_filters( 'wpadcb_sanitize_meta_values', $values );
}
endif;

/* ------------------------------------------------------------------------------- */

if ( ! function_exists('wpadcb_selectable_meta') ) :
/**
 * Retrieve a list of selectables in meta settings
 *
 * @return array
 */
function wpadcb_selectable_meta() {

	$selectables = array(
			'post_type',
			'condition',
			'advanced_filter'
		);
	
	return apply_filters( 'wpadcb_selectable_meta' , $selectables );
}
endif;

/* ------------------------------------------------------------------------------- */

if ( ! function_exists('wpadcb_checkbox_meta') ) :
/**
 * Retrieve a list of checkboxes in meta settings
 *
 * @return array
 */
function wpadcb_checkbox_meta() {

	$checkboxes = array(
		'show_sample',
		'customize_appearance',
	);
	
	return apply_filters( 'wpadcb_checkbox_meta' , $checkboxes );
}
endif;

/* ------------------------------------------------------------------------------- */

if ( ! function_exists('wpadcb_numbers_meta') ) :
/**
 * Retrieve a list of numbers in meta settings
 *
 * @return array
 */
function wpadcb_numbers_meta() {

	$numbers = array(
			'show_sample',
		);
	
	return apply_filters( 'wpadcb_numbers_meta' , $numbers );
}
endif;

/* ------------------------------------------------------------------------------- */

if ( ! function_exists('wpadcb_get_meta') ) :
/**
 * Get meta value
 *
 * @param array $args = array (
 * 		@type int id - post ID
 * 		@type string key - meta key
 * 		@type mixed default - default value
 * 		@type bool single - whether to return only single result
 * 		@type string prefix - meta key prefix
 * )
 * @return mixed
 */
function wpadcb_get_meta( $args = array() ) {

	$defaults = array(
		'id' => null, 
		'key' => null,
		'default' => '',
		'single' => true,
		'prefix' => wpadc()->plugin_meta_prefix(),
		'esc' => null,
	);

	$instance = wp_parse_args( $args, $defaults );
	$id       = $instance['id'];
	$key      = $instance['key'];
	$default  = $instance['default'];
	$single   = $instance['single'];
	$prefix   = $instance['prefix'];
	$esc      = $instance['esc'];

	if ( is_null( $id ) || is_null( $key ) )
		return;

	$value = get_post_meta( $id , $prefix . $key , $single );

	if ( isset( $value ) )
		$return = $value;
	else
		$return = $default;

	if ( !is_null( $esc ) ) {
		if ( $esc == 'attr' )
			$return = esc_attr( $return ); 
		elseif ( $esc == 'url' )
			$return = esc_url( $return ); 
	}

	return apply_filters( 'wpadcb_get_meta' , $return , $instance );
}
endif;

/* ------------------------------------------------------------------------------- */

if ( ! function_exists('wpadcb_start_wizard_default_data') ) :
/**
 * Get start wizard default data
 *
 * @return string
 */
function wpadcb_start_wizard_default_data() {
	return apply_filters( 'wpadcb_start_wizard_default_data' , array(
		'current_step' => 1,
		'wizard_status' => 'start',
		'rule_name' => esc_html__( 'Affiliate Disclosure Statement', 'wp-affiliate-disclosure' ),
		'disclosure_statement' => esc_html__( 'This post contains affiliate links.', 'wp-affiliate-disclosure' ),
		'statement_position' => 'before-content',
		'post_type' => 'post',
		'condition' => 'none',
		'ids' => '',
		'taxonomies' => '',
		'advanced_filter' => 'none',
		'priority' => 1
	) );
}
endif;
	
/* ------------------------------------------------------------------------------- */
