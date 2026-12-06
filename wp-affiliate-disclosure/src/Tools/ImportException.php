<?php
declare(strict_types=1);
namespace WPADC\Tools;

defined( 'ABSPATH' ) || exit;

use WP_Error;

/**
 * An import failure with a WP_Error code and HTTP status (fix 05.6).
 * The message is plain text (the UI escapes it).
 */
final class ImportException extends \RuntimeException {

    /** @var string */
    private $wp_code;

    /** @var int */
    private $status;

    /** @var array */
    private $data;

    public function __construct( string $message, string $wp_code = 'wpadc_import_invalid_payload', int $status = 400, array $data = [] ) {
        parent::__construct( $message );
        $this->wp_code = $wp_code;
        $this->status  = $status;
        $this->data    = $data;
    }

    public function get_wp_code(): string {
        return $this->wp_code;
    }

    public function get_status(): int {
        return $this->status;
    }

    public function get_data(): array {
        return $this->data;
    }

    public function to_wp_error(): WP_Error {
        return new WP_Error( $this->wp_code, $this->getMessage(), array_merge( $this->data, [ 'status' => $this->status ] ) );
    }
}
