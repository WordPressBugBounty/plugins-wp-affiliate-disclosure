<?php
declare(strict_types=1);
namespace WPADC\Tools;

defined( 'ABSPATH' ) || exit;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * REST endpoints for import/export (fix 05.5–05.7; 2.0 TL-22–TL-26).
 *
 *   GET  /wpadc/v1/export            the 1.1 export document (sent as a .json download)
 *   POST /wpadc/v1/import/validate   { file, mode, name? } (or a multipart `file`) or { token, mode }
 *                                    → { token, expires_at, expires_in, mode, plan }
 *   POST /wpadc/v1/import/commit     { token } → { imported, backup, message, … }
 *   GET  /wpadc/v1/import/backup     the backup as a 1.1 file; `meta=1` → { exists, created_at, created_at_label, rule_count, names, premium_settings }
 *   POST /wpadc/v1/import/restore    swap the backup in → { restored, backup, message, restored_from }
 *
 * Every failure is a WP_Error with an HTTP status. Every route needs
 * `manage_options`; the REST nonce comes from core (cookie auth).
 */
final class ToolsController {

    const NAMESPACE = 'wpadc/v1';

    /** Size limit filter default: 2 MB. */
    const DEFAULT_SIZE_LIMIT = 2 * MB_IN_BYTES;

    /** Plan transient prefix; the full name is "{prefix}{user_id}_{token}". */
    const PLAN_PREFIX = 'wpadc_import_plan_';

    /** Plan lifetime in seconds (15 minutes). */
    const PLAN_TTL = 900;

