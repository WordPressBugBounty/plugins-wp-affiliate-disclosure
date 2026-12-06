<?php
/**
 * Remove the plugin's data when it is deleted (security review S17).
 *
 * @package WP_Affiliate_Disclosure
 */

declare(strict_types=1);

namespace WPADC\Compat;

defined( 'ABSPATH' ) || exit;

/**
 * Cleanup run on the Freemius `after_uninstall` action, which the SDK fires
 * from the uninstall hook it registers for the plugin (Plugins > Delete).
 * Registered in includes/freemius.php.
 *
 * The other edition: the SDK itself skips the action while the other edition
 * (free or premium) is active. run() also deletes nothing while the other
 * edition's main plugin file exists under WP_PLUGIN_DIR, active or not
 * (security review R2-F1), so deleting one edition while the other is
 * installed (switching editions, or a manual delete-and-upload update of a
 * premium build) keeps the data. The edition being deleted never counts as
 * "the other one", so a plugin never protects its own data.
 *
 * Deactivation keeps everything; only Delete removes:
 *  - every `wpadc` rule post (any status, trash included) with its meta;
 *  - the per-post override meta on all posts;
 *  - the plugin's user meta for all users (single site only, see below);
 *  - the plugin's options and transients (including the Replace import
 *    backup, which is a full copy of the rules);
 *  - the `wpadc_recount` cron event.
 *
 * Multisite: WordPress runs the uninstall hook once, on the site the plugin
 * is deleted from, so this cleans the current site only. Data of other sites
 * in the network stays. User meta is left alone on multisite: the usermeta
 * table is shared by the whole network, so deleting the plugin's keys would
 * clear the notice dismissals of every site (security review R2-6). Those
 * keys are small per-user flags that nothing reads once the plugin is gone.
 *
 * With a persistent object cache, transients live in the cache, not in the
 * options table: the fixed-name ones are deleted by name, and the import
 * plans (one per user and upload) expire on their own after 15 minutes.
 */
final class Uninstall {

	/** Rule post type. */
	const RULE_POST_TYPE = 'wpadc';

	/** Options the plugin writes (1.x and 2.0). */
	const OPTIONS = array(
		'wpadc_db_version',
		'wpadc_install_type',
		'wpadc_site_style',
		'wpadc_accessible_markup',
		'wpadc_settings',
		'wpadc_start_wizard',
		'wpadc_match_counts',
		'wpadc_data_version',
		'wpadc_optin_prompt',
		'wpadc_fs_skipped',
		'wpadc_upgrade_unranked',
		'wpadc_upgrade_lock',
		'wpadc_import_backup',
		'wpadc_import.lock',
		'wpadc_rule_post_types',
		'widget_wpadc_widget',
	);

	/** Transients with a fixed name. */
	const TRANSIENTS = array(
		'wpadc_custom_css',
		'wpadc_custom_css_v2',
		'wpadc_recount_inline_lock',
	);

	/** User meta keys (all users). */
	const USER_META = array(
		'wpadc_dismissed_notices',
		'wpadc_wp_floor_notice_dismissed',
	);

	/** Per-post override meta keys (all posts). */
	const POST_META = array(
		'_wpadc_disable_for_post',
		'_wpadc_override_text',
		'_wpadc_override_placement',
		'_wpadc_override_preset',
	);

	/** Cron hook of the match-count recount. */
	const CRON_HOOK = 'wpadc_recount';

