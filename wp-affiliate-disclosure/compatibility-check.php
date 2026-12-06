<?php
/**
 * Compatibility checks for WP Affiliate Disclosure.
 *
 * This file must remain compatible with PHP 5.6 so older hosts can fail
 * gracefully before any PHP 7.4+ source files are loaded.
 *
 * @package WP_Affiliate_Disclosure
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * Single source of truth for the minimum PHP and WordPress versions.
 *
 * The plugin header ("Requires at least", "Requires PHP") and README.txt cannot
 * read PHP constants, so they are kept equal by hand; VersionGateTest and
 * `scripts/pack.sh --verify` fail when they drift.
 *
 * Below WPADC_MIN_PHP nothing else loads (see below). Below WPADC_MIN_WP the
 * v1.4 core keeps running and only the v1.5 additions are skipped, which is
 * handled by \WPADC\Compat\VersionGate, not here.
 */
if ( ! defined( 'WPADC_MIN_PHP' ) ) {
	define( 'WPADC_MIN_PHP', '7.4' );
}
if ( ! defined( 'WPADC_MIN_WP' ) ) {
	define( 'WPADC_MIN_WP', '6.6' );
}

if ( ! function_exists( 'wp_affiliate_disclosure_check_requirements' ) ) :
/**
 * Check whether the current environment can run this plugin version.
 *
 * Checks PHP only. A WordPress version below WPADC_MIN_WP is not a failure:
 * the v1.4 core keeps running and VersionGate skips the v1.5 additions.
 *
 * @return bool
 */
function wp_affiliate_disclosure_check_requirements() {
	$php_min     = WPADC_MIN_PHP;
	$plugin_name = 'WP Affiliate Disclosure';
	$errors      = array();

	if ( version_compare( PHP_VERSION, $php_min, '<' ) ) {
		$errors[] = sprintf(
			'%1$s requires PHP %2$s or higher. You are running PHP %3$s.',
			$plugin_name,
			$php_min,
			PHP_VERSION
		);
	}

	if ( ! empty( $errors ) ) {
		wp_affiliate_disclosure_store_compatibility_errors( $errors );
		return false;
	}

	return true;
}
endif;

if ( ! function_exists( 'wp_affiliate_disclosure_store_compatibility_errors' ) ) :
/**
 * Store errors and register deferred admin feedback.
 *
 * @param array $errors Requirement error messages.
 */
function wp_affiliate_disclosure_store_compatibility_errors( $errors ) {
	$GLOBALS['wp_affiliate_disclosure_compatibility_errors'] = $errors;

	add_action( 'admin_notices', 'wp_affiliate_disclosure_compatibility_notice' );
	add_action( 'admin_init', 'wp_affiliate_disclosure_compatibility_deactivate' );
}
endif;

if ( ! function_exists( 'wp_affiliate_disclosure_compatibility_notice' ) ) :
/**
 * Display requirement errors in wp-admin.
 */
function wp_affiliate_disclosure_compatibility_notice() {
	if ( empty( $GLOBALS['wp_affiliate_disclosure_compatibility_errors'] ) ) {
		return;
	}

	$errors = $GLOBALS['wp_affiliate_disclosure_compatibility_errors'];
	?>
	<div class="notice notice-error">
		<p><strong><?php esc_html_e( 'WP Affiliate Disclosure - Requirements Not Met', 'wp-affiliate-disclosure' ); ?></strong></p>
		<ul style="list-style: disc; padding-left: 20px;">
			<?php foreach ( $errors as $error ) : ?>
				<li><?php echo esc_html( $error ); ?></li>
			<?php endforeach; ?>
		</ul>
		<p><?php esc_html_e( 'The plugin has been deactivated. Your previous version\'s settings are kept. Please update your environment and reactivate WP Affiliate Disclosure.', 'wp-affiliate-disclosure' ); ?></p>
	</div>
	<?php
}
endif;

if ( ! function_exists( 'wp_affiliate_disclosure_compatibility_deactivate' ) ) :
/**
 * Deactivate the plugin after a failed compatibility check.
 *
 * Only for a user who can deactivate plugins, on a normal admin page load:
 * `admin_init` also fires for anonymous `admin-post.php` and `admin-ajax.php`
 * requests, where nobody would see the notice explaining the deactivation.
 */
function wp_affiliate_disclosure_compatibility_deactivate() {
	if ( empty( $GLOBALS['wp_affiliate_disclosure_compatibility_errors'] ) ) {
		return;
	}

	if ( ! current_user_can( 'activate_plugins' ) || ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) ) {
		return;
	}

	if ( ! function_exists( 'is_plugin_active' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}

	$plugin_file = plugin_basename( __FILE__ );
	$plugin_file = str_replace( 'compatibility-check.php', 'functions.php', $plugin_file );

	if ( is_plugin_active( $plugin_file ) ) {
		deactivate_plugins( $plugin_file );

		if ( isset( $_GET['activate'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			unset( $_GET['activate'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}
	}
}
endif;
