<?php

/**
 * Freemius Init Functions
 *
 * @author 		MojofyWP
 * @package 	includes
 *
 */
defined( 'ABSPATH' ) || exit;
// Create a helper function for easy SDK access.
function wp_affiliate_disclosure_fs() {
    global $wp_affiliate_disclosure_fs;
    if ( !isset( $wp_affiliate_disclosure_fs ) ) {
        // Activate multisite network integration.
        if ( !defined( 'WP_FS__PRODUCT_2803_MULTISITE' ) ) {
            define( 'WP_FS__PRODUCT_2803_MULTISITE', true );
        }
        // Include Freemius SDK.
        require_once WPADC_PATH . '/freemius/start.php';
        $wp_affiliate_disclosure_fs = fs_dynamic_init( array(
            'id'               => '2803',
            'slug'             => 'wp-affiliate-disclosure',
            'type'             => 'plugin',
            'public_key'       => 'pk_edcefd8745b43aea096decf73f8bf',
            'is_premium'       => false,
            'has_addons'       => false,
            'has_paid_plans'   => true,
            'menu'             => array(
                'slug'       => 'wpadc-builder',
                'first-path' => 'admin.php?page=wpadc-builder',
                'contact'    => false,
                'support'    => false,
            ),
            'is_live'          => true,
            'is_org_compliant' => true,
        ) );
    }
    return $wp_affiliate_disclosure_fs;
}

/**
 * No Freemius opt-in screen on activation or on the first visit to the plugin
 * menu (APP-37). Opting in is a choice made later, from the prompt on the
 * rules screen (`POST /wpadc/v1/optin`, which calls the SDK's `opt_in()`).
 *
 * SDK 2.13.5: while the site is neither registered nor anonymous the SDK is in
 * "activation mode" (`is_activation_mode()`), and it then redirects the
 * activation to its connect page and replaces the plugin menu page with it
 * (`override_plugin_menu_with_activation()`, which runs on `admin_menu` at the
 * lowest priority). Calling `skip_connection()` first puts the site in
 * anonymous mode, so the activation redirect goes to the plugin's `first-path`
 * (the Disclosure rules page) and the menu page is ours.
 *
 * This runs once: on the first load of a plugin admin page by an administrator
 * (the flag option below, autoload off), so a later "Opt In" from the Plugins
 * page, which puts the SDK back in activation mode, is not undone. A premium
 * build that still requires a license activation (`require_license_activation`)
 * stays in activation mode after the skip; that is the SDK's license screen.
 */
if ( !function_exists( 'wpadc_fs_skip_first_connection' ) ) {
    function wpadc_fs_skip_first_connection() {
        global $wp_affiliate_disclosure_fs;
        if ( !is_object( $wp_affiliate_disclosure_fs ) || !current_user_can( 'manage_options' ) ) {
            return;
        }
        if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() || is_network_admin() ) {
            return;
        }
        // Plugin pages only: wpadc-builder, wpadc-style, wpadc-tools, wpadc-help (and the legacy wizard URL).
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reads the page slug only.
        $page = ( isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '' );
        if ( 0 !== strpos( $page, 'wpadc-' ) ) {
            return;
        }
        if ( false !== get_option( 'wpadc_fs_skipped', false ) ) {
            return;
        }
        add_option(
            'wpadc_fs_skipped',
            '1',
            '',
            'no'
        );
        if ( method_exists( $wp_affiliate_disclosure_fs, 'is_activation_mode' ) && $wp_affiliate_disclosure_fs->is_activation_mode() ) {
            $wp_affiliate_disclosure_fs->skip_connection();
        }
    }

}
// Before the SDK adds its menu and its activation redirect (admin_menu at the lowest priority, admin_init).
add_action( 'admin_menu', 'wpadc_fs_skip_first_connection', 1 );
if ( !function_exists( 'wpadc_fs_is_submenu_visible' ) ) {
    /**
     * Below the WordPress floor the plugin menu is one item with no submenu, so the
     * SDK adds none of its own (Account, Upgrade, ...; FLR-5). Read when the menu
     * is built, at `admin_menu`.
     *
     * @param bool   $is_visible Whether the SDK shows the item.
     * @param string $menu_id    The SDK's item id (`account`, `pricing`, ...).
     * @return bool
     */
    function wpadc_fs_is_submenu_visible(  $is_visible, $menu_id  ) {
        if ( class_exists( '\\WPADC\\Compat\\VersionGate' ) && !\WPADC\Compat\VersionGate::is_supported() ) {
            return false;
        }
        return $is_visible;
    }

}
// Init Freemius.
wp_affiliate_disclosure_fs();
wp_affiliate_disclosure_fs()->add_filter(
    'is_submenu_visible',
    'wpadc_fs_is_submenu_visible',
    10,
    2
);
// The SDK owns the plugin's uninstall hook; Delete removes the plugin's data (S17).
wp_affiliate_disclosure_fs()->add_action( 'after_uninstall', array('WPADC\\Compat\\Uninstall', 'run') );
// Signal that SDK was initiated.
do_action( 'wp_affiliate_disclosure_fs_loaded' );