	/**
	 * Delete the plugin's data on the current site.
	 *
	 * Order matters: deleting rules and meta can bump the count cache (an
	 * option) and schedule a recount, so options and cron go last.
	 *
	 * @return void
	 */
	public static function run(): void {
		global $wpdb;

		if ( self::other_edition_installed() ) {
			return;
		}

		// Rules in every status: get_posts() with "any" skips trash and auto-draft.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rule_ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s", self::RULE_POST_TYPE ) );
		foreach ( $rule_ids as $rule_id ) {
			wp_delete_post( (int) $rule_id, true );
		}

		foreach ( self::POST_META as $key ) {
			delete_metadata( 'post', 0, $key, '', true );
		}

		if ( self::cleans_user_meta() ) {
			foreach ( self::USER_META as $key ) {
				delete_metadata( 'user', 0, $key, '', true );
			}
		}

		foreach ( self::TRANSIENTS as $name ) {
			delete_transient( $name );
		}

		// Every other plugin transient (the import plans `wpadc_import_plan_*`).
		$like_value   = $wpdb->esc_like( '_transient_wpadc_' ) . '%';
		$like_timeout = $wpdb->esc_like( '_transient_timeout_wpadc_' ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $like_value, $like_timeout ) );
		foreach ( $names as $name ) {
			delete_option( $name );
		}

		foreach ( self::OPTIONS as $option ) {
			delete_option( $option );
		}

		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * Whether user meta is deleted: single site only (the usermeta table is
	 * network-wide on multisite).
	 *
	 * @param bool|null $multisite Whether the site is a multisite network; null reads is_multisite() (tests pass it).
	 * @return bool
	 */
	public static function cleans_user_meta( ?bool $multisite = null ): bool {
		return ! ( null === $multisite ? is_multisite() : $multisite );
	}

	/**
	 * Whether the other edition of the plugin (free or premium) is installed:
	 * its main plugin file exists under WP_PLUGIN_DIR, active or not. The
	 * edition being deleted (the one loaded now) is never "the other one".
	 *
	 * @return bool
	 */
	public static function other_edition_installed(): bool {
		if ( ! function_exists( 'wp_affiliate_disclosure_fs' ) || ! defined( 'WP_PLUGIN_DIR' ) ) {
			return false;
		}
		$fs = wp_affiliate_disclosure_fs();
		if ( ! is_object( $fs ) || ! method_exists( $fs, 'get_plugin_basename' ) ) {
			return false;
		}
		$self = (string) $fs->get_plugin_basename();
		foreach ( self::edition_basenames( $fs ) as $basename ) {
			if ( '' === $basename || $basename === $self || false !== strpos( $basename, '..' ) ) {
				continue;
			}
			if ( file_exists( WP_PLUGIN_DIR . '/' . $basename ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The basenames both editions can have, as the SDK knows them: the free
	 * one (the SDK's private `_free_plugin_basename`, the same value its
	 * uninstall hook compares; read through a closure bound to the SDK class,
	 * with the SDK's own derivation as the fallback), premium_plugin_basename(),
	 * and the main file in the free and premium folders (`<slug>/` and
	 * get_premium_slug(), which is what those two give in the shipped builds;
	 * the unbuilt source declares itself premium in the free folder).
	 *
	 * @param object $fs The plugin's Freemius instance.
	 * @return string[]
	 */
	private static function edition_basenames( $fs ): array {
		$self = (string) $fs->get_plugin_basename();
		$free = '';
		try {
			$reader = \Closure::bind(
				static function ( $instance ) {
					return isset( $instance->_free_plugin_basename ) ? (string) $instance->_free_plugin_basename : '';
				},
				null,
				get_class( $fs )
			);
			if ( $reader instanceof \Closure ) {
				$free = (string) $reader( $fs );
			}
		} catch ( \Throwable $e ) {
			$free = '';
		}
		if ( '' === $free ) {
			// As the SDK's constructor sets it.
			$free = str_replace( '-premium/', '/', $self );
		}
		$names = array( $free );
		if ( method_exists( $fs, 'premium_plugin_basename' ) ) {
			$names[] = (string) $fs->premium_plugin_basename();
		}
		$file = basename( $self );
		if ( method_exists( $fs, 'get_slug' ) ) {
			$names[] = $fs->get_slug() . '/' . $file;
		}
		if ( method_exists( $fs, 'get_premium_slug' ) ) {
			$names[] = $fs->get_premium_slug() . '/' . $file;
		}
		return array_values( array_unique( $names ) );
	}
}
