<?php
declare(strict_types=1);
namespace WPADC\Tools;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * REST endpoints for import/export (fix 05.5–05.7).
 *
 *   GET  /wpadc/v1/export            download the export file
 *   POST /wpadc/v1/import/validate   multipart file + mode → { token, expires_in, mode, summary }
 *   POST /wpadc/v1/import/commit     { token, confirm_replace? } → ImportResult
 *   GET  /wpadc/v1/import/backup     download the last Replace backup
 *
 * Every failure is a WP_Error with an HTTP status.
 */
final class ToolsController {

    const NAMESPACE = 'wpadc/v1';

    /** Size limit filter default: 2 MB. */
    const DEFAULT_SIZE_LIMIT = 2 * MB_IN_BYTES;

    /** Plan transient prefix; the full name is "{prefix}{user_id}_{token}". */
    const PLAN_PREFIX = 'wpadc_import_plan_';

    /** Plan lifetime in seconds (15 minutes). */
    const PLAN_TTL = 900;

    public function register_routes(): void {
        register_rest_route( self::NAMESPACE, '/export', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [ $this, 'export' ],
            'permission_callback' => [ $this, 'admin_permission' ],
        ] );

        register_rest_route( self::NAMESPACE, '/import/validate', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [ $this, 'import_validate' ],
            'permission_callback' => [ $this, 'admin_permission' ],
            'args'                => [
                'mode' => [
                    'type'     => 'string',
                    'enum'     => [ 'merge', 'replace' ],
                    'required' => true,
                ],
            ],
        ] );

        register_rest_route( self::NAMESPACE, '/import/commit', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [ $this, 'import_commit' ],
            'permission_callback' => [ $this, 'admin_permission' ],
            'args'                => [
                'token'           => [
                    'type'     => 'string',
                    'pattern'  => '^[A-Za-z0-9]{32}$',
                    'required' => true,
                ],
                'confirm_replace' => [
                    'type'    => 'boolean',
                    'default' => false,
                ],
            ],
        ] );

        register_rest_route( self::NAMESPACE, '/import/backup', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [ $this, 'download_backup' ],
            'permission_callback' => [ $this, 'admin_permission' ],
        ] );
    }

    public function admin_permission(): bool {
        return current_user_can( 'manage_options' );
    }

    /**
     * Sends the file and exits; returns a WP_Error only when the payload is invalid.
     *
     * @return WP_Error|void
     */
    public function export( WP_REST_Request $request ) {
        return ( new Exporter() )->send_download();
    }

    /**
     * @return WP_REST_Response|WP_Error
     */
    public function import_validate( WP_REST_Request $request ) {
        $json = $this->read_upload( $request->get_file_params() );
        if ( is_wp_error( $json ) ) {
            return $json;
        }

        $mode = (string) $request['mode'];
        try {
            $plan = ( new Importer() )->validate( $json, $mode );
        } catch ( ImportException $e ) {
            return $e->to_wp_error();
        }

        $user_id = get_current_user_id();
        $token   = wp_generate_password( 32, false, false );
        set_transient(
            self::plan_key( $user_id, $token ),
            [
                'user_id'     => $user_id,
                'mode'        => $plan->mode,
                'plan'        => $plan->to_array(),
                'fingerprint' => ( new Importer() )->fingerprint(),
                'created'     => time(),
            ],
            self::PLAN_TTL
        );

        return new WP_REST_Response( [
            'token'      => $token,
            'expires_in' => self::PLAN_TTL,
            'mode'       => $plan->mode,
            'summary'    => $plan->to_summary(),
        ], 200 );
    }

    /**
     * Check the upload and return its contents.
     *
     * @param array $files $request->get_file_params().
     * @return string|WP_Error
     */
    private function read_upload( array $files ) {
        $file = $files['file'] ?? null;
        if ( ! is_array( $file ) ) {
            return new WP_Error( 'wpadc_import_no_file', __( 'No file uploaded.', 'wp-affiliate-disclosure' ), [ 'status' => 400 ] );
        }

        $limit = (int) apply_filters( 'wpadc_import_size_limit', self::DEFAULT_SIZE_LIMIT );
        /* translators: %s: human-readable size limit */
        $too_large = sprintf( __( 'File too large. The maximum size is %s.', 'wp-affiliate-disclosure' ), size_format( $limit ) );

        $error = isset( $file['error'] ) ? (int) $file['error'] : UPLOAD_ERR_OK;
        if ( UPLOAD_ERR_INI_SIZE === $error || UPLOAD_ERR_FORM_SIZE === $error ) {
            return new WP_Error( 'wpadc_import_too_large', $too_large, [ 'status' => 413 ] );
        }
        if ( UPLOAD_ERR_NO_FILE === $error || ( UPLOAD_ERR_OK === $error && empty( $file['tmp_name'] ) ) ) {
            return new WP_Error( 'wpadc_import_no_file', __( 'No file uploaded.', 'wp-affiliate-disclosure' ), [ 'status' => 400 ] );
        }
        if ( UPLOAD_ERR_OK !== $error ) {
            $names = [
                UPLOAD_ERR_PARTIAL    => 'UPLOAD_ERR_PARTIAL',
                UPLOAD_ERR_NO_TMP_DIR => 'UPLOAD_ERR_NO_TMP_DIR',
                UPLOAD_ERR_CANT_WRITE => 'UPLOAD_ERR_CANT_WRITE',
                UPLOAD_ERR_EXTENSION  => 'UPLOAD_ERR_EXTENSION',
            ];
            return new WP_Error(
                'wpadc_import_upload_error',
                __( 'The file could not be uploaded. Try again.', 'wp-affiliate-disclosure' ),
                [ 'status' => 400, 'upload_error' => $names[ $error ] ?? 'UPLOAD_ERR_' . $error ]
            );
        }

        $tmp_name = (string) $file['tmp_name'];
        $name     = strtolower( (string) ( $file['name'] ?? '' ) );

        // File type: extension only (.json, case-insensitive).
        // str_ends_with() is PHP 8.0; on PHP 7.4 WordPress 5.9+ polyfills it (wp-includes/compat.php).
        $ext_check = wp_check_filetype( $name, [ 'json' => 'application/json' ] );
        if ( 'json' !== ( $ext_check['ext'] ?: '' ) || ! str_ends_with( $name, '.json' ) ) {
            return new WP_Error( 'wpadc_import_file_type', __( 'Only .json files are accepted.', 'wp-affiliate-disclosure' ), [ 'status' => 415 ] );
        }

        $size = isset( $file['size'] ) ? (int) $file['size'] : 0;
        if ( $size > $limit ) {
            return new WP_Error( 'wpadc_import_too_large', $too_large, [ 'status' => 413 ] );
        }

        /**
         * Whether the temporary file is a genuine PHP upload.
         *
         * @internal Test seam only (WP integration tests cannot make real uploads).
         *
         * @param bool   $is_uploaded is_uploaded_file() result.
         * @param string $tmp_name    Temporary file path.
         */
        if ( ! apply_filters( 'wpadc_import_is_uploaded_file', is_uploaded_file( $tmp_name ), $tmp_name ) ) {
            return new WP_Error( 'wpadc_import_upload_error', __( 'The file could not be uploaded. Try again.', 'wp-affiliate-disclosure' ), [ 'status' => 400, 'upload_error' => 'not_uploaded_file' ] );
        }

        $real_size = (int) @filesize( $tmp_name ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a missing file is handled below.
        if ( $real_size > $limit ) {
            return new WP_Error( 'wpadc_import_too_large', $too_large, [ 'status' => 413 ] );
        }

        $json = file_get_contents( $tmp_name ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading the uploaded tmp file.
        if ( false === $json ) {
            return new WP_Error( 'wpadc_import_upload_error', __( 'Could not read the uploaded file.', 'wp-affiliate-disclosure' ), [ 'status' => 400, 'upload_error' => 'unreadable' ] );
        }
        return $json;
    }

    /**
     * Commit a stored plan. Only `token` and `confirm_replace` are read.
     *
     * The commit lock is taken before the plan is read, and the token is
     * deleted (single use, D11) while still holding it and before any write,
     * so two concurrent commits of one token cannot both run: the second one
     * waits for the lock and then finds no plan (404). A locked commit (409
     * `wpadc_import_locked`) and a missing confirmation (400) keep the token;
     * a stale plan (409 `wpadc_import_plan_stale`) deletes it.
     *
     * @return WP_REST_Response|WP_Error
     */
    public function import_commit( WP_REST_Request $request ) {
        $user_id  = get_current_user_id();
        $key      = self::plan_key( $user_id, (string) $request['token'] );
        $importer = new Importer();

        if ( ! $importer->acquire_lock() ) {
            return new WP_Error( 'wpadc_import_locked', __( 'An import is already in progress. Please wait and try again.', 'wp-affiliate-disclosure' ), [ 'status' => 409 ] );
        }

        try {
            $item = get_transient( $key );
            if ( ! is_array( $item ) || (int) ( $item['user_id'] ?? 0 ) !== $user_id || ! isset( $item['plan'] ) || ! is_array( $item['plan'] ) ) {
                return new WP_Error( 'wpadc_import_token_invalid', __( 'This preview has expired. Run Preview again.', 'wp-affiliate-disclosure' ), [ 'status' => 404 ] );
            }

            $plan = ImportPlan::from_array( $item['plan'] );
            if ( 'replace' === $plan->mode && true !== $request['confirm_replace'] ) {
                return new WP_Error( 'wpadc_import_confirm_required', __( 'Confirm the Replace import to continue.', 'wp-affiliate-disclosure' ), [ 'status' => 400 ] );
            }

            if ( ! hash_equals( (string) ( $item['fingerprint'] ?? '' ), $importer->fingerprint() ) ) {
                delete_transient( $key );
                return new WP_Error( 'wpadc_import_plan_stale', __( 'Rules changed since the preview. Run Preview again.', 'wp-affiliate-disclosure' ), [ 'status' => 409 ] );
            }

            delete_transient( $key ); // Single use, before any write.
            $result = $importer->commit( $plan );
        } finally {
            $importer->release_lock();
        }

        if ( is_wp_error( $result ) ) {
            return $result;
        }

        /**
         * Fires after an import was committed.
         *
         * @param ImportResult $result Commit outcome.
         * @param ImportPlan   $plan   The plan that was committed.
         */
        do_action( 'wpadc_after_import', $result, $plan );

        return new WP_REST_Response( $result->to_array(), 200 );
    }

    /**
     * Sends the backup and exits, or returns a 404 WP_Error.
     *
     * @return WP_Error|void
     */
    public function download_backup( WP_REST_Request $request ) {
        return ( new BackupStore() )->download_backup();
    }

    public static function plan_key( int $user_id, string $token ): string {
        return self::PLAN_PREFIX . $user_id . '_' . $token;
    }
}
