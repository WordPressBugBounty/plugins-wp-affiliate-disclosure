<?php
/**
 * The one admin page below the WordPress floor (FLR-5, FLR-7, FLR-8).
 *
 * @package WP_Affiliate_Disclosure
 */

declare(strict_types=1);

namespace WPADC\Admin;

defined( 'ABSPATH' ) || exit;

use WPADC\Compat\VersionGate;

/**
 * Below WPADC_MIN_WP the plugin menu is one top-level item with no submenu.
 * Its page says to update WordPress and how many rules are Live. It is
 * server-rendered with WordPress core admin styles only: no plugin script, no
 * plugin stylesheet, no remote request (FLR-8).
 *
 * Registered only below the floor (see Plugin::init()).
 */
final class FloorPage {

	const SLUG = 'wpadc-builder';

	/**
	 * Plugin pages that redirect to the floor page (FLR-7). `wpadc-builder`
	 * redirects only with a `view` argument.
	 *
	 * @var string[]
	 */
	const REDIRECTED = array( 'wpadc-style', 'wpadc-tools', 'wpadc-help', 'wpadc-start-wizard' );

	/**
	 * Hook the menu and the redirects.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_page' ), 15 );
		add_action( 'admin_init', array( $this, 'maybe_redirect' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'dequeue_sdk_assets' ), 100 );
		// WordPress denies an unregistered page before admin_init runs; catch it there too.
		add_action( 'admin_page_access_denied', array( $this, 'maybe_redirect' ) );
	}

	/**
	 * The Freemius SDK prints one stylesheet on every admin screen of a free
	 * site (it colours the Upgrade menu item, which is hidden below the floor).
	 * The plugin loads no stylesheet below the floor (FLR-8).
	 */
	public function dequeue_sdk_assets(): void {
		wp_dequeue_style( 'fs_common' );
	}

	/**
	 * One top-level item, no submenu items (FLR-5).
	 */
	public function add_page(): void {
		$title = __( 'WP Affiliate Disclosure', 'wp-affiliate-disclosure' );
		add_menu_page( $title, $title, 'manage_options', self::SLUG, array( $this, 'render' ), 'dashicons-format-aside' );
	}

	/**
	 * The number of Live (published) rules.
	 */
	public static function live_count(): int {
		$counts = wp_count_posts( 'wpadc' );
		return ( is_object( $counts ) && isset( $counts->publish ) ) ? (int) $counts->publish : 0;
	}

	/**
	 * Print the page: heading, warning box, update action, Live count (FLR-5).
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'wp-affiliate-disclosure' ), 403 );
		}

		$live = self::live_count();

		echo '<div class="wrap wpadc-floor-page">';
		echo '<h1>' . esc_html__( 'WP Affiliate Disclosure', 'wp-affiliate-disclosure' ) . '</h1>';
		echo '<div class="notice notice-warning inline">';
		echo '<p><strong>' . esc_html(
			sprintf(
				/* translators: %s: minimum WordPress version */
				__( 'Update WordPress to %s to manage disclosure rules', 'wp-affiliate-disclosure' ),
				WPADC_MIN_WP
			)
		) . '</strong></p>';
		echo '<p>' . esc_html(
			sprintf(
				/* translators: 1: minimum WordPress version, 2: running WordPress version */
				__( 'Your disclosures still show on your site. To add or change disclosure rules, and to use the disclosure block, the post sidebar and Tools, update WordPress to %1$s or later. This site runs WordPress %2$s.', 'wp-affiliate-disclosure' ),
				WPADC_MIN_WP,
				VersionGate::running_version()
			)
		) . '</p>';
		if ( current_user_can( 'update_core' ) ) {
			echo '<p><a class="button button-primary" href="' . esc_url( admin_url( 'update-core.php' ) ) . '">' . esc_html__( 'Update WordPress', 'wp-affiliate-disclosure' ) . '</a></p>';
		} else {
			echo '<p>' . esc_html__( 'Ask your site administrator to update WordPress.', 'wp-affiliate-disclosure' ) . '</p>';
		}
		echo '</div>';
		echo '<p>' . esc_html(
			sprintf(
				/* translators: %d: number of Live disclosure rules */
				_n( '%d disclosure rule is Live.', '%d disclosure rules are Live.', $live, 'wp-affiliate-disclosure' ),
				$live
			)
		) . '</p>';
		echo '</div>';
	}

	/**
	 * Redirect (302) the other plugin pages to this one (FLR-7).
	 */
	public function maybe_redirect(): void {
		if ( ! is_admin() || ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Reads the page slug and view only.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$view = isset( $_GET['view'] );
		// phpcs:enable
		$redirect = in_array( $page, self::REDIRECTED, true ) || ( self::SLUG === $page && $view );
		if ( ! $redirect || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG ), 302 );
		exit;
	}
}
