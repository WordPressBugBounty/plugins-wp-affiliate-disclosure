<?php
declare(strict_types=1);
namespace WPADC\Tools;

use WP_Error;

/**
 * Single-slot backup taken before every Replace import (not autoloaded).
 */
final class BackupStore {

    const OPTION_KEY = 'wpadc_import_backup';

    /**
     * Store a payload. Returns false when the option could not be written.
     */
    public function backup( array $payload ): bool {
        $backup = [
            'created_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
            'timestamp'  => time(),
            'payload'    => $payload,
        ];
        if ( update_option( self::OPTION_KEY, $backup, false ) ) {
            return true;
        }
        // update_option() also returns false when the value is unchanged.
        return get_option( self::OPTION_KEY ) === $backup;
    }

    public function get_latest_backup(): ?array {
        $backup = get_option( self::OPTION_KEY );
        return is_array( $backup ) && isset( $backup['payload'] ) && is_array( $backup['payload'] ) ? $backup : null;
    }

    /**
     * { created_at, download_url } of the stored backup, or null.
     */
    public function describe(): ?array {
        $backup = $this->get_latest_backup();
        if ( ! $backup ) {
            return null;
        }
        return [
            'created_at'   => (string) ( $backup['created_at'] ?? gmdate( 'Y-m-d\TH:i:s\Z', (int) ( $backup['timestamp'] ?? time() ) ) ),
            'download_url' => rest_url( ToolsController::NAMESPACE . '/import/backup' ),
        ];
    }

    /**
     * Send the backup as a download and exit, or return a 404 WP_Error.
     *
     * @return WP_Error|void
     */
    public function download_backup() {
        $backup = $this->get_latest_backup();
        if ( ! $backup ) {
            return new WP_Error( 'wpadc_import_no_backup', __( 'No backup found.', 'wp-affiliate-disclosure' ), [ 'status' => 404 ] );
        }
        Exporter::send_file( Exporter::encode( $backup['payload'] ), Exporter::filename( 'wpadc-backup' ) );
    }
}