    /** Token shape. */
    const TOKEN_PATTERN = '^[A-Za-z0-9]{32}$';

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
                'mode'  => [
                    'type'     => 'string',
                    'enum'     => [ 'merge', 'replace' ],
                    'required' => true,
                ],
                'token' => [
                    'type'    => 'string',
                    'pattern' => self::TOKEN_PATTERN,
                ],
                'name'  => [
                    'type'      => 'string',
                    'maxLength' => 255,
                ],
                // `file`: the export as a JSON string or an object (checked in the callback).
            ],
        ] );

        register_rest_route( self::NAMESPACE, '/import/commit', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [ $this, 'import_commit' ],
            'permission_callback' => [ $this, 'admin_permission' ],
            'args'                => [
                'token'           => [
                    'type'     => 'string',
                    'pattern'  => self::TOKEN_PATTERN,
                    'required' => true,
                ],
                // Sent by the 1.5 Tools screen; no longer required (CF-7 is the confirmation).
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
            'args'                => [
                'meta' => [
                    'type'    => 'boolean',
                    'default' => false,
                ],
            ],
        ] );

        // TL-26. Registered with the other Tools routes, at or above the floor only (FLR-9).
        register_rest_route( self::NAMESPACE, '/import/restore', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [ $this, 'import_restore' ],
            'permission_callback' => [ $this, 'admin_permission' ],
        ] );
    }

    public function admin_permission(): bool {
        return current_user_can( 'manage_options' );
    }

    /**
     * The export document, sent as a .json download (TL-22).
     *
     * @return WP_REST_Response|WP_Error
     */
    public function export( WP_REST_Request $request ) {
        $payload = ( new Exporter() )->export_document();
        if ( is_wp_error( $payload ) ) {
            return $payload;
        }
        return self::file_response( $payload, Exporter::filename() );
    }

    /**
     * Validate a file, or re-run a stored one in another mode (TL-23).
     *
     * @return WP_REST_Response|WP_Error
     */
    public function import_validate( WP_REST_Request $request ) {
        $user_id  = get_current_user_id();
        $mode     = (string) $request['mode'];
        $token    = (string) ( $request['token'] ?? '' );
        $importer = new Importer();

        $parsed = null;
        if ( '' !== $token ) {
            $item = get_transient( self::plan_key( $user_id, $token ) );
            if ( ! is_array( $item ) || (int) ( $item['user_id'] ?? 0 ) !== $user_id || ! isset( $item['parsed'] ) || ! is_array( $item['parsed'] ) ) {
                return self::expired_error();
            }
            $parsed    = $item['parsed'];
            $file_name = (string) ( $item['file_name'] ?? '' );
        } else {
            $files = $request->get_file_params();
            if ( isset( $files['file'] ) ) {
                $json = $this->read_upload( $files );
                if ( is_wp_error( $json ) ) {
                    return $json;
                }
                $file_name = (string) ( $files['file']['name'] ?? '' );
            } elseif ( $request->has_param( 'file' ) ) {
                $json = $request->get_param( 'file' );
                if ( ! is_string( $json ) && ! is_array( $json ) ) {
                    return new WP_Error( 'wpadc_import_invalid_json', __( 'This file isn\'t a WP Affiliate Disclosure export (it isn\'t valid JSON). Your rules weren\'t changed.', 'wp-affiliate-disclosure' ), [ 'status' => 400 ] );
                }
                // The size limit applies to a JSON object `file` too, measured
                // as its JSON text (security review S7).
                $limit = (int) apply_filters( 'wpadc_import_size_limit', self::DEFAULT_SIZE_LIMIT );
                $size  = is_string( $json ) ? strlen( $json ) : strlen( (string) wp_json_encode( $json ) );
                if ( $size > $limit ) {
                    /* translators: %s: human-readable size limit */
                    return new WP_Error( 'wpadc_import_too_large', sprintf( __( 'File too large. The maximum size is %s.', 'wp-affiliate-disclosure' ), size_format( $limit ) ), [ 'status' => 413 ] );
                }
                $file_name = (string) ( $request['name'] ?? '' );
            } else {
                return new WP_Error( 'wpadc_import_no_file', __( 'No file uploaded.', 'wp-affiliate-disclosure' ), [ 'status' => 400 ] );
            }

            try {
                $document = is_array( $json ) ? $json : Importer::decode( $json );
            } catch ( ImportException $e ) {
                return $e->to_wp_error();
            }
            $token = wp_generate_password( 32, false, false );
        }

        $file_name = self::clean_name( $file_name );
        try {
            if ( null === $parsed ) {
                $parsed = $importer->parse( $document, true );
            }
            $plan = $importer->plan_from_parsed( $parsed, $mode, $file_name );
        } catch ( ImportException $e ) {
            return $e->to_wp_error();
        }

        $expires = time() + self::PLAN_TTL;
        set_transient(
            self::plan_key( $user_id, $token ),
            [
                'user_id'     => $user_id,
                'mode'        => $plan->mode,
                'plan'        => $plan->to_array(),
                // The validated file (Importer::parse()), not the raw document:
                // what a re-run in the other mode needs, without the rules the
                // schema refused or unknown fields (security review S7).
                'parsed'      => $parsed,
                'file_name'   => $file_name,
                'fingerprint' => $importer->fingerprint(),
                'created'     => time(),
            ],
            self::PLAN_TTL
        );

        return new WP_REST_Response( [
            'token'      => $token,
            'expires_at' => gmdate( 'Y-m-d\TH:i:s\Z', $expires ),
            'expires_in' => self::PLAN_TTL,
            'mode'       => $plan->mode,
            'plan'       => $plan->to_review( Importer::settings_rows( $plan ) ),
        ], 200 );
    }

    /**
     * A file name for the review header: base name, plain text, 200 characters.
     */
    private static function clean_name( string $name ): string {
        $name = sanitize_text_field( wp_basename( str_replace( '\\', '/', $name ) ) );
        return function_exists( 'mb_substr' ) ? mb_substr( $name, 0, 200 ) : substr( $name, 0, 200 );
    }

    /**
     * 404 for an expired or unknown review token.
     */
    private static function expired_error(): WP_Error {
        return new WP_Error( 'wpadc_import_token_invalid', __( 'This review has expired. Choose the file again.', 'wp-affiliate-disclosure' ), [ 'status' => 404 ] );
    }

    /**
     * A JSON document sent as a file download.
     */
    private static function file_response( array $document, string $filename ): WP_REST_Response {
        $response = new WP_REST_Response( Exporter::with_objects( $document ), 200 );
        $response->header( 'Content-Disposition', 'attachment; filename="' . $filename . '"' );
        $response->header( 'Cache-Control', 'no-cache, must-revalidate, max-age=0, no-store, private' );
        return $response;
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
     * Commit a stored plan (TL-24). Only `token` is read.
     *
     * The commit lock is taken before the plan is read, and the token is
     * deleted (single use, D11) while still holding it and before any write,
     * so two concurrent commits of one token cannot both run: the second one
     * waits for the lock and then finds no plan (404). A locked commit (409
     * `wpadc_import_locked`) and a stale plan (409 `wpadc_import_plan_stale`,
     * the rules changed since validate) keep the token, so the review can be
     * re-run with `{ token, mode }`.
     *
     * @return WP_REST_Response|WP_Error
     */
    public function import_commit( WP_REST_Request $request ) {
        $user_id  = get_current_user_id();
        $key      = self::plan_key( $user_id, (string) $request['token'] );
        $importer = new Importer();

        if ( ! $importer->acquire_lock() ) {
            return self::locked_error();
        }

        try {
            $item = get_transient( $key );
            if ( ! is_array( $item ) || (int) ( $item['user_id'] ?? 0 ) !== $user_id || ! isset( $item['plan'] ) || ! is_array( $item['plan'] ) ) {
                return self::expired_error();
            }

            $plan = ImportPlan::from_array( $item['plan'] );

            if ( ! hash_equals( (string) ( $item['fingerprint'] ?? '' ), $importer->fingerprint() ) ) {
                return new WP_Error( 'wpadc_import_plan_stale', __( 'Your rules changed after this review. Review the import again.', 'wp-affiliate-disclosure' ), [ 'status' => 409 ] );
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
     * Swap the backup in (TL-18, TL-26), under the import lock.
     *
     * @return WP_REST_Response|WP_Error
     */
    public function import_restore( WP_REST_Request $request ) {
        $importer = new Importer();
        if ( ! $importer->acquire_lock() ) {
            return self::locked_error();
        }
        try {
            $result = $importer->restore();
        } finally {
            $importer->release_lock();
        }
        if ( is_wp_error( $result ) ) {
            return $result;
        }

        /**
         * Fires after the backup was restored.
         *
         * @param array $result { restored, backup, message, restored_from }.
         */
        do_action( 'wpadc_after_restore', $result );

        return new WP_REST_Response( $result, 200 );
    }

    /**
     * The backup as a 1.1 file download, or its metadata with `meta=1` (TL-25).
     *
     * @return WP_REST_Response|WP_Error
     */
    public function download_backup( WP_REST_Request $request ) {
        $store = new BackupStore();
        if ( rest_sanitize_boolean( $request['meta'] ) ) {
            return new WP_REST_Response( $store->meta(), 200 );
        }
        $document = $store->document();
        if ( is_wp_error( $document ) ) {
            return $document;
        }
        return self::file_response( $document, Exporter::filename( 'wpadc-backup' ) );
    }

    private static function locked_error(): WP_Error {
        return new WP_Error( 'wpadc_import_locked', __( 'An import is already in progress. Please wait and try again.', 'wp-affiliate-disclosure' ), [ 'status' => 409 ] );
    }

    public static function plan_key( int $user_id, string $token ): string {
        return self::PLAN_PREFIX . $user_id . '_' . $token;
    }
}
