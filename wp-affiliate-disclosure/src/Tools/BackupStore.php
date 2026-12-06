<?php
declare(strict_types=1);
namespace WPADC\Tools;

defined( 'ABSPATH' ) || exit;

use WP_Error;
use WPADC\Compat\Tier;

/**
 * Single-slot backup (option `wpadc_import_backup`, not autoloaded, TL-17),
 * written before every Replace import and swapped by Restore (TL-18). The
 * payload is a 1.1 export document with `"backup": true`: the rules with
 * their IDs and statuses, `site_style` and `accessible_markup`.
 *
 * Stored shape: `{ created_at, timestamp, payload }`.
 */
final class BackupStore {

    const OPTION_KEY = 'wpadc_import_backup';

    /**
     * The site's current rules and settings as a backup payload (unfiltered).
     */
    public static function snapshot(): array {
        $payload           = ( new Exporter() )->build_payload( false );
        $payload['backup'] = true;
        return $payload;
    }

    /**
     * Store a payload. Returns false when the option could not be written.
     */
    public function backup( array $payload ): bool {
        $payload['backup'] = true;
        $backup            = [
            'created_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
            'timestamp'  => time(),
            'payload'    => $payload,
        ];
        return $this->write( $backup );
    }

    /**
     * Write a stored backup as is (used to put the old one back when a
     * Restore fails).
     */
    public function write( array $backup ): bool {
        if ( update_option( self::OPTION_KEY, $backup, false ) ) {
            return true;
        }
        // update_option() also returns false when the value is unchanged.
        return get_option( self::OPTION_KEY ) === $backup;
    }

    /**
     * The stored backup, or null. A bare export document (as some 1.5
     * installs stored it) is read as the payload of an undated backup.
     */
    public function get_latest_backup(): ?array {
        $backup = get_option( self::OPTION_KEY );
        if ( ! is_array( $backup ) ) {
            return null;
        }
        if ( isset( $backup['payload'] ) && is_array( $backup['payload'] ) ) {
            return $backup;
        }
        if ( isset( $backup['format'] ) ) {
            $stamp = isset( $backup['exported_at'] ) && is_string( $backup['exported_at'] ) ? strtotime( $backup['exported_at'] ) : false;
            return [
                'created_at' => false !== $stamp ? gmdate( 'Y-m-d\TH:i:s\Z', (int) $stamp ) : '',
                'timestamp'  => false !== $stamp ? (int) $stamp : 0,
                'payload'    => $backup,
            ];
        }
        return null;
    }

    /**
     * Unix time of a stored backup (0 when unknown).
     */
    public static function timestamp( array $backup ): int {
        if ( isset( $backup['timestamp'] ) && (int) $backup['timestamp'] > 0 ) {
            return (int) $backup['timestamp'];
        }
        $stamp = isset( $backup['created_at'] ) && is_string( $backup['created_at'] ) && '' !== $backup['created_at'] ? strtotime( $backup['created_at'] ) : false;
        return false !== $stamp ? (int) $stamp : 0;
    }

    /**
     * "<D Mon YYYY, HH:MM>" in the site time zone (TL-16), '' when undated.
     */
    public static function date_label( array $backup ): string {
        $stamp = self::timestamp( $backup );
        if ( $stamp <= 0 ) {
            return '';
        }
        $label = wp_date( 'j M Y, H:i', $stamp );
        return is_string( $label ) ? $label : '';
    }

    /**
     * Rules held by a backup payload (each an array).
     */
    public static function rules( array $backup ): array {
        $rules = $backup['payload']['data']['rules'] ?? [];
        return is_array( $rules ) ? array_values( array_filter( $rules, 'is_array' ) ) : [];
    }

    /**
     * { created_at, download_url, rule_count } of the stored backup, or null.
     */
    public function describe(): ?array {
        $backup = $this->get_latest_backup();
        if ( ! $backup ) {
            return null;
        }
        return [
            'created_at'   => (string) ( $backup['created_at'] ?? '' ),
            'rule_count'   => count( self::rules( $backup ) ),
            'download_url' => rest_url( ToolsController::NAMESPACE . '/import/backup' ),
        ];
    }

    /**
     * `GET /import/backup?meta=1` (TL-25): { exists, created_at,
     * created_at_label, rule_count, names, premium_settings }.
     * `premium_settings` is true when a rule in the backup uses a Premium
     * setting or the backup holds more rules than the free plan allows
     * (the CF-8 free-site note).
     */
    public function meta(): array {
        $backup = $this->get_latest_backup();
        if ( ! $backup ) {
            return [
                'exists'           => false,
                'created_at'       => null,
                'created_at_label' => '',
                'rule_count'       => 0,
                'names'            => [],
                'premium_settings' => false,
            ];
        }
        $rules   = self::rules( $backup );
        $names   = [];
        $premium = count( $rules ) > Tier::FREE_RULE_LIMIT;
        foreach ( $rules as $rule ) {
            $names[] = isset( $rule['name'] ) && is_scalar( $rule['name'] ) ? (string) $rule['name'] : '';
            if ( self::uses_premium( $rule ) ) {
                $premium = true;
            }
        }
        return [
            'exists'           => true,
            'created_at'       => '' !== (string) ( $backup['created_at'] ?? '' ) ? (string) $backup['created_at'] : null,
            'created_at_label' => self::date_label( $backup ),
            'rule_count'       => count( $rules ),
            'names'            => $names,
            'premium_settings' => $premium,
        ];
    }

    /**
     * Whether an export rule object uses a Premium-only setting.
     */
    private static function uses_premium( array $rule ): bool {
        foreach ( (array) ( $rule['placement'] ?? [] ) as $placement ) {
            if ( Tier::is_premium_placement( $placement ) ) {
                return true;
            }
        }
        if ( count( (array) ( $rule['conditions']['post_types'] ?? [] ) ) > 1 ) {
            return true;
        }
        $exclude = (string) ( $rule['conditions']['exclude'] ?? 'none' );
        return '' !== $exclude && 'none' !== $exclude;
    }

    /**
     * The backup as a 1.1 export document, or a 404 WP_Error.
     *
     * @return array|WP_Error
     */
    public function document() {
        $backup = $this->get_latest_backup();
        if ( ! $backup ) {
            return self::no_backup_error();
        }
        $payload           = $backup['payload'];
        $payload['backup'] = true;
        return $payload;
    }

    /**
     * 404 `wpadc_no_backup` (TL-26).
     */
    public static function no_backup_error(): WP_Error {
        return new WP_Error( 'wpadc_no_backup', __( 'There is no backup to restore.', 'wp-affiliate-disclosure' ), [ 'status' => 404 ] );
    }
}